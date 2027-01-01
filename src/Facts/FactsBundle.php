<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Contract\Pointer;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Links\OperationLinks;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Support\Arr;
use Docuccino\Core\Support\Json;
use Docuccino\Core\Support\JsonValue;
use Docuccino\Core\Support\ReasonPhrase;
use Docuccino\Core\Versioning\DeclaredVersions;
use JsonException;
use stdClass;

/**
 * The types and facts read out of a bundle (docs/design/multi-language.md §4), facts by their operation.
 *
 * What cannot be read is left out and named in {@see problems()}. Only what no document can be made of throws
 * ({@see UnreadableBundleException}): its size is limited here, and what each type may spell by {@see TypeReader}.
 *
 * @phpstan-type Entry array{facts: array<array-key, Fact>, unread: list<string>, group: string|null, name: string|null, route: string|null, links: OperationLinks|null, steps: list<array{workflow: string, step: array<string, mixed>}>}
 *
 * @internal
 */
final class FactsBundle
{
    /** How many bytes a bundle may have, asked before any of it is decoded: 16 MiB. */
    public const int MAX_BYTES = 16_777_216;

    /** What a webhook's name follows where a path would be, which starts with a slash and so is never one. */
    private const string WEBHOOK = 'webhooks.';

    /** The methods an operation may answer, as facts.schema.json lists them. */
    private const array METHODS = ['GET', 'PUT', 'POST', 'DELETE', 'OPTIONS', 'HEAD', 'PATCH', 'TRACE', 'QUERY'];

    /**
     * By method, path (or {@see WEBHOOK} and a name) and host (`''` for none, and in lower case, since hosts are alike in any), each fact by where
     * it is in the bundle. `unread` is each status a fact that could not be read was about. Null for an operation
     * left out, which nothing brings back.
     *
     * @var array<string, array<string, array<string, Entry|null>>>
     */
    private array $operations = [];

    /** @var array<array-key, array<string, mixed>> by name, which PHP makes a number where it looks like one */
    private array $securitySchemes = [];

    /** @var array<array-key, TypeDeclaration> by the key references name them by */
    private array $types = [];

    /** @var array<string, true> what refers to each type and each shared response that was sent, read or not */
    private array $sent = [];

    /** @var array<array-key, array<string, mixed>> the shared responses, by the key a fact names each by */
    private array $responses = [];

    /** @var list<array{string, string}> the method and the name of each webhook */
    private array $webhooks = [];

    private ?DeclaredVersions $versions = null;

    /** @var list<Diagnostic> */
    private array $diagnostics = [];

    /** @var list<array<string, mixed>>|null what an operation that names no requirement of its own asks for */
    private readonly ?array $documentSecurity;

    /** @param  array<string, mixed>|null  $lint  what the bundle says of the lints, or null where it has no settings */
    private function __construct(
        private readonly ValueReader $reader,
        public readonly DocumentConfig $document,
        public readonly ?array $lint,
    ) {
        $this->documentSecurity = $document->documentSecurity();
    }

