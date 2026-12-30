<?php

declare(strict_types=1);

namespace Docuccino\Core\Pipeline;

use Closure;
use Docuccino\Core\Content\CompiledContent;
use Docuccino\Core\Content\ContentResolver;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Context\DocumentContext;
use Docuccino\Core\Extensions\Contracts\DocumentTransformer;
use Docuccino\Core\Extensions\Document\UirDocumentDraft;
use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Extensions\Schema\DiscriminatedUnion;
use Docuccino\Core\Identity\ContentHasher;
use Docuccino\Core\Identity\IdentityGenerator;
use Docuccino\Core\Lint\DocumentLint;
use Docuccino\Core\Overlay\OverlayApplier;
use Docuccino\Core\Overlay\OverlayDocument;
use Docuccino\Core\Provenance\ClassNames;
use Docuccino\Core\Provenance\MessagePaths;
use Docuccino\Core\Provenance\RootRelativeSourcePathResolver;
use Docuccino\Core\Provenance\SourcePathResolver;
use Docuccino\Core\Spec\UirSpec;
use Docuccino\Core\Support\Fqcn;
use Throwable;

/**
 * Merges operation fragments into a UIR document array: places operations under their path and method
 * (or, for a webhook, under its name in `webhooks`), hoists and identifies components, stamps document
 * identity + generator metadata, applies overlays and document transformers, then computes the content
 * hash. Two operations contesting one slot — duplicate identities, or a path and method a fragment
 * already holds, where paths differing only by parameter names are one path — are error diagnostics, and the first claimant keeps the slot; nothing is ever
 * silently overwritten. "First" is a content order and not an arrival one, which is what the second
 * obligation of docs/design/uir-and-extensions.md §2 "A contested published slot" requires: the caller
 * hands the fragments over sorted by method, URI and host. A document transformer that throws is an error diagnostic too, never an
 * exception out of the build ({@see transformerFailed()}).
 *
 * @internal
 */
final class Assembler
{
    private const OPENAPI_VERSION = '3.2.0';

    private const DIALECT = 'https://spec.openapis.org/oas/3.2/dialect/base';

    private readonly MessagePaths $messagePaths;

    private readonly ClassNames $classNames;

    public function __construct(
        private readonly string $generatorName,
        private readonly IdentityGenerator $identity = new IdentityGenerator,
        private readonly ContentHasher $contentHasher = new ContentHasher,
        private readonly OverlayApplier $overlays = new OverlayApplier,
        private readonly ContentResolver $content = new ContentResolver,
        private readonly SourcePathResolver $paths = new RootRelativeSourcePathResolver(''),
        private readonly ?TaskRunner $workers = null,
    ) {
        $this->messagePaths = new MessagePaths($this->paths);
        $this->classNames = new ClassNames($this->paths);
    }

