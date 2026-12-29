<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Contract\Pointer;
use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Support\Arr;
use Docuccino\Core\Support\Json;
use Docuccino\Core\Support\JsonValue;
use JsonException;

/**
 * The types and facts read out of a bundle (docs/design/multi-language.md §4), facts by their operation.
 *
 * What cannot be read is left out and named in {@see problems()}, and reading never throws.
 * Its size is limited here, and what each type may spell by {@see TypeReader}.
 *
 * @internal
 */
final class FactsBundle
{
    /** How many bytes a bundle may have, asked before any of it is decoded: 16 MiB. */
    public const int MAX_BYTES = 16_777_216;

    /** The methods an operation may answer, as facts.schema.json lists them. */
    private const array METHODS = ['GET', 'PUT', 'POST', 'DELETE', 'OPTIONS', 'HEAD', 'PATCH', 'TRACE', 'QUERY'];

    /**
     * By method, path and host (`''` for none, and in lower case, since hosts are alike in any), each fact by where
     * it is in the bundle. Null for an operation left out, which nothing brings back.
     *
     * @var array<string, array<string, array<string, array{facts: array<string, Fact>, group: string|null}|null>>>
     */
    private array $operations = [];

    /** @var array<array-key, array<string, mixed>> by name, which PHP makes a number where it looks like one */
    private array $securitySchemes = [];

    /** @var array<array-key, TypeDeclaration> by the key references name them by */
    private array $types = [];

    /** @param  list<array<string, mixed>>|null  $documentSecurity */
    private function __construct(
        private readonly ValueReader $reader,
        private readonly ?array $documentSecurity,
    ) {}