    /**
     * @param  DocumentConfig|null  $document  the settings of the document, where the caller has read them itself
     *
     * @throws UnreadableBundleException where it is not a bundle of a version this knows, or a part it must have is missing
     */
    public static function read(string $json, ?DocumentConfig $document = null): self
    {
        $reader = new ValueReader;

        if (strlen($json) > self::MAX_BYTES) {
            throw new UnreadableBundleException('bundle', 'has more than '.self::MAX_BYTES.' bytes', 'Split the application over several documents.');
        }

        try {
            // PHP counts what is inside the innermost value as a level too.
            $sent = JsonValue::decode($json, UnreadableBundleException::MAX_NESTING + 1);
        } catch (JsonException $failure) {
            throw $failure->getCode() === JSON_ERROR_DEPTH
                ? UnreadableBundleException::tooDeep('bundle')
                : new UnreadableBundleException('bundle', 'is not JSON', UnreadableBundleException::REWRITE);
        }

        $endless = self::endless($sent, 'bundle');
        if ($endless !== null) {
            throw new UnreadableBundleException($endless, 'is a number too large to be written', UnreadableBundleException::REWRITE);
        }

        $root = $reader->object($sent, 'bundle') ?? throw new UnreadableBundleException('bundle', 'is not an object', UnreadableBundleException::REWRITE);
        ValueReader::required($root, ['facts'], 'bundle');
        $version = $root['facts'];
        if (! is_string($version) || preg_match('/\A0\.\d+\z/', $version) !== 1) {
            throw new UnreadableBundleException('bundle.facts', 'is not a version this reads, which is 0.x', UnreadableBundleException::UPDATE);
        }

        ValueReader::required($root, ['adapter', 'packages', 'types', 'operations'], 'bundle');
        $settings = array_key_exists('settings', $root) ? BundleSettings::read($root['settings'], $reader) : null;
        $document ??= $settings->document ?? new DocumentConfig('default', ['title' => DocumentConfig::DEFAULT_TITLE, 'version' => DocumentConfig::DEFAULT_VERSION]);
        $bundle = new self($reader, $document, $settings?->lint);
        $reader->reportUnread($root, ['facts', 'adapter', 'packages', 'settings', 'securitySchemes', 'responses', 'types', 'operations', 'webhooks', 'apiVersions', 'diagnostics'], 'bundle');

        if (array_key_exists('securitySchemes', $root)) {
            $bundle->securitySchemes($root['securitySchemes']);
        }

        foreach (['types' => TypeReferences::to(''), 'responses' => ResponseFact::SHARED] as $member => $prefix) {
            foreach (is_array($root[$member] ?? null) ? array_keys($root[$member]) : [] as $key) {
                $bundle->sent[$prefix.Pointer::escape((string) $key)] = true;
            }
        }
        $bundle->types = TypeReader::read($root['types'], $reader, RepresentationPolicy::fromConfig($document->representation)->enumNaming);

        if (array_key_exists('responses', $root)) {
            $bundle->responses($root['responses']);
        }

        if (! is_array($root['operations']) || ! array_is_list($root['operations'])) {
            throw new UnreadableBundleException('bundle.operations', 'is not a list', UnreadableBundleException::REWRITE);
        }
        foreach ($root['operations'] as $index => $operation) {
            $bundle->operation($operation, "operations[{$index}]");
        }
        if (array_key_exists('webhooks', $root)) {
            foreach ($reader->list($root['webhooks'], 'webhooks') as $index => $webhook) {
                $bundle->webhook($webhook, "webhooks[{$index}]");
            }
        }
        $bundle->widenWhatIsLost();

        if (array_key_exists('apiVersions', $root)) {
            $bundle->versions = ApiVersionsReader::read($root['apiVersions'], 'apiVersions', $reader);
        }

        if (array_key_exists('diagnostics', $root)) {
            $bundle->diagnostics = DiagnosticReader::read($root['diagnostics'], $reader);
        }

        return $bundle;
    }

    /**
     * Each operation {@see facts()} answers for, by method, path and host, whatever order they were sent in.
     *
     * @return list<array{method: string, path: string, host: string|null, name: string|null, route: string|null, facts: list<Fact>}>
     */
    public function operations(): array
    {
        $operations = [];
        foreach ($this->operations as $method => $paths) {
            foreach ($paths as $path => $hosts) {
                foreach ($hosts as $host => $operation) {
                    if ($operation !== null && str_starts_with((string) $path, '/')) {
                        $operations["{$method} {$path}\0{$host}"] = ['method' => $method, 'path' => $path, 'host' => $host === '' ? null : (string) $host, 'name' => $operation['name'], 'route' => $operation['route'], 'facts' => array_values($operation['facts'])];
                    }
                }
            }
        }
        ksort($operations, SORT_STRING);

        return array_values($operations);
    }