    /**
     * @param  list<OperationFragment>  $fragments
     * @param  list<OverlayDocument>  $overlayDocuments
     * @param  list<DocumentTransformer>  $transformers
     */
    public function assemble(
        array $fragments,
        DocumentConfig $document,
        string $documentId,
        ComponentRegistry $components,
        array $overlayDocuments,
        array $transformers,
        string $generatorVersion,
        CompiledContent $content = new CompiledContent,
    ): AssemblyResult {
        /** @var list<Diagnostic> $diagnostics */
        $diagnostics = [];

        $paths = $this->buildPaths(self::under($fragments, webhooks: false), $diagnostics);
        $webhooks = $this->buildWebhooks(self::under($fragments, webhooks: true), $diagnostics);

        // Before anything is named: what no published operation reaches is not published, so a cold build
        // agrees with a warm one, which never re-registers it. Overlays and transformers come later and
        // keep what they leave behind.
        $components->retain(ComponentNames::reached([
            'paths' => $paths,
            'webhooks' => $webhooks,
            'components' => ['schemas' => $components->schemas(), 'responses' => $components->responses()],
        ]));

        $componentSchemas = $this->buildComponents($components);

        $doc = [
            'openapi' => self::OPENAPI_VERSION,
            'jsonSchemaDialect' => self::DIALECT,
            'info' => $document->info,
        ];

        if ($document->servers !== []) {
            $doc['servers'] = $document->servers;
        }

        $documentSecurity = $document->documentSecurity();
        if ($documentSecurity !== null) {
            $doc['security'] = $documentSecurity;
        }

        $tags = $document->tagDefinitions();
        if ($tags !== []) {
            $doc['tags'] = $tags;
        }

        // The 3.2 `parent` members above are the spec's own statement of the hierarchy; `x-tagGroups`
        // is the same forest in the convention most renderers group a sidebar by, listing only the tags
        // an operation carries. Flat tags emit nothing.
        $tagGroups = $document->tagGroups(self::carriedTags($paths, $webhooks));
        if ($tagGroups !== []) {
            $doc['x-tagGroups'] = $tagGroups;
        }

        $doc['paths'] = $paths;

        if ($webhooks !== []) {
            $doc['webhooks'] = $webhooks;
        }

        $componentsOut = [];
        if ($componentSchemas !== []) {
            $componentsOut['schemas'] = $componentSchemas;
        }

        $responseRenames = $components->responseRenames();
        $componentResponses = ComponentNames::rekey($components->responses(), $responseRenames);
        if ($componentResponses !== []) {
            $componentsOut['responses'] = $componentResponses;
        }

        // Explicit config schemes win over integration-contributed ones (Sanctum/Passport). The
        // renames are applied before the merge, so a config scheme of the same name is never rekeyed
        // by a map that was derived from the registry alone.
        $schemeRenames = $components->securitySchemeRenames();
        $securitySchemes = $document->securitySchemes() + ComponentNames::rekey($components->securitySchemes(), $schemeRenames);
        if ($securitySchemes !== []) {
            $componentsOut['securitySchemes'] = $securitySchemes;
        }

        if ($componentsOut !== []) {
            $doc['components'] = $componentsOut;
        }

        // Registration named components first-come; this is where the ones two claimants contested take
        // the names they are published under, references included.
        $doc = $this->publishSchemaNames($doc, $components->schemaRenames());
        $doc = ComponentNames::rename($doc, $responseRenames, 'responses');
        $doc = $this->publishSecuritySchemeNames($doc, $schemeRenames);

        // Over every finished component and under the published names, so whether a union is
        // discriminated is a function of its members' bodies and never of which one a route met first.
        [$doc, $undiscriminated] = DiscriminatedUnion::settle($doc);
        foreach ($undiscriminated as $diagnostic) {
            $diagnostics[] = $diagnostic;
        }

        $doc = self::orderComponents($doc);

        $doc['x-docuccino'] = [
            'document' => ['id' => $documentId, 'configHash' => $document->hash()],
            // The spec version and the schema URL live here rather than at the root, where the OpenAPI
            // Object admits neither: this subtree is excluded from `contentHash`, so a spec bump can
            // never dirty a committed diff.
            'generator' => [
                'name' => $this->generatorName,
                'version' => $generatorVersion,
                'specVersion' => UirSpec::VERSION,
                'schema' => UirSpec::schemaUrl(),
            ],
        ];

        foreach ($components->diagnostics() as $diagnostic) {
            $diagnostics[] = $diagnostic;
        }

        // The three document-wide name spaces, all read off the finished build rather than reported as
        // each route passes: that is what keeps them intact on a warm cache hit, where no route runs.
        foreach ($components->nameCollisions() as $diagnostic) {
            $diagnostics[] = $diagnostic;
        }
        $this->reportDuplicateOperationIds($fragments, $diagnostics);
        $this->reportTagCollisions($fragments, $document, $diagnostics);

        $doc = $this->applyOverlays($doc, $overlayDocuments, $diagnostics);
        $outstanding = [];
        $doc = $this->applyTransformers($doc, $document, $documentId, $transformers, $diagnostics, $outstanding);

        // Content resolves against the now-final document, so directives and nav refs see overlay
        // and transformer changes — and lands before the hash, so a prose edit or nav move shows up
        // as a (non-breaking) change.
        $doc = $this->applyContent($doc, $content, $diagnostics);

        // Again, because an overlay or a transformer can add a component of its own — the shared error
        // shapes do — and a bucket is ordered by its names or it isn't.
        $doc = self::orderComponents($doc);

        // Last, over the finished document: an overlay or a transformer can add a scheme as easily as it
        // can add a requirement, so anything earlier would hold the build to a catalogue it had not
        // finished writing.
        foreach (SecurityAudit::report($doc) as $diagnostic) {
            $diagnostics[] = $diagnostic;
        }

        // Same vantage point, same reason: an overlay can write a header declaration as easily as a
        // producer can, and only the finished document knows what the operation around it publishes.
        foreach (IgnoredHeaderAudit::report($doc) as $diagnostic) {
            $diagnostics[] = $diagnostic;
        }

        $doc = $this->stampContentHash($doc);

        return new AssemblyResult($doc, $diagnostics, $this->schemaSources($components), $outstanding);
    }

