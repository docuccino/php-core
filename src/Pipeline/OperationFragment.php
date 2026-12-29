<?php

declare(strict_types=1);

namespace Docuccino\Core\Pipeline;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Document\Operation;
use Docuccino\Core\Extensions\Context\RouteNotes;
use Docuccino\Core\Extensions\Contracts\RouteNoteCollector;
use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Facts\Fact;
use Docuccino\Core\Facts\FactReader;
use Docuccino\Core\Facts\ValueReader;
use Docuccino\Core\Support\Hydrate;

/**
 * The result of processing one route: the frozen operation, its OAS path and HTTP method, the
 * diagnostics raised while building it, and the transitive closure of component schemas, response
 * components and security schemes it *references* — not just the ones it happened to register first.
 * Carrying that closure plus the diagnostics makes a fragment self-contained, so a warm cache hit
 * reconstructs the operation, restores every component it points at and replays its diagnostics
 * without the type engine — and can't leave a dangling `$ref` when the route that first owned a
 * shared component goes away.
 *
 * Its {@see $notes} are the same idea for a finding the whole DOCUMENT reports rather than this route:
 * they travel here and are replayed into their {@see RouteNoteCollector} on every build, so the summary a
 * document transformer publishes is the same warm as cold ({@see RouteNotes}).
 *
 * Its {@see $facts} are what the extensions stated while building it, in order, so whoever reads the facts of
 * a build is told the same whether an operation was built here, in a worker or on an earlier run.
 *
 * What a fragment does NOT carry is an identity: the id tree is stamped on the way out
 * ({@see OperationIdentities}), so one stored entry serves every document whose shaping config
 * matches rather than one entry per document.
 *
 * A webhook is the same unit under a different heading — an operation the API promises to call — so it
 * travels as a fragment too, with {@see $webhook} set and {@see $path} holding its name.
 *
 * @internal
 */