    /**
     * @param  list<array<string, mixed>>|null  $documentSecurity  what the settings of the document ask of an operation
     *                                                             that names no requirement of its own
     */
    public static function read(string $json, ?array $documentSecurity = null): self
    {
        $reader = new ValueReader;
        $bundle = new self($reader, $documentSecurity);

        if (strlen($json) > self::MAX_BYTES) {
            $reader->report('bundle', 'has more than '.self::MAX_BYTES.' bytes');

            return $bundle;
        }

        try {
            $root = $reader->object(JsonValue::decode($json), 'bundle');
        } catch (JsonException) {
            $reader->report('bundle', 'is not JSON, or is nested too deeply to read');

            return $bundle;
        }

        if ($root === null) {
            return $bundle;
        }

        $version = $root['facts'] ?? null;
        if (! is_string($version) || preg_match('/\A0\.\d+\z/', $version) !== 1) {
            $reader->report('bundle.facts', 'is not a version this reads, which is 0.x');

            return $bundle;
        }

        $reader->reportUnread($root, ['facts', 'adapter', 'packages', 'securitySchemes', 'types', 'operations'], 'bundle');

        if (array_key_exists('securitySchemes', $root)) {
            $bundle->securitySchemes($root['securitySchemes']);
        }

        if (array_key_exists('types', $root)) {
            $bundle->types = TypeReader::read($root['types'], $reader);
        }

        foreach ($reader->list($root['operations'] ?? null, 'operations') as $index => $operation) {
            $bundle->operation($operation, "operations[{$index}]");
        }
        $bundle->widenWhatIsLost();

        return $bundle;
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

    /** What the default tag of an operation is made from, where the bundle says. */
    public function group(string $method, string $path, ?string $host = null): ?string
    {
        return $this->operations[$method][$path][strtolower($host ?? '')]['group'] ?? null;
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
                $slot = $components->declareSchema((string) $key, $type->component, $type->schema, $id, $type->namespace);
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
     * Has every type, and every fact, that leads to a type nobody could read accept anything.
     */
    private function widenWhatIsLost(): void
    {
        // All of them as they were sent, since a type already widened no longer shows what it led to.
        $schemas = [];
        foreach ($this->types as $key => $type) {
            $schemas[TypeReferences::to((string) $key)] = $type->schema;
        }
        foreach ($this->typedFacts() as $at => [$fact]) {
            $schemas[$at] = $fact->schema() ?? [];
        }

        $lost = TypeReferences::lost($schemas);
        $this->types = TypeReader::widened($this->types, $lost, $this->reader);
        foreach ($this->typedFacts() as $at => [$fact, $method, $path, $host]) {
            if (isset($lost[$at], $this->operations[$method][$path][$host])) {
                $this->reader->report($at, "leads to `{$lost[$at]}`, which is no type that was read, so anything is accepted");
                $this->operations[$method][$path][$host]['facts'][$at] = $fact->withSchema([]);
            }
        }
    }

    /** @return iterable<string, array{TypedFact, string, string, string}> by where each is, with its operation */
    private function typedFacts(): iterable
    {
        foreach ($this->operations as $method => $paths) {
            foreach ($paths as $path => $hosts) {
                foreach ($hosts as $host => $operation) {
                    foreach ($operation['facts'] ?? [] as $at => $fact) {
                        if ($fact instanceof TypedFact) {
                            yield $at => [$fact, $method, $path, (string) $host];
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

    private function operation(mixed $value, string $at): void
    {
        $operation = $this->reader->object($value, $at);
        if ($operation === null) {
            return;
        }

        $this->reader->reportUnread($operation, ['method', 'path', 'host', 'handler', 'group', 'security', 'authorization', 'facts'], $at);

        // Where the entry belongs, as near as can be told. One that is not written as it should be may be about an
        // operation that is, and restrict it, so neither is published.
        $method = is_string($operation['method'] ?? null) ? strtoupper(trim($operation['method'])) : '';
        $path = is_string($operation['path'] ?? null) ? self::canonical($operation['path']) : null;
        $host = is_string($operation['host'] ?? null) ? strtolower($operation['host']) : '';

        $read = $this->entry($operation, $path, $at);
        if ($path === null || ! in_array($method, self::METHODS, true)) {
            return;
        }

        if (array_key_exists($host, $this->operations[$method][$path] ?? [])) {
            $this->reader->report($at, 'is a second entry for one operation, so the operation is left out');
            $read = null;
        }

        $this->operations[$method][$path][$host] = $read;
    }

    /**
     * @param  array<array-key, mixed>  $operation
     * @return array{facts: array<string, Fact>, group: string|null}|null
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

        $facts = $this->operationFacts($operation['facts'] ?? null, $at.'.facts');

        $security = SecurityFactReader::requirements($operation['security'] ?? null, $at.'.security', $this->reader);
        $requires = AuthorizationFactReader::requirements($operation['authorization'] ?? null, $at.'.authorization', $this->reader);
        if ($facts === null || $security === null || $requires === null) {
            return null;
        }

        // Both go through a draft, so what counts as the same is what publishes the same.
        $by = Contribution::integration('bundle');
        $said = Access::of(self::draft([new SecurityFact($security, $by), new AuthorizationFact($requires, $by)]), null);
        foreach (Access::of(self::draft($facts), $this->documentSecurity) as $member => $found) {
            if ($said[$member] !== $found) {
                $this->reader->report("{$at}.{$member}", 'is not what the facts and the document\'s own security add up to, so the operation is left out');

                return null;
            }
        }

        return ['facts' => $this->withPathsRequired($facts, $at.'.facts'), 'group' => $this->reader->optionalText($operation, 'group', $at)];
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

    /** @return array<string, Fact>|null */
    private function operationFacts(mixed $value, string $at): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $this->reader->report($at, 'is not a list, so its operation is left out');

            return null;
        }

        $facts = [];
        $leftOut = false;
        foreach ($value as $index => $sent) {
            $fact = FactReader::read($sent, "{$at}[{$index}]", $this->reader);
            if ($fact !== null) {
                $facts["{$at}[{$index}]"] = $fact;
            } elseif (FactReader::mayRestrict($sent)) {
                $this->reader->report("{$at}[{$index}]", 'may say who can use the operation, so the operation is left out');
                $leftOut = true;
            }
        }

        return $leftOut ? null : $facts;
    }
}