    /**
     * @param  array<string, mixed>  $doc
     * @param  list<Diagnostic>  $diagnostics
     * @return array<string, mixed>
     */
    private function applyContent(array $doc, CompiledContent $content, array &$diagnostics): array
    {
        [$resolved, $contentDiagnostics] = $this->content->resolve($content, $doc);
        foreach ($contentDiagnostics as $diagnostic) {
            $diagnostics[] = $diagnostic;
        }

        // An empty content tree leaves no empty `content` key behind.
        if ($resolved->isEmpty()) {
            return $doc;
        }

        $extension = is_array($doc['x-docuccino'] ?? null) ? $doc['x-docuccino'] : [];
        $extension['content'] = $resolved->toArray();
        $doc['x-docuccino'] = $extension;

        return $doc;
    }

    /**
     * @param  array<string, mixed>  $doc
     * @return array<string, mixed>
     */
    private function stampContentHash(array $doc): array
    {
        $extension = is_array($doc['x-docuccino'] ?? null) ? $doc['x-docuccino'] : [];
        $meta = is_array($extension['document'] ?? null) ? $extension['document'] : [];

        $meta['contentHash'] = $this->contentHasher->hash($doc);
        $extension['document'] = $meta;
        $doc['x-docuccino'] = $extension;

        return $doc;
    }

    /**
     * Every tag an operation carries, a path item's custom-method operations included. A member of a path
     * item that carries `tags` is an operation; nothing else in one does.
     *
     * @param  array<string, array<string, mixed>>  ...$buckets  `paths` and `webhooks`
     * @return list<string>
     */
    private static function carriedTags(array ...$buckets): array
    {
        $carried = [];
        foreach ($buckets as $bucket) {
            foreach ($bucket as $pathItem) {
                $custom = is_array($pathItem['additionalOperations'] ?? null) ? $pathItem['additionalOperations'] : [];

                foreach ([...array_values($pathItem), ...array_values($custom)] as $operation) {
                    foreach (is_array($operation) && is_array($operation['tags'] ?? null) ? $operation['tags'] : [] as $tag) {
                        if (is_string($tag)) {
                            $carried[$tag] = true;
                        }
                    }
                }
            }
        }

        return array_map(strval(...), array_keys($carried));
    }