    /**
     * Everything a bundle says about one operation, in the order it says it. Which of two wins is the draft's to decide.
     *
     * Null is not an operation with nothing to say: the bundle has none here, or has one it cannot be sure who may
     * call ({@see FactReader::mayRestrict()}, and the rules on an entry in docs/design/multi-language.md §4). Whoever
     * reads a null leaves the operation out of the document, whatever is set for a route that fails to build.
     *
     * @param  string  $method  upper-case, as a bundle spells it
     * @return list<Fact>|null
     */
    public function facts(string $method, string $path, ?string $host = null): ?array
    {
        $facts = $this->operations[$method][$path][strtolower($host ?? '')]['facts'] ?? null;

        return $facts === null ? null : array_values($facts);
    }

    /**
     * Each operation the application calls on somebody else, in the order of the bundle. One that could not be sure
     * to say who may see it is left out, as {@see facts()} leaves out an operation.
     *
     * @return list<array{name: string, method: string, facts: list<Fact>}>
     */
    public function webhooks(): array
    {
        $webhooks = [];
        foreach ($this->webhooks as [$method, $name]) {
            $facts = $this->facts($method, self::WEBHOOK.$name);
            if ($facts !== null) {
                $webhooks[] = ['name' => $name, 'method' => $method, 'facts' => $facts];
            }
        }

        return $webhooks;
    }

    /** What the default tag of an operation is made from, where the bundle says. */
    public function group(string $method, string $path, ?string $host = null): ?string
    {
        return $this->operations[$method][$path][strtolower($host ?? '')]['group'] ?? null;
    }

    /** What the operation can be linked by. Where an answer was not read, nothing says what any of them gives. */
    public function links(string $method, string $path, ?string $host = null): ?OperationLinks
    {
        $operation = $this->operations[$method][$path][strtolower($host ?? '')] ?? null;
        if (! isset($operation['links']) || $operation['unread'] === []) {
            return $operation['links'] ?? null;
        }
        $links = $operation['links'];

        return new OperationLinks($links->takes, [], $links->declared, $links->unreadable);
    }

    /**
     * What the operation is a step of, and what each step says.
     *
     * @return list<array{workflow: string, step: array<string, mixed>}>
     */
    public function workflowSteps(string $method, string $path, ?string $host = null): array
    {
        return $this->operations[$method][$path][strtolower($host ?? '')]['steps'] ?? [];
    }

    /**
     * What a scheme a {@see SecurityFact} names is, or null where the bundle does not say or could not be read.
     * The project's own settings may say instead; an operation asks for the scheme either way.
     *
     * @return array<string, mixed>|null
     */
    public function securityScheme(string $name): ?array
    {
        return $this->securitySchemes[$name] ?? null;
    }

