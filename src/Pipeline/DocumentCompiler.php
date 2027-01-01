<?php

declare(strict_types=1);

namespace Docuccino\Core\Pipeline;

use Closure;
use Docuccino\Core\Content\CompiledContent;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\DiagnosticCollector;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Document\UirDocument;
use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Extensions\Context\RouteNotes;
use Docuccino\Core\Extensions\Contracts\DocumentTransformer;
use Docuccino\Core\Extensions\Contracts\RouteNoteCollector;
use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Extensions\Validation\UnreadRuleNotices;
use Docuccino\Core\Facts\Fact;
use Docuccino\Core\Facts\FactsBundle;
use Docuccino\Core\Facts\OpenApiFact;
use Docuccino\Core\Facts\OperationFact;
use Docuccino\Core\Facts\ResponseFact;
use Docuccino\Core\Facts\SecurityFact;
use Docuccino\Core\Facts\TypedFact;
use Docuccino\Core\Identity\IdentityGenerator;
use Docuccino\Core\Identity\OperationIdentities;
use Docuccino\Core\Links\OperationLinks;
use Docuccino\Core\Links\ResponseLinkAssembly;
use Docuccino\Core\Lint\DocumentLint;
use Docuccino\Core\Lint\DocumentLints;
use Docuccino\Core\Overlay\OverlayDocument;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\SpecValidation\Finding;
use Docuccino\Core\SpecValidation\Validator;
use Docuccino\Core\Versioning\ApiVersionHeader;
use Docuccino\Core\Versioning\ApiVersionTransformer;
use Docuccino\Core\Versioning\DeclaredVersions;
use Docuccino\Core\Versioning\RenamedResponseMembers;
use Docuccino\Core\Workflows\DeclaredSteps;
use Docuccino\Core\Workflows\WorkflowAssembly;

/**
 * Makes the finished document out of what was found in an application and the document's own settings: assembles
 * it, applies overlays and transformers, and checks it against the bundled UIR schema. It finds nothing itself.
 * What was found is handed over as fragments, or by an adapter in any language as a facts bundle.
 *
 * @internal
 */