    /**
     * @param  list<OperationFragment>  $fragments
     * @param  list<Diagnostic>  $diagnostics
     * @return array<string, array<string, mixed>>
     */
    private function buildPaths(array $fragments, array &$diagnostics): array
    {
        $paths = [];
        $seenIds = [];
        /** @var array<string, array<string, array{signature: string, path: string}>> $claimed */
        $claimed = [];

        foreach ($fragments as $fragment) {
            // Paths that differ only by their parameters' names are one path to OpenAPI ("MUST NOT
            // exist"), so they are one slot here too: `/users/{user}` and `/users/{id}` cannot both be
            // published, and the second is reported rather than emitted.
            $slot = $this->identity->normalizePathTemplate($fragment->path);
            $holder = $claimed[$slot][$fragment->method] ?? null;
            if ($holder !== null) {
                $renamed = $holder['path'] !== $fragment->path;
                $diagnostics[] = new Diagnostic(
                    severity: Severity::Error,
                    code: 'route.operation-collision',
                    message: $renamed
                        ? sprintf(
                            'OpenAPI documents one operation per path and method, and a path differing only by its parameters\' names is the same path: %s %s is already held by %s at %s; this route is not in the document.',
                            strtoupper($fragment->method),
                            $fragment->path,
                            $holder['signature'],
                            $holder['path'],
                        )
                        : sprintf(
                            'OpenAPI documents one operation per path and method, and %s %s is already held by %s; this route is not in the document.',
                            strtoupper($fragment->method),
                            $fragment->path,
                            $holder['signature'],
                        ),
                    routeSignature: $fragment->routeSignature,
                    // Two routes with the SAME signature are one route registered twice, and telling
                    // that author about hosts is advice about something they do not have.
                    help: match (true) {
                        $renamed => 'Give one of them a path that differs by more than a parameter name.',
                        $holder['signature'] === $fragment->routeSignature => 'The same route is registered twice — remove one of the registrations.',
                        default => 'Routes that differ only by host are separate APIs to a reader: give each host its own document and filter the routes into it.',
                    },
                );

                continue;
            }

            // Only reached from a slot of its own, so what repeats here is an identity two different
            // operations were given, which leaves a semantic diff unable to tell them apart.
            $operationId = $fragment->operation->docuccino?->id;
            $sharedWith = $operationId === null ? null : ($seenIds[$operationId] ?? null);
            if ($sharedWith !== null) {
                $diagnostics[] = new Diagnostic(
                    severity: Severity::Error,
                    code: 'route.duplicate-operation',
                    message: sprintf(
                        'Two routes resolve to the same operation identity (%s): %s and %s, so a semantic diff pairs the two as one operation.',
                        $operationId,
                        $sharedWith,
                        $fragment->path,
                    ),
                    routeSignature: $fragment->routeSignature,
                    help: 'Give each operation an identity of its own.',
                );
            }
            if ($operationId !== null) {
                $seenIds[$operationId] ??= $fragment->path;
            }

            $claimed[$slot][$fragment->method] = ['signature' => $fragment->routeSignature, 'path' => $fragment->path];
            $paths[$fragment->path][$fragment->method] = $fragment->operation->toArray();
        }

        return $paths;
    }

    /**
     * The fragments published under one heading. A webhook is an operation the API promises to CALL,
     * so it travels as a fragment like any other and is separated here rather than in a second pipeline.
     *
     * @param  list<OperationFragment>  $fragments
     * @return list<OperationFragment>
     */
    private static function under(array $fragments, bool $webhooks): array
    {
        return array_values(array_filter($fragments, static fn (OperationFragment $f): bool => $f->webhook === $webhooks));
    }

    /**
     * The `webhooks` map: the same first-claimant-wins rule as {@see buildPaths()}, over a NAME rather
     * than a path template. There is no identity-sharing check to make — a webhook name is published
     * verbatim, so two of them are the same slot or they are different ones.
     *
     * @param  list<OperationFragment>  $fragments
     * @param  list<Diagnostic>  $diagnostics
     * @return array<string, array<string, mixed>>
     */
    private function buildWebhooks(array $fragments, array &$diagnostics): array
    {
        $webhooks = [];
        /** @var array<string, array<string, string>> $claimed */
        $claimed = [];

        foreach ($fragments as $fragment) {
            $holder = $claimed[$fragment->path][$fragment->method] ?? null;
            if ($holder !== null) {
                $diagnostics[] = new Diagnostic(
                    severity: Severity::Error,
                    code: 'webhook.operation-collision',
                    message: sprintf(
                        'The webhook "%s" already documents %s from %s; this one is not in the document.',
                        $fragment->path,
                        strtoupper($fragment->method),
                        $holder,
                    ),
                    routeSignature: $fragment->routeSignature,
                    help: 'Give one of them a name of its own, or a method the other does not use.',
                );

                continue;
            }

            $claimed[$fragment->path][$fragment->method] = $fragment->routeSignature;
            $webhooks[$fragment->path][$fragment->method] = $fragment->operation->toArray();
        }

        return $webhooks;
    }

    /**
     * Rewrite the document onto the component names the registry publishes: rekey
     * `components.schemas` and repoint every `$ref` that named one of them.
     *
     * @param  array<string, mixed>  $doc
     * @param  array<string, string>  $renames
     * @return array<string, mixed>
     */
    private function publishSchemaNames(array $doc, array $renames): array
    {
        if ($renames === []) {
            return $doc;
        }

        /** @var array<string, mixed> $doc */
        $doc = ComponentNames::rename($doc, $renames);

        $components = $doc['components'] ?? null;
        $schemas = is_array($components) ? ($components['schemas'] ?? null) : null;
        if (! is_array($components) || ! is_array($schemas)) {
            return $doc;
        }

        /** @var array<string, mixed> $schemas */
        $components['schemas'] = ComponentNames::rekey($schemas, $renames);
        $doc['components'] = $components;

        return $doc;
    }