    /** Where a value has a number such as `1e999`, which JSON can say and PHP reads as infinite, or null. */
    private static function endless(mixed $value, string $at): ?string
    {
        if (is_float($value)) {
            return is_finite($value) ? null : $at;
        }

        $isList = is_array($value) && array_is_list($value);
        foreach (is_array($value) || $value instanceof stdClass ? (array) $value : [] as $member => $inner) {
            // Most of a bundle is text, so a path is only spelled for what may have a number in it.
            $found = is_float($inner) || is_array($inner) || $inner instanceof stdClass
                ? self::endless($inner, $at.($isList ? "[{$member}]" : ".{$member}"))
                : null;
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * The shared response a {@see ResponseFact} names, or null where the bundle has none that could be read.
     *
     * @return array<string, mixed>|null
     */
    public function sharedResponse(string $key): ?array
    {
        return $this->responses[$key] ?? null;
    }

    /**
     * Files every type in `$components`, and answers with the slot each landed in: what
     * {@see ComponentNames::rename()} takes to point a schema that names a type at its component.
     *
     * @return array<string, string> escaped key => slot
     */
    public function fileTypes(ComponentRegistry $components): array
    {
        $held = array_flip($components->schemaIds());
        $slots = [];
        $filed = [];

        foreach ($this->types as $key => $type) {
            $id = $type->id();
            // With no identity, the name and the content are the whole of what tells two shapes apart.
            $claim = $id ?? "\0".$type->component."\0".Json::stable($type->schema);
            $slot = $held[$claim] ?? null;
            if ($slot === null) {
                $slot = $components->declareSchema((string) $key, $type->component, $type->schema, $id, $type->namespace, $type->arguments === [] ? null : [
                    'of' => $type->of(), 'counted' => $type->counted, 'longer' => $type->longer,
                ]);
                $held[$claim] = $slot;
                $filed[$slot] = $type;
            }
            $slots[Pointer::escape((string) $key)] = (string) $slot;
        }

        // A reference can lead to a type filed after it, or to its own, so they are pointed once all have a slot.
        foreach ($filed as $slot => $type) {
            $components->replaceSchema((string) $slot, ComponentNames::rename($type->schema, $slots), $type->id());
        }

        return $slots;
    }

    /** The versions the API is published in and what changed between them, or null where the bundle does not say. */
    public function versions(): ?DeclaredVersions
    {
        return $this->versions;
    }

    /**
     * What the adapter reports itself, to go beside what the core does.
     *
     * @return list<Diagnostic>
     */
    public function diagnostics(): array
    {
        return $this->diagnostics;
    }

    /**
     * What was left out and where, each safe to print.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        return $this->reader->problems();
    }

    /**
     * Has every type, every fact and every shared response that leads to a type nobody could read accept anything,
     * and then every answer that something unread may have been about.
     */
    private function widenWhatIsLost(): void
    {
        // All of them as they were sent, since a type already widened no longer shows what it led to.
        $schemas = [];
        foreach ($this->types as $key => $type) {
            $schemas[TypeReferences::to((string) $key)] = $type->schema;
        }
        foreach ($this->responses as $key => $response) {
            $schemas['responses.'.$key] = $response;
        }
        foreach ($this->typedFacts() as $at => [$fact]) {
            foreach ($fact->schemas() as $part => $schema) {
                // An extension may write a reference to nothing, which is published as in a normal build. One to a
                // type the bundle does have is lost with it.
                $schemas[self::partOf($at, (string) $part)] = $fact instanceof OpenApiFact
                    ? ['allOf' => array_map(static fn (string $key): array => ['$ref' => TypeReferences::to($key)], array_filter(ComponentNames::referenced($schema), fn (string $key): bool => isset($this->sent[TypeReferences::to($key)])))]
                    : $schema;
            }
        }

        $lost = TypeReferences::lost($schemas);
        $this->types = TypeReader::widened($this->types, $lost, $this->reader);
        foreach ($this->responses as $key => $response) {
            if ($this->reportLost($lost, 'responses.'.$key)) {
                $this->responses[$key] = [...array_intersect_key($response, ['description' => true]), 'content' => ['*/*' => ['schema' => []]]];
            }
        }
        foreach ($this->typedFacts() as $at => [$fact, $method, $path, $host]) {
            $gone = array_filter($fact->schemas(), fn (string $part): bool => $this->reportLost($lost, self::partOf($at, $part)), ARRAY_FILTER_USE_KEY);
            if ($gone === [] || ! isset($this->operations[$method][$path][$host])) {
                continue;
            }

            $this->operations[$method][$path][$host]['facts'][$at] = $fact->withSchemas(array_map(static fn (): array => [], $gone));
            // Its body was to go over the ones that ranked below it, so they are no more certain than it is.
            $status = match (true) {
                $fact instanceof ResponseFact && isset($gone['']) => $fact->status,
                $fact instanceof OpenApiFact => $fact->status(),
                default => null,
            };
            if ($status !== null) {
                $this->reader->report($at, "is about an answer, so `{$status}` is published with a body of any shape");
                $this->operations[$method][$path][$host]['unread'][] = $status;
            }
        }

        foreach ($this->operations as $method => $paths) {
            foreach ($paths as $path => $hosts) {
                foreach ($hosts as $host => $operation) {
                    if ($operation !== null && $operation['unread'] !== []) {
                        $this->operations[$method][$path][$host] = [...$operation, 'facts' => self::withLostAnswers($operation['facts'], $operation['unread'])];
                    }
                }
            }
        }
    }

    /** @param  array<string, string>  $lost  what {@see TypeReferences::lost()} answers */
    private function reportLost(array $lost, string $at): bool
    {
        if (isset($lost[$at])) {
            $this->reader->report($at, "leads to `{$lost[$at]}`, which is no type that was read, so anything is accepted");
        }

        return isset($lost[$at]);
    }

    private static function partOf(string $at, string $part): string
    {
        return $part === '' ? $at : $at.'.'.$part;
    }

    /** @return iterable<string, array{TypedFact, string, string, string}> by where each is, with its operation */
    private function typedFacts(): iterable
    {
        foreach ($this->operations as $method => $paths) {
            foreach ($paths as $path => $hosts) {
                foreach ($hosts as $host => $operation) {
                    foreach ($operation['facts'] ?? [] as $at => $fact) {
                        if ($fact instanceof TypedFact) {
                            yield (string) $at => [$fact, $method, $path, (string) $host];
                        }
                    }
                }
            }
        }
    }

    private function securitySchemes(mixed $value): void
    {
        foreach ($this->reader->object($value, 'securitySchemes') ?? [] as $name => $sent) {
            $at = 'securitySchemes.'.$name;
            if (preg_match('/\A[A-Za-z0-9._-]+\z/', (string) $name) !== 1) {
                $this->reader->report($at, 'is not a name a component can have');

                continue;
            }

            $scheme = $this->reader->object($sent, $at);
            if ($scheme !== null && $this->reader->oneOf($scheme, 'type', ['apiKey', 'http', 'mutualTLS', 'oauth2', 'openIdConnect'], $at) !== null) {
                $this->securitySchemes[$name] = Arr::stringKeyed($scheme);
            }
        }
    }

    private function responses(mixed $value): void
    {
        foreach ($this->reader->object($value, 'responses') ?? [] as $key => $sent) {
            $response = $this->reader->object($sent, 'responses.'.$key);
            $response = $response === null ? null : LiteralObjects::held(Arr::stringKeyed($response), LiteralObjects::RESPONSE);
            if ($response === null || ! ComponentNames::isLegal((string) $key) || TypeReferences::unresolved($response) !== null) {
                $this->reader->report('responses.'.$key, 'is not a response this can publish, or not under a key a component can have');
            } else {
                $this->responses[$key] = $response;
            }
        }
    }

    private function operation(mixed $value, string $at): void
    {
        $operation = $this->reader->object($value, $at);
        if ($operation === null) {
            return;
        }

        ValueReader::required($operation, ['method', 'path', 'handler', 'security', 'authorization', 'facts'], $at);
        $this->reader->reportUnread($operation, ['method', 'path', 'host', 'name', 'route', 'handler', 'group', 'security', 'authorization', 'links', 'workflowSteps', 'source', 'dependencies', 'facts'], $at);

        // Nothing is made of either yet.
        if (array_key_exists('source', $operation)) {
            $this->reader->source($operation['source'], $at.'.source');
        }
        if (array_key_exists('dependencies', $operation)) {
            $this->reader->items($operation['dependencies'], $at.'.dependencies', $this->reader->file(...));
        }

        $path = is_string($operation['path'] ?? null) ? self::canonical($operation['path']) : null;
        $host = is_string($operation['host'] ?? null) ? strtolower($operation['host']) : '';

        $this->place('operation', $operation, $path, $host, $this->entry($operation, $path, $at), $at);
    }

    /**
     * Files an entry where it belongs, as near as can be told. One that is not written as it should be may be about an
     * operation or a webhook that is, and restrict it, so neither is published.
     *
     * @param  'operation'|'webhook'  $what
     * @param  array<array-key, mixed>  $sent
     * @param  Entry|null  $read
     */
    private function place(string $what, array $sent, ?string $path, string $host, ?array $read, string $at): void
    {
        $method = is_string($sent['method'] ?? null) ? strtoupper(trim($sent['method'])) : '';
        if ($path === null || ! in_array($method, self::METHODS, true)) {
            return;
        }

        if (array_key_exists($host, $this->operations[$method][$path] ?? [])) {
            $this->reader->report($at, "is a second entry for one {$what}, so the {$what} is left out");
            $read = null;
        }

        $this->operations[$method][$path][$host] = $read;
    }

    private function webhook(mixed $value, string $at): void
    {
        $webhook = $this->reader->object($value, $at);
        if ($webhook === null) {
            return;
        }

        ValueReader::required($webhook, ['name', 'method', 'facts'], $at);
        $this->reader->reportUnread($webhook, ['name', 'method', 'facts'], $at);
        $name = $this->reader->spelling($webhook['name'] ?? null, $at.'.name');
        $method = $this->reader->oneOf($webhook, 'method', self::METHODS, $at);
        $unread = [];
        $facts = $this->operationFacts($webhook['facts'] ?? null, $at.'.facts', $unread, isCalled: false);
        if ($name !== null && $method !== null) {
            $this->webhooks[] = [$method, $name];
        }

        // One that cannot be told by its name may still be about the one its name would be without what is wrong with it.
        $meant = is_string($webhook['name'] ?? null) ? $name ?? trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', $webhook['name'])) : null;
        $read = $facts === null || $name === null || $method === null ? null : ['facts' => $facts, 'unread' => $unread, 'group' => null, 'name' => null, 'route' => null, 'links' => null, 'steps' => []];
        $this->place('webhook', $webhook, $meant === null ? null : self::WEBHOOK.$meant, '', $read, $at);
    }

    /**
     * @param  array<array-key, mixed>  $operation
     * @return Entry|null
     */
    private function entry(array $operation, ?string $path, string $at): ?array
    {
        $method = $this->reader->oneOf($operation, 'method', self::METHODS, $at);
        $sent = $this->reader->text($operation, 'path', $at);
        $host = $this->reader->optionalText($operation, 'host', $at);

        if ($sent !== null && ! str_starts_with($sent, '/')) {
            $this->reader->report($at.'.path', 'does not start with a slash');

            return null;
        }

        if ($sent !== null && $sent !== $path) {
            $this->reader->report($at.'.path', "is another way to write `{$path}`, so the operation is left out");

            return null;
        }

        if ($method === null || $sent === null || ($host === null && array_key_exists('host', $operation))) {
            return null;
        }

        $unread = [];
        $facts = $this->operationFacts($operation['facts'] ?? null, $at.'.facts', $unread);

        $security = SecurityFactReader::requirements($operation['security'] ?? null, $at.'.security', $this->reader);
        $requires = AuthorizationFactReader::requirements($operation['authorization'] ?? null, $at.'.authorization', $this->reader);
        if ($facts === null || $security === null || $requires === null) {
            return null;
        }

        // Both go through a draft, so what counts as the same is what publishes the same.
        $by = Contribution::integration('bundle');
        $said = Access::of(self::draft([new SecurityFact($security, $by), new AuthorizationFact($requires, $by)])->guard()->resolved(), null);
        foreach (Access::of(self::draft($facts)->guard()->resolved(), $this->documentSecurity) as $member => $found) {
            if ($said[$member] !== $found) {
                $this->reader->report("{$at}.{$member}", 'is not what the facts and the document\'s own security add up to, so the operation is left out');

                return null;
            }
        }

        if ($host !== null && array_filter($facts, static fn (Fact $fact): bool => ($fact instanceof OperationFact && $fact->servers !== null) || ($fact instanceof OpenApiFact && $fact->target === '/servers')) === []) {
            $this->reader->report($at.'.host', 'is not published, as no `operation` fact states the `servers` it is on');
        }

        return ['facts' => $this->withPathsRequired($facts, $at.'.facts'), 'unread' => $unread, 'group' => $this->reader->optionalText($operation, 'group', $at), 'route' => $this->reader->optionalText($operation, 'route', $at),
            'name' => $this->reader->optionalText($operation, 'name', $at),
            'links' => array_key_exists('links', $operation) ? OperationLinksReader::read($operation['links'], $at.'.links', $this->reader) : null,
            'steps' => array_key_exists('workflowSteps', $operation) ? WorkflowStepReader::read($operation['workflowSteps'], $at.'.workflowSteps', $this->reader) : []];
    }

    /**
     * The facts, and one more for each path parameter that none of them says is required, as they all are.
     *
     * @param  array<string, Fact>  $facts
     * @return array<string, Fact>
     */
    private function withPathsRequired(array $facts, string $at): array
    {
        $named = $required = [];
        foreach ($facts as $fact) {
            if ($fact instanceof ParameterFact && $fact->in === 'path') {
                $named[$fact->name] = true;
                if ($fact->required === true) {
                    $required[$fact->name] = true;
                }
            }
        }

        foreach (array_keys(array_diff_key($named, $required)) as $name) {
            $this->reader->report($at, "never say that the path parameter `{$name}` is required, so it is taken to be");
            $facts["{$at}.{$name}"] = new ParameterFact('path', (string) $name, null, true, Contribution::fallback());
        }

        return $facts;
    }

    /** @param  array<array-key, Fact>  $facts */
    private static function draft(array $facts): OperationDraft
    {
        $draft = new OperationDraft;
        foreach ($facts as $fact) {
            $draft->state($fact);
        }

        return $draft;
    }

    /** The one way to write a path. Two that a server would route alike come out the same. */
    private static function canonical(string $path): string
    {
        $path = (string) preg_replace(['/[\x00-\x1F\x7F]/', '/\?(?=})/', '/[?#].*/'], '', $path);
        $path = (string) preg_replace_callback('/%[0-9A-Fa-f]{2}/', static function (array $escape): string {
            $character = rawurldecode($escape[0]);

            return preg_match('/\A[A-Za-z0-9._~-]\z/', $character) === 1 ? $character : strtoupper($escape[0]);
        }, $path);

        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return '/'.implode('/', $segments);
    }

    /**
     * @param  list<string>  $unread  filled with the status each response fact that is left out was about
     * @param  bool  $isCalled  whether the application answers it, as it does no webhook
     * @return array<string, Fact>|null
     */
    private function operationFacts(mixed $value, string $at, array &$unread, bool $isCalled = true): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $this->reader->report($at, 'is not a list, so its operation is left out');

            return null;
        }

        $facts = [];
        $leftOut = false;
        foreach ($value as $index => $sent) {
            $fact = FactReader::read($sent, "{$at}[{$index}]", $this->reader);
            foreach ($fact instanceof ResponseFact || $fact instanceof OpenApiFact ? $fact->sharedResponses() : [] as $shared) {
                if (! isset($this->responses[$shared]) && ($fact instanceof ResponseFact || isset($this->sent[ResponseFact::SHARED.$shared]))) {
                    $this->reader->report("{$at}[{$index}].".($fact instanceof ResponseFact ? 'sharedResponse' : 'value'), "names `{$shared}`, which is no response that was read");
                    $fact = null;
                }
            }
            if (! $isCalled && ($fact instanceof SecurityFact || $fact instanceof AuthorizationFact || ($fact instanceof ParameterFact && $fact->in === 'path')
                || ($fact instanceof OpenApiFact && in_array(OpenApiFact::affects($fact->target), ['path', 'security'], true)))) {
                $this->reader->report("{$at}[{$index}]", 'is about who calls it or the path it is at, and a webhook has neither');
                $fact = null;
            }
            if ($fact !== null) {
                $facts["{$at}[{$index}]"] = $fact;

                continue;
            }

            if (FactReader::mayRestrict($sent)) {
                $this->reader->report("{$at}[{$index}]", 'may say who can use the operation, so the operation is left out');
                $leftOut = true;
            }
            $status = self::lostStatus($sent);
            if ($status !== null) {
                $this->reader->report("{$at}[{$index}]", "is about an answer, so `{$status}` is published with a body of any shape");
                $unread[] = $status;
            }
        }

        return $leftOut ? null : $facts;
    }