final readonly class OperationFragment
{
    /**
     * @param  list<Diagnostic>  $diagnostics
     * @param  array<string, array<string, mixed>>  $componentSchemas  name → schema this operation references (transitive closure)
     * @param  array<string, string>  $componentSchemaIds  name → schemaId (FQCN) for diff identity
     * @param  array<string, array<string, mixed>>  $componentResponses  name → response component this operation references (transitive closure)
     * @param  ?string  $actionClass  the controller/action class this route dispatches to, if any
     * @param  array<string, string>  $componentSchemaBases  name → the name that schema asked for, so a warm hit re-registers off the ask and not off a slot the build it was cached in happened to give it
     * @param  array<string, array<string, mixed>>  $componentSecuritySchemes  name → the security scheme this operation's `security` requirement names
     * @param  array<string, string>  $componentResponseBases  name → the name that response asked for, for the same reason the schema bases exist
     * @param  array<string, string>  $componentSecuritySchemeBases  name → the name that scheme asked for
     * @param  array<string, array<string, list<string>>>  $notes  {@see RouteNotes} channel → key → values this route contributed to a document-level aggregate
     * @param  bool  $webhook  whether this operation is published under `webhooks` instead of `paths`, in which case {@see $path} is the webhook's name rather than a path template
     * @param  list<Fact>  $facts
     */
    public function __construct(
        public string $path,
        public string $method,
        public Operation $operation,
        public string $routeSignature,
        public array $diagnostics = [],
        public array $componentSchemas = [],
        public array $componentSchemaIds = [],
        public array $componentResponses = [],
        public ?string $actionClass = null,
        public array $componentSchemaBases = [],
        public array $componentSecuritySchemes = [],
        public array $componentResponseBases = [],
        public array $componentSecuritySchemeBases = [],
        public array $notes = [],
        public bool $webhook = false,
        public array $facts = [],
    ) {}

    /**
     * The same fragment with every component reference put through a rename map — what a warm cache
     * hit needs when the component it restores lands under a name other than the one it was cached
     * with, because a route added since took that name first. Without it the restored operation would
     * keep `$ref`-ing a name now held by a DIFFERENT class's shape.
     *
     * @param  array<string, string>  $schemas  cached schema name → the name it registered under now
     * @param  array<string, string>  $responses  the same for `components.responses`
     * @param  array<string, string>  $securitySchemes  the same for `components.securitySchemes`, which a `security` requirement names directly rather than through a `$ref`
     */
    public function withRenamedComponents(array $schemas, array $responses, array $securitySchemes = []): self
    {
        if ($schemas === [] && $responses === [] && $securitySchemes === []) {
            return $this;
        }

        $operation = ComponentNames::rename($this->operation->toArray(), $schemas);
        $operation = ComponentNames::rename($operation, $responses, 'responses');
        if ($securitySchemes !== [] && $this->operation->security !== null) {
            $operation['security'] = self::renameSecurity($this->operation->security, $securitySchemes);
        }

        $schemaIds = [];
        foreach ($this->componentSchemaIds as $name => $id) {
            $schemaIds[$schemas[$name] ?? $name] = $id;
        }

        $bases = [];
        foreach ($this->componentSchemaBases as $name => $base) {
            $bases[$schemas[$name] ?? $name] = $base;
        }

        /** @var array<string, mixed> $operation */
        return new self(
            path: $this->path,
            method: $this->method,
            operation: Operation::fromArray($operation),
            routeSignature: $this->routeSignature,
            diagnostics: $this->diagnostics,
            componentSchemas: ComponentNames::rekey($this->componentSchemas, $schemas),
            componentSchemaIds: $schemaIds,
            componentResponses: ComponentNames::rekey($this->componentResponses, $responses),
            actionClass: $this->actionClass,
            componentSchemaBases: $bases,
            componentSecuritySchemes: ComponentNames::rekey($this->componentSecuritySchemes, $securitySchemes),
            componentResponseBases: ComponentNames::rekey($this->componentResponseBases, $responses),
            componentSecuritySchemeBases: ComponentNames::rekey($this->componentSecuritySchemeBases, $securitySchemes),
            notes: $this->notes,
            webhook: $this->webhook,
            facts: $this->facts,
        );
    }

    /**
     * The same fragment carrying `$operation` — what {@see OperationIdentities} stamping the id tree
     * hands back, on the cold path and the warm one alike.
     */
    public function withOperation(Operation $operation): self
    {
        return new self(
            path: $this->path,
            method: $this->method,
            operation: $operation,
            routeSignature: $this->routeSignature,
            diagnostics: $this->diagnostics,
            componentSchemas: $this->componentSchemas,
            componentSchemaIds: $this->componentSchemaIds,
            componentResponses: $this->componentResponses,
            actionClass: $this->actionClass,
            componentSchemaBases: $this->componentSchemaBases,
            componentSecuritySchemes: $this->componentSecuritySchemes,
            componentResponseBases: $this->componentResponseBases,
            componentSecuritySchemeBases: $this->componentSecuritySchemeBases,
            notes: $this->notes,
            webhook: $this->webhook,
            facts: $this->facts,
        );
    }

    /**
     * A `security` requirement names its scheme as a KEY, not through a `$ref`, so the schema rewriter
     * cannot reach it — this is the same repointing for that one shape.
     *
     * @param  list<array<string, mixed>>  $security
     * @param  array<string, string>  $renames
     * @return list<array<string, mixed>>
     */
    private static function renameSecurity(array $security, array $renames): array
    {
        $out = [];

        foreach ($security as $requirement) {
            $renamed = [];
            foreach ($requirement as $name => $scopes) {
                $renamed[$renames[(string) $name] ?? (string) $name] = $scopes;
            }

            $out[] = $renamed;
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'path' => $this->path,
            'method' => $this->method,
            'operation' => $this->operation->toArray(),
            'routeSignature' => $this->routeSignature,
            'diagnostics' => array_map(static fn (Diagnostic $d): array => $d->toArray(), $this->diagnostics),
            'componentSchemas' => $this->componentSchemas,
            'componentSchemaIds' => $this->componentSchemaIds,
            'componentResponses' => $this->componentResponses,
            'actionClass' => $this->actionClass,
            'componentSchemaBases' => $this->componentSchemaBases,
            'componentSecuritySchemes' => $this->componentSecuritySchemes,
            'componentResponseBases' => $this->componentResponseBases,
            'componentSecuritySchemeBases' => $this->componentSecuritySchemeBases,
            'notes' => $this->notes,
            'webhook' => $this->webhook,
            'facts' => array_map(static fn (Fact $fact): array => $fact->toArray(), $this->facts),
        ];
    }

    /**
     * Null where a fact in it cannot be read back whole, because a fragment with fewer facts than the build
     * stated is a different one.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        $reader = new ValueReader;
        $facts = [];
        foreach ($reader->list($data['facts'] ?? [], 'facts') as $index => $fact) {
            $facts[] = FactReader::read($fact, "facts[{$index}]", $reader);
        }
        if ($reader->problems() !== []) {
            return null;
        }

        /** @var array<string, mixed> $operation */
        $operation = is_array($data['operation'] ?? null) ? $data['operation'] : [];

        return new self(
            path: is_string($data['path'] ?? null) ? $data['path'] : '',
            method: is_string($data['method'] ?? null) ? $data['method'] : 'get',
            operation: Operation::fromArray($operation),
            routeSignature: is_string($data['routeSignature'] ?? null) ? $data['routeSignature'] : '',
            diagnostics: Hydrate::listOf($data['diagnostics'] ?? null, Diagnostic::fromArray(...)),
            componentSchemas: Hydrate::mapOfArrays($data['componentSchemas'] ?? null),
            componentSchemaIds: Hydrate::stringMap($data['componentSchemaIds'] ?? null),
            componentResponses: Hydrate::mapOfArrays($data['componentResponses'] ?? null),
            actionClass: Hydrate::stringOrNull($data['actionClass'] ?? null),
            componentSchemaBases: Hydrate::stringMap($data['componentSchemaBases'] ?? null),
            componentSecuritySchemes: Hydrate::mapOfArrays($data['componentSecuritySchemes'] ?? null),
            componentResponseBases: Hydrate::stringMap($data['componentResponseBases'] ?? null),
            componentSecuritySchemeBases: Hydrate::stringMap($data['componentSecuritySchemeBases'] ?? null),
            notes: Hydrate::mapOf($data['notes'] ?? null, static fn (array $keys): array => array_map(
                static fn (mixed $values): array => Hydrate::stringList($values),
                $keys,
            )),
            webhook: ($data['webhook'] ?? null) === true,
            facts: array_values(array_filter($facts)),
        );
    }
}