    /**
     * Repoint the `security` requirements a security-scheme rename moved. A requirement names its
     * scheme as a KEY rather than through a `$ref`, so no reference walk reaches it — this is the one
     * shape that has to be rewritten by hand.
     *
     * @param  array<string, mixed>  $doc
     * @param  array<string, string>  $renames
     * @return array<string, mixed>
     */
    private function publishSecuritySchemeNames(array $doc, array $renames): array
    {
        if ($renames === []) {
            return $doc;
        }

        if (is_array($doc['security'] ?? null)) {
            $doc['security'] = self::rekeyRequirements($doc['security'], $renames);
        }

        foreach (['paths', 'webhooks'] as $member) {
            if (is_array($doc[$member] ?? null)) {
                $doc[$member] = self::rekeyItemRequirements($doc[$member], $renames);
            }
        }

        return $doc;
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @param  array<string, string>  $renames
     * @return array<array-key, mixed>
     */
    private static function rekeyItemRequirements(array $items, array $renames): array
    {
        foreach ($items as $path => $operations) {
            if (! is_array($operations)) {
                continue;
            }

            foreach ($operations as $method => $operation) {
                if (! is_array($operation) || ! is_array($operation['security'] ?? null)) {
                    continue;
                }

                $operation['security'] = self::rekeyRequirements($operation['security'], $renames);
                $operations[$method] = $operation;
            }

            $items[$path] = $operations;
        }

        return $items;
    }

    /**
     * @param  array<array-key, mixed>  $security
     * @param  array<string, string>  $renames
     * @return list<array<string, mixed>>
     */
    private static function rekeyRequirements(array $security, array $renames): array
    {
        $out = [];
        foreach ($security as $requirement) {
            if (! is_array($requirement)) {
                continue;
            }

            $renamed = [];
            foreach ($requirement as $name => $scopes) {
                $renamed[$renames[(string) $name] ?? (string) $name] = $scopes;
            }

            $out[] = $renamed;
        }

        return $out;
    }

    /**
     * One warning per pair of routes that ended up sharing an `operationId`. Unlike the operation
     * IDENTITY above, nothing in the document is lost — but an operationId is what a client generator
     * names its function after, so two of them is a broken SDK rather than a cosmetic clash.
     *
     * @param  list<OperationFragment>  $fragments
     * @param  list<Diagnostic>  $diagnostics
     */
    private function reportDuplicateOperationIds(array $fragments, array &$diagnostics): void
    {
        $seen = [];

        foreach ($fragments as $fragment) {
            $operationId = $fragment->operation->operationId;
            if ($operationId === null || $operationId === '') {
                continue;
            }

            if (isset($seen[$operationId])) {
                $diagnostics[] = new Diagnostic(
                    severity: Severity::Warning,
                    code: 'route.duplicate-operation-id',
                    message: sprintf('operationId "%s" is claimed by both %s and %s; a generated client names one function for the pair.', $operationId, $seen[$operationId], $fragment->routeSignature),
                    routeSignature: $fragment->routeSignature,
                    help: 'Give one of them its own id with #[OperationId], or name the routes distinctly.',
                );

                continue;
            }

            $seen[$operationId] = $fragment->routeSignature;
        }
    }

    /**
     * One info per tag that two different controllers landed under by default because they share a
     * short name. Merging tags is not itself wrong — a tag is a display grouping, nothing is renamed and
     * no shape is lost, and an author may well have meant `Api\UserController` and
     * `Admin\UserController` to read as one `User` group — so this reports the merge and names the way
     * out rather than splitting a grouping nobody asked to split.
     *
     * Two DIFFERENT short names meeting on one tag got there through the tag mapper, which is the
     * author's own configuration answering the question, so that merge is not reported.
     *
     * @param  list<OperationFragment>  $fragments
     * @param  list<Diagnostic>  $diagnostics
     */
    private function reportTagCollisions(array $fragments, DocumentConfig $document, array &$diagnostics): void
    {
        /** @var array<string, array<string, array<string, true>>> $claimants tag → short name → class */
        $claimants = [];

        foreach ($fragments as $fragment) {
            $class = $fragment->actionClass;
            $tag = $class === null ? null : $document->defaultTag($class);

            // Only the tag the default strategy derived: an explicit #[Group] on both controllers is
            // the author saying they belong together, and reporting that would be noise.
            if ($class !== null && $tag !== null && in_array($tag, $fragment->operation->tags, true)) {
                $claimants[$tag][Fqcn::short($class)][$class] = true;
            }
        }

        ksort($claimants);

        foreach ($claimants as $tag => $byShortName) {
            $names = [];
            foreach ($byShortName as $classes) {
                if (count($classes) > 1) {
                    array_push($names, ...array_map(strval(...), array_keys($classes)));
                }
            }

            if ($names === []) {
                continue;
            }

            sort($names);

            // The mapper sees only the short name, so `tags.map` cannot tell these apart: #[Group] can.
            $diagnostics[] = new Diagnostic(
                severity: Severity::Info,
                code: 'tags.name-collision',
                message: sprintf('Tag "%s" is the default tag of distinct controllers (%s), so their operations are grouped together.', $tag, implode(', ', $names)),
                help: 'Intended? Nothing to do. Otherwise give one of them a tag of its own with #[Group].',
            );
        }
    }

    /**
     * Every component bucket in ascending name order, so where a component sits is a function of what
     * it is called and of nothing else.
     *
     * Registration order is not that: a warm cache hit re-registers off the fragments it restored, and
     * an added route registers wherever it falls. The canonicalizer sorts these buckets on the way out,
     * so the EMITTED bytes never showed it — but overlays, transformers, lints and the differ all read
     * the document in this shape first, and a warm build handing them a different one is the same
     * divergence one step earlier.
     *
     * @param  array<string, mixed>  $doc
     * @return array<string, mixed>
     */
    private static function orderComponents(array $doc): array
    {
        if (! is_array($doc['components'] ?? null)) {
            return $doc;
        }

        $components = [];
        foreach ($doc['components'] as $bucket => $entries) {
            if (is_array($entries)) {
                ksort($entries, SORT_STRING);
            }

            $components[$bucket] = $entries;
        }

        $doc['components'] = $components;

        return $doc;
    }

    /**
     * Which class each published component schema was recovered from, keyed by the node identity the
     * document carries — {@see AssemblyResult::$schemaSources}.
     *
     * Read off the finished registry rather than as each route registers, which is what makes it the
     * same on a warm cache hit: a restored fragment re-registers its components under the identities it
     * was cached with, so the map is a function of the build's components and not of what ran.
     *
     * @return array<string, string>
     */
    private function schemaSources(ComponentRegistry $components): array
    {
        $sources = [];

        foreach ($components->schemaIds() as $publishedId) {
            $sources[$components->namedNodeId($publishedId, $this->identity)] = $publishedId;
        }

        return $sources;
    }

    /**
     * `components.schemas`, each entry stamped with the node id the registry mints for it
     * ({@see ComponentRegistry::schemaNodeIds()}) — which is the registry's job because the rule that
     * decides whether two registrations are ONE component is the rule that decides whether they may
     * share an id.
     *
     * @return array<string, array<string, mixed>>
     */
    private function buildComponents(ComponentRegistry $components): array
    {
        $schemas = $components->schemas();
        if ($schemas === []) {
            return [];
        }

        $ids = $components->schemaNodeIds($this->identity);

        $out = [];
        foreach ($schemas as $name => $schema) {
            $out[$name] = ['x-docuccino' => ['id' => $ids[$name]]] + $schema;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $doc
     * @param  list<OverlayDocument>  $overlayDocuments
     * @param  list<Diagnostic>  $diagnostics
     * @return array<string, mixed>
     */
    private function applyOverlays(array $doc, array $overlayDocuments, array &$diagnostics): array
    {
        foreach ($overlayDocuments as $overlay) {
            $result = $this->overlays->apply($doc, $overlay);
            $doc = $result->document;
            foreach ($result->diagnostics as $diagnostic) {
                $diagnostics[] = $diagnostic;
            }
        }

        return $doc;
    }

    /**
     * Each transformer in its turn over one draft, and each run of lints ({@see DocumentLint}) beside the build
     * at its turn, gathered with the rest of the assembly's diagnostics ({@see AssemblyResult::diagnostics()}).
     *
     * @param  array<string, mixed>  $doc
     * @param  list<DocumentTransformer>  $transformers
     * @param  list<Diagnostic>  $diagnostics
     * @param  list<Closure(): list<Diagnostic>>  $outstanding
     * @return array<string, mixed>
     */
    private function applyTransformers(array $doc, DocumentConfig $document, string $documentId, array $transformers, array &$diagnostics, array &$outstanding): array
    {
        if ($transformers === []) {
            return $doc;
        }

        $draft = new UirDocumentDraft($doc);
        $context = new DocumentContext($document, $documentId);
        $lints = [];
        foreach ($transformers as $transformer) {
            if ($transformer instanceof DocumentLint) {
                $lints[] = $transformer;

                continue;
            }

            // Any other transformer may write, so the lints before it read the draft it has not written yet.
            if ($lints !== []) {
                $outstanding[] = $this->beside($lints, $draft->toArray(), $document, $documentId);
                $lints = [];
            }

            try {
                $transformer->transform($draft, $context);
            } catch (Throwable $failure) {
                $diagnostics[] = $this->transformerFailed($transformer, $failure);
            }
        }

        if ($lints !== []) {
            $outstanding[] = $this->beside($lints, $draft->toArray(), $document, $documentId);
        }

        foreach ($context->diagnostics->all() as $diagnostic) {
            $diagnostics[] = $diagnostic;
        }

        return $draft->toArray();
    }

    /**
     * A run of lints over a copy of the draft as it stands at their turn, which is not the draft when their task
     * runs ({@see TaskRunner::later()}), and what they report, a failure as {@see applyTransformers()} reports it.
     *
     * @param  non-empty-list<DocumentLint>  $lints
     * @param  array<string, mixed>  $doc
     * @return Closure(): list<Diagnostic>
     */
    private function beside(array $lints, array $doc, DocumentConfig $document, string $documentId): Closure
    {
        $task = function () use ($lints, $doc, $document, $documentId): array {
            $draft = new UirDocumentDraft($doc);
            $context = new DocumentContext($document, $documentId);
            $failures = [];
            foreach ($lints as $lint) {
                try {
                    $lint->transform($draft, $context);
                } catch (Throwable $failure) {
                    $failures[] = $this->transformerFailed($lint, $failure);
                }
            }

            return array_map(static fn (Diagnostic $diagnostic): array => $diagnostic->toArray(), [...$failures, ...$context->diagnostics->all()]);
        };
        // With nobody to hand it to, the task is its own answer: run here, when it is asked for.
        $answer = $this->workers?->later($task) ?? $task;

        return static fn (): array => array_map(Diagnostic::fromArray(...), $answer());
    }

    /**
     * The last transformer threw. Every other transformer still runs and the document is still emitted,
     * because a document with one transformer's contribution missing is worth incomparably more to the
     * author than a stack trace and no file — and a lint, which contributes nothing to the document at
     * all, must never be able to end a build. It is an ERROR rather than a warning: whatever the failed
     * transformer had already written to the draft stays written, so the document may be neither what it
     * was before nor what it would have been, and `--fail-on=error` is how a pipeline refuses to ship
     * one. The transformer is named because the reader's next move is to find out whose it is.
     */
    private function transformerFailed(DocumentTransformer $transformer, Throwable $failure): Diagnostic
    {
        $reason = trim($failure->getMessage());

        return new Diagnostic(
            severity: Severity::Error,
            code: 'document.transformer-failed',
            message: sprintf(
                'The document transformer %s threw: %s.',
                $this->classNames->of($transformer),
                $reason === ''
                    ? $this->classNames->of($failure)
                    : rtrim($this->messagePaths->relative($reason), '.'),
            ),
            help: 'The rest of the document was built and written. A built-in transformer throwing is a '
                .'bug in Docuccino — report it with the message above; one of your own, or a package\'s, '
                .'is a bug there.',
        );
    }
}