    /**
     * The status a fact that was not read is about, `default` where it is about a response and does not say which,
     * or null where it is about something else.
     */
    private static function lostStatus(mixed $sent): ?string
    {
        $fact = $sent instanceof stdClass ? get_object_vars($sent) : $sent;
        if (! is_array($fact)) {
            return null;
        }

        // An example promises nothing.
        if (($fact['fact'] ?? null) === ResponseExamplesFact::KIND) {
            return null;
        }

        $affects = is_string($fact['affects'] ?? null) ? $fact['affects'] : '';
        $stated = ResponseFactReader::status($fact['status'] ?? null);
        if (preg_match('/\Aresponse:([1-5](?:XX|\d\d)|default)\z/', $affects, $of) === 1) {
            return $stated === null || $stated === $of[1] ? $of[1] : OperationDraft::UNREAD_STATUS;
        }

        return $affects === 'response' || in_array($fact['fact'] ?? null, [ResponseFact::KIND, ResponseFact::ERROR], true)
            ? $stated ?? OperationDraft::UNREAD_STATUS
            : null;
    }

    /**
     * What an operation may still promise of its answers when a fact about one could not be read. That fact could have
     * given a status nobody else names, or a body unlike the one the others give. So its status stays, or `default`
     * where that is not known either, and every body it could have been about may be anything.
     *
     * @param  array<array-key, Fact>  $facts
     * @param  list<string>  $statuses  the {@see lostStatus()} of each fact left out of them
     * @return array<array-key, Fact>
     */
    private static function withLostAnswers(array $facts, array $statuses): array
    {
        // A stand-in's body goes to whatever status is declared in its place, so losing one can be about any.
        $answers = array_filter($facts, static fn (Fact $fact): bool => $fact instanceof ResponseFact);
        if (array_intersect($statuses, [OperationDraft::REDIRECT_RANGE, OperationDraft::UNREAD_STATUS]) !== []) {
            $statuses = [...$statuses, ...array_map(static fn (ResponseFact $fact): string => $fact->status, array_values($answers))];
        }
        $statuses = array_values(array_unique($statuses));

        // And the other way about: the body a stand-in hands to a status is one the lost fact could have replaced.
        $doubtful = array_merge($statuses, ...array_map(OperationDraft::standInsFor(...), $statuses));

        $facts = array_filter($facts, static fn (Fact $fact): bool => match (true) {
            $fact instanceof ResponseExamplesFact => ! in_array($fact->status, $doubtful, true),
            $fact instanceof OpenApiFact => ! in_array($fact->status(), $doubtful, true) || ! str_starts_with($fact->target, "/responses/{$fact->status()}/content"),
            default => true,
        });
        $facts = array_map(static fn (Fact $fact): Fact => $fact instanceof ResponseFact && in_array($fact->status, $doubtful, true) ? self::widened($fact) : $fact, $facts);
        foreach ($statuses as $status) {
            $facts[] = new ResponseFact($status, Contribution::fallback(), description: ReasonPhrase::of($status), mediaType: '*/*', schema: []);
        }

        return $facts;
    }

    /** The same answer, with a body of any shape in place of the one it gives. */
    private static function widened(ResponseFact $fact): ResponseFact
    {
        return new ResponseFact(
            $fact->status,
            $fact->by,
            description: $fact->description,
            statusRead: $fact->statusRead,
            mediaType: $fact->schema === null ? null : $fact->mediaType,
            schema: $fact->schema === null ? null : [],
            namesMediaType: $fact->namesMediaType,
        );
    }
}