final readonly class DocumentCompiler
{
    public function __construct(
        private Assembler $assembler,
        private Validator $validator,
        private string $generatorVersion,
        private ?TaskRunner $workers = null,
        private IdentityGenerator $identity = new IdentityGenerator,
        private OperationIdentities $identities = new OperationIdentities,
    ) {}

    /**
     * @param  list<OperationFragment>  $fragments  in any order, and the webhooks in theirs ({@see OperationFragment::inOrder()})
     * @param  list<Diagnostic>  $reported  what was reported before there was a document
     * @param  list<OverlayDocument>  $overlays
     * @param  list<DocumentTransformer>  $transformers
     * @param  list<RouteNoteCollector>  $collectors  each empty, and handed the notes of the fragments before a transformer runs
     * @param  (Closure(UirDocument): void)|null  $meanwhile  what the caller does with the finished document
     *                                                        while it is checked against its schema: handed
     *                                                        it once, before that check has answered
     */
    public function compile(
        DocumentConfig $document,
        array $fragments,
        ComponentRegistry $components,
        array $reported = [],
        CompiledContent $content = new CompiledContent,
        array $overlays = [],
        array $transformers = [],
        array $collectors = [],
        ?Closure $meanwhile = null,
    ): GenerationResult {
        $fragments = OperationFragment::inOrder($fragments);
        foreach ($fragments as $fragment) {
            self::collectNotes($fragment, $collectors);
        }

        $bag = new DiagnosticCollector;
        $bag->addAll($reported);

        $assembly = $this->assembler->assemble(
            $fragments,
            $document,
            $this->identity->documentId($document->key),
            $components,
            $overlays,
            $transformers,
            $this->generatorVersion,
            $content,
        );
        $published = UirDocument::fromArray($assembly->document);
        foreach ($this->schemaErrors($assembly->document, $published, $meanwhile) as $message) {
            $bag->add(new Diagnostic(severity: Severity::Error, code: 'document.schema-invalid', message: $message));
        }

        // Last, since it waits for the lints running beside everything above; the bag sorts what it holds.
        $bag->addAll($assembly->diagnostics());

        // A rule class on many fields is one remedy, read across every route's notices once all are in.
        return new GenerationResult($published, UnreadRuleNotices::grouped($bag->sorted()), $assembly->schemaSources);
    }

    /**
     * The same for a facts bundle (docs/design/multi-language.md §4), as the JSON an adapter sent, with its
     * operations joined ({@see joining()}).
     *
     * @param  DocumentConfig|null  $document  the settings, or null for those of the bundle
     * @param  CompiledContent|(Closure(DocumentConfig): CompiledContent)  $content
     * @param  list<OverlayDocument>  $overlays  this and the rest as {@see compile()} takes them
     * @param  list<DocumentTransformer>  $transformers
     * @param  list<RouteNoteCollector>  $collectors
     * @param  (Closure(UirDocument): void)|null  $meanwhile
     */
    public function compileBundle(
        string $json,
        ?DocumentConfig $document = null,
        CompiledContent|Closure $content = new CompiledContent,
        array $overlays = [],
        array $transformers = [],
        array $collectors = [],
        ?Closure $meanwhile = null,
    ): GenerationResult {
        $bundle = FactsBundle::read($json, $document);
        $document = $bundle->document;
        $representation = RepresentationPolicy::fromConfig($document->representation);
        if ($content instanceof Closure) {
            $content = $content($document);
        }
        $components = new ComponentRegistry;
        $slots = $bundle->fileTypes($components);
        $documentId = $this->identity->documentId($document->key);

        $fragments = $refused = [];
        foreach ($bundle->operations() as ['method' => $method, 'path' => $path, 'host' => $host, 'name' => $name, 'route' => $route, 'facts' => $facts]) {
            $group = $document->tagDefaultStrategy() === 'controller' ? $bundle->group($method, $path, $host) : null;
            if ($group !== null) {
                // Last and lowest, so any tags the adapter stated stand.
                $facts[] = new OperationFact(Contribution::fallback(), tags: [$document->mapTag($group)]);
            }
            if ($name !== null && $representation->operationId === 'route-name') {
                $facts[] = new OperationFact(Contribution::fallback(), operationId: $name);
            }
            $notes = new RouteNotes;
            $links = $bundle->links($method, $path, $host);
            if ($links !== null) {
                $notes->record(OperationLinks::CHANNEL, "{$method} {$path}", $links->toJson());
            }
            foreach ($bundle->workflowSteps($method, $path, $host) as ['workflow' => $workflow, 'step' => $step]) {
                DeclaredSteps::record($notes, "{$method} {$path}", $workflow, $step);
            }
            $signature = $route ?? "{$method} {$host}{$path}";
            $draft = self::draft($facts, $bundle, $components, $slots, $representation);
            $fragments[] = new OperationFragment(
                $path,
                strtolower($method),
                $this->identities->stamp($draft->freeze(), $this->identity->operationId($documentId, $method, $path, $host)),
                $signature,
                notes: $notes->all(),
                host: $host,
            );
            array_push($refused, ...$draft->refusedStatuses($signature));
        }
        foreach ($bundle->webhooks() as ['name' => $name, 'method' => $method, 'facts' => $facts]) {
            $signature = "{$method} webhooks.{$name}";
            $draft = self::draft($facts, $bundle, $components, $slots, $representation);
            $operation = $this->identities->stamp($draft->freeze(), $this->identity->webhookId($documentId, $method, $name));
            $fragments[] = new OperationFragment($name, strtolower($method), $operation, $signature, webhook: true);
            array_push($refused, ...$draft->refusedStatuses($signature));
        }

        $unread = array_map(static fn (string $problem): Diagnostic => new Diagnostic(
            severity: Severity::Warning,
            code: 'facts.unread',
            message: $problem,
            help: 'Look there in what the adapter sent. It is misspelt, or this version of Docuccino does not read it.',
        ), $bundle->problems());

        [$transformers, $collectors] = self::joining($transformers, $collectors, $bundle->versions() ?? new DeclaredVersions, $bundle->lint);

        return $this->compile($document, $fragments, $components, [...$bundle->diagnostics(), ...$unread, ...$refused], $content, $overlays, $transformers, $collectors, $meanwhile);
    }

    /**
     * The same with what makes an older version of the API, what joins the links and what puts the workflows together
     * among them: a new one of each, after everything that writes the document and before the lints that close the
     * list. A caller that places its own, as a transformer and a collector, keeps that one. The lints are added too where
     * the bundle says how each is set.
     *
     * @param  list<DocumentTransformer>  $transformers
     * @param  list<RouteNoteCollector>  $collectors
     * @param  array<string, mixed>|null  $lint
     * @return array{list<DocumentTransformer>, list<RouteNoteCollector>}
     */
    private static function joining(array $transformers, array $collectors, DeclaredVersions $versions, ?array $lint): array
    {
        $joins = [
            ApiVersionTransformer::class => new ApiVersionTransformer($versions, new ApiVersionHeader),
            ResponseLinkAssembly::class => new ResponseLinkAssembly(new RenamedResponseMembers($versions)),
            WorkflowAssembly::class => new WorkflowAssembly,
        ];
        $at = 0;
        foreach ($transformers as $index => $transformer) {
            unset($joins[$transformer::class]);
            if (! $transformer instanceof DocumentLint) {
                $at = $index + 1;
            }
        }

        $joins = array_values($joins);
        $placed = array_map(static fn (DocumentTransformer $transformer): string => $transformer::class, $transformers);
        $lints = array_values(array_filter($lint === null ? [] : DocumentLints::of($lint), static fn (DocumentTransformer $own): bool => ! in_array($own::class, $placed, true)));

        return [[...array_slice($transformers, 0, $at), ...$joins, ...array_slice($transformers, $at), ...$lints], [...$collectors, ...array_values(array_filter($joins, static fn (object $join): bool => $join instanceof RouteNoteCollector))]];
    }

    /**
     * The operation its facts add up to, with every component they name registered.
     *
     * @param  list<Fact>  $facts
     * @param  array<string, string>  $slots  as {@see FactsBundle::fileTypes()} answers
     */
    private static function draft(array $facts, FactsBundle $bundle, ComponentRegistry $components, array $slots, RepresentationPolicy $representation): OperationDraft
    {
        $draft = new OperationDraft($representation);
        foreach ($facts as $fact) {
            foreach ($fact instanceof SecurityFact || $fact instanceof OpenApiFact ? $fact->schemes() : [] as $name) {
                $scheme = $bundle->securityScheme($name);
                if ($scheme !== null) {
                    $components->registerSecurityScheme($name, $scheme);
                }
            }
            foreach ($fact instanceof ResponseFact || $fact instanceof OpenApiFact ? $fact->sharedResponses() : [] as $key) {
                $response = $bundle->sharedResponse($key);
                if ($response !== null) {
                    $components->registerResponse($key, ComponentNames::rename($response, $slots));
                }
            }

            $draft->state($fact instanceof TypedFact
                ? $fact->withSchemas(array_map(static fn (array $schema): array => ComponentNames::rename($schema, $slots), $fact->schemas()))
                : $fact);
        }

        $draft->describeResponses();

        return $draft;
    }

    /**
     * What each of the document's schema errors says, found beside what `$meanwhile` does with the document
     * when there is anything ({@see TaskRunner::later()}).
     *
     * @param  array<string, mixed>  $document
     * @param  (Closure(UirDocument): void)|null  $meanwhile
     * @return list<string>
     */
    private function schemaErrors(array $document, UirDocument $published, ?Closure $meanwhile): array
    {
        $check = fn (): array => array_map(
            static fn (Finding $finding): string => (string) $finding,
            $this->validator->validate($document)->errors,
        );

        if ($meanwhile === null) {
            return $check();
        }

        $errors = $this->workers?->later($check) ?? $check;
        $meanwhile($published);

        return $errors();
    }

    /**
     * Hand one fragment's notes to the collectors that own their channels (design §10) — the ONE path
     * into a document-level aggregate, taken for a fragment the pipeline just built and for one that came
     * back warm alike. That is what makes the summary a document transformer publishes identical either
     * way: nothing writes to a collector while a route builds, so a warm hit is not a missing write.
     *
     * Called for every fragment the document is assembled from — routes in route order, then webhooks in
     * theirs — and each fragment's notes are already sorted, so the aggregate a collector ends up with is
     * a function of the fragment set and not of anything's encounter order. Notes for a channel nothing
     * collects are simply dropped — an integration disabled since the fragment was cached contributes
     * nothing, which is what disabling it means.
     *
     * @param  list<RouteNoteCollector>  $collectors
     */
    private static function collectNotes(OperationFragment $fragment, array $collectors): void
    {
        if ($fragment->notes === []) {
            return;
        }

        foreach ($collectors as $collector) {
            foreach ($fragment->notes[$collector->channel()] ?? [] as $key => $values) {
                $collector->collect((string) $key, $values);
            }
        }
    }
}
