<?php

declare(strict_types=1);

namespace Docuccino\Core\Extensions\Schema;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Draft\SchemaNotes;
use Docuccino\Core\Identity\IdentityGenerator;
use Docuccino\Core\Support\Json;

/**
 * Accumulates the reusable schema/response/security-scheme components hoisted during a build:
 * structurally-equal registrations of ONE identity dedupe and a genuine name collision gets a suffix.
 * The `schemaId` hint (an FQCN) is remembered per component, so {@see schemaNodeIds()} can pin the diff
 * identity of a class-backed component via {@see IdentityGenerator::namedSchemaId()}.
 *
 * The name a registration lands on is a PROVISIONAL slot; what it ASKED to be called is kept beside it,
 * because that plus the identity is what the rename accessors publish from ({@see ComponentNames}).
 *
 * @phpstan-import-type Claim from ComponentNames
 *
 * @phpstan-type Snapshot array{schemas: array<string, array<string, mixed>>, schemaIds: array<string, string>, schemaBases: array<string, string>, reservedIds: array<string, string>, responses: array<string, array<string, mixed>>, responseBases: array<string, string>, securitySchemes: array<string, array<string, mixed>>, securitySchemeBases: array<string, string>, diagnostics: list<Diagnostic>}
 */
final class ComponentRegistry
{
    /**
     * @var array<string, array<string, mixed>>
     */
    private array $schemas = [];

    /**
     * @var array<string, string>
     */
    private array $schemaIds = [];

    /**
     * The name each registration asked to be called, before any collision suffix: final name → base.
     * A warm cache hit re-registers off this rather than off the name it was cached under, so a
     * suffix a since-deleted route once pushed it onto cannot outlive that route.
     *
     * @var array<string, string>
     */
    private array $schemaBases = [];

    /**
     * Names reserved for a schema identity before its body exists, so a self-reference found
     * mid-expansion resolves to the same (possibly suffixed) name.
     *
     * @var array<string, string> final name → schemaId
     */
    private array $reservedIds = [];

    /**
     * The namespaces that arrived with an identity ({@see declareSchema()}), so nothing reads one out of it.
     *
     * @var array<string, list<string>> schemaId → segments
     */
    private array $declaredNamespaces = [];

    /**
     * The identities that are one instance of a generic type each: the identity they share, what the arguments count
     * as, and the longer names to try.
     *
     * @var array<string, array{of: string, counted: list<string>, longer: list<string>}> by schemaId
     */
    private array $instances = [];

    /**
     * The first suffix {@see declareSchema()} has not yet tried for a name, so filing many under one does not
     * count up from 2 for each. Forgotten whenever a slot is freed.
     *
     * @var array<string, int>
     */
    private array $nextSuffixes = [];

    /**
     * Reusable response components for `components.responses` — a whole response one extension
     * registers once and many operations reference.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $responses = [];

    /**
     * The name each response registration asked for, before any collision suffix: final slot → base.
     * Same job as {@see $schemaBases}, one bucket over.
     *
     * @var array<string, string>
     */
    private array $responseBases = [];

    /**
     * Security schemes contributed by integrations, e.g. Sanctum `bearer` or Passport `oauth2` when
     * the package is installed and config set no scheme. The assembler merges these under the config
     * schemes, so explicit config wins.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $securitySchemes = [];

    /**
     * The name each security-scheme registration asked for: final slot → base.
     *
     * @var array<string, string>
     */
    private array $securitySchemeBases = [];

    /**
     * @var list<Diagnostic>
     */
    private array $diagnostics = [];

    /** Bumped by every entry point that can change what a bucket claims; invalidates {@see settled()}. */
    private int $revision = 0;

    /**
     * @var array<string, array{int, array{array<string, string>, array<string, array<string, string>>}}>
     */
    private array $settlements = [];

    /**
     * Register a named schema and return the `{"$ref": …}` array pointing at its final name.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public function reference(string $name, array $schema, ?string $schemaId = null): array
    {
        return ['$ref' => '#/components/schemas/'.$this->registerSchema($name, $schema, $schemaId)];
    }

    /**
     * Register a named schema, returning the final component name (suffixed on genuine collision).
     * A structurally-identical re-registration of the same identity is deduped; see {@see mergesInto()}
     * for why two identities are never merged, however alike their bytes.
     *
     * A component is published as registered, so the notes a schema carries beside its descriptions are
     * rendered beneath them here ({@see SchemaNotes}).
     *
     * @param  array<string, mixed>  $schema
     */
    public function registerSchema(string $name, array $schema, ?string $schemaId = null): string
    {
        $this->revision++;
        $base = self::sanitize($name);
        $schema = SchemaNotes::rendered($schema);

        if ($schemaId !== null) {
            // Same identity (same class FQCN) already registered — reuse it, so one class is one
            // component however often it's referenced.
            $existing = array_search($schemaId, $this->schemaIds, true);
            if ($existing !== false) {
                return (string) $existing;
            }

            // Materialise into the name reserved up front for a self-referential class whose
            // cycle-breaking $ref went out during expansion.
            $reserved = array_search($schemaId, $this->reservedIds, true);
            if ($reserved !== false) {
                $reserved = (string) $reserved;
                unset($this->reservedIds[$reserved]);
                $this->schemas[$reserved] = $schema;
                $this->schemaIds[$reserved] = $schemaId;

                return $reserved;
            }
        }

        if (! isset($this->schemas[$base]) && ! isset($this->reservedIds[$base])) {
            $this->store($base, $base, $schema, $schemaId);

            return $base;
        }

        if (isset($this->schemas[$base]) && $this->mergesInto($base, $schema, $schemaId)) {
            return $base;
        }

        $suffixed = $base;
        $n = 1;
        while (
            (isset($this->schemas[$suffixed]) && ! $this->mergesInto($suffixed, $schema, $schemaId))
            || isset($this->reservedIds[$suffixed])
        ) {
            $n++;
            $suffixed = $base.'_'.$n;
        }

        if (! isset($this->schemas[$suffixed])) {
            $this->store($suffixed, $base, $schema, $schemaId);
        }

        return $suffixed;
    }

    /**
     * Whether a registration may collapse into the schema already occupying a slot: same identity, same
     * bytes. Equal bytes alone are not enough — two DISTINCT classes whose shapes happen to coincide get
     * two components, at the cost of one redundant component in the rare case that they do.
     *
     * The alternatives are both worse. Identifying a merged component by its CONTENT stops the differ
     * tracking a class across a body change, so every edit reads as remove + add; identifying it by the
     * SET of contributors mutates an existing id whenever another class joins — a distant part of the
     * application renaming one it never touched. Dropping the newcomer's identity is the same defect a
     * step further on: the survivor would carry whichever id registered first, which is route order.
     *
     * A schema that names no identity has none to lose, so two of those with equal bytes are one claim
     * and still merge — that is the same-class case, which is what dedupe is for.
     *
     * The comparison is the slot's CLAIM ({@see claim()}) — everything that makes one registration a
     * different component from another. Its base is not compared because the slot already fixes it: a
     * registration only ever meets slots on its own base's suffix chain.
     *
     * @param  array<string, mixed>  $schema
     */
    private function mergesInto(string $slot, array $schema, ?string $schemaId): bool
    {
        $occupant = $this->claimOf($slot);

        return $this->claim($occupant['base'], $schema, $schemaId) === $occupant;
    }

    /**
     * What one registration claims, which is the whole of what makes two of them different: the name it
     * asked for, the identity behind it and that identity's namespace, and the bytes it publishes — the
     * last standing in for the identity a schema that names none doesn't have.
     *
     * Three readers owe each other agreement. {@see mergesInto()} decides whether two registrations are
     * one component, {@see ComponentNames} decides what each is called, and {@see schemaNodeIds()} mints
     * the id each publishes: two slots the first refuses to merge must end up with neither the same name
     * nor the same id. The last two outlive the build's slots, so they read {@see askedBodies()} instead.
     *
     * @param  array<string, mixed>  $schema
     * @return Claim
     */
    private function claim(string $base, array $schema, ?string $schemaId): array
    {
        return [
            'base' => $base,
            'identity' => $schemaId,
            'namespace' => $this->namespaceOf($schemaId),
            'content' => Json::stable($schema),
        ];
    }

    /**
     * The namespace of an identity, outermost first: the one it was declared with, or else its class's.
     *
     * @internal
     *
     * @return list<string>
     */
    public function namespaceOf(?string $schemaId): array
    {
        return $this->declaredNamespaces[$schemaId ?? ''] ?? self::classNamespace($schemaId);
    }

    /**
     * The namespace of an identity nobody declared one for. An identity here is a PHP class name, or a `#[SchemaId]`
     * read like one: its own short name, and any facet hanging off it, are not part of its namespace.
     *
     * @return list<string>
     */
    private static function classNamespace(?string $schemaId): array
    {
        $schemaId ??= '';
        $hash = strpos($schemaId, '#');
        $parts = explode('\\', trim($hash === false ? $schemaId : substr($schemaId, 0, $hash), '\\'));
        array_pop($parts);

        return $parts;
    }

    /**
     * The claim the schema in a slot makes, for a slot that holds one.
     *
     * @return Claim
     */
    private function claimOf(string $slot): array
    {
        return $this->claim($this->schemaBases[$slot] ?? $slot, $this->schemas[$slot], $this->schemaIds[$slot] ?? null);
    }

    /**
     * The node id each registered schema publishes under: slot => id. An FQCN answers for itself
     * ({@see IdentityGenerator::namedSchemaId()}); everything else answers with the rest of its claim
     * ({@see IdentityGenerator::componentSchemaId()}).
     *
     * Two slots the registry refused to merge cannot come to share an id: they differ in an identity, in
     * the name they asked for, or in what {@see askedBodies()} says of them.
     *
     * @internal
     *
     * @return array<string, string>
     */
    public function schemaNodeIds(IdentityGenerator $identity): array
    {
        $bodies = $this->askedBodies('schemas');

        $ids = [];
        foreach (array_keys($this->schemas) as $key) {
            $slot = (string) $key;
            $ids[$slot] = isset($this->schemaIds[$slot])
                ? $this->namedNodeId($this->schemaIds[$slot], $identity)
                : $identity->componentSchemaId($this->schemaBases[$slot] ?? $slot, $bodies[$slot]);
        }

        return $ids;
    }

    /**
     * The node id of a schema with an identity. An instance of a generic type hashes its arguments too.
     *
     * @internal
     */
    public function namedNodeId(string $schemaId, IdentityGenerator $identity): string
    {
        ['of' => $of, 'counted' => $counted] = $this->instances[$schemaId] ?? ['of' => $schemaId, 'counted' => []];

        return $identity->namedSchemaId($of, $counted);
    }

    /**
     * File a schema whose namespace arrives beside its identity, in a free slot named after `$slot`. The caller
     * answers for the identity being new here: nothing is merged, so filing many costs no comparisons.
     *
     * @internal
     *
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $namespace
     * @param  array{of: string, counted: list<string>, longer: list<string>}|null  $instance  as {@see $instances} has it
     */
    public function declareSchema(string $slot, string $base, array $schema, ?string $schemaId, array $namespace, ?array $instance = null): string
    {
        $this->revision++;

        $slot = $wanted = self::sanitize($slot);
        while (isset($this->schemas[$slot]) || isset($this->reservedIds[$slot])) {
            $n = $this->nextSuffixes[$wanted] ?? 2;
            $this->nextSuffixes[$wanted] = $n + 1;
            $slot = $wanted.'_'.$n;
        }

        $this->store($slot, self::sanitize($base), $schema, $schemaId);
        if ($schemaId !== null) {
            $this->declaredNamespaces[$schemaId] = $namespace;
            if ($instance !== null) {
                $this->instances[$schemaId] = $instance;
            }
        }

        return $slot;
    }

    /**
     * File a schema in the slot it landed on, remembering the name it asked for.
     *
     * @param  array<string, mixed>  $schema
     */
    private function store(string $slot, string $base, array $schema, ?string $schemaId): void
    {
        $this->schemas[$slot] = $schema;
        $this->schemaBases[$slot] = $base;
        if ($schemaId !== null) {
            $this->schemaIds[$slot] = $schemaId;
        }
    }

    /**
     * Replace a registered schema's body, but only where the name still holds the identity the caller
     * expects. For a caller that learns what a body refers to only once every schema has its slot; nothing
     * else should need it.
     *
     * @param  array<string, mixed>  $schema
     */
    public function replaceSchema(string $name, array $schema, ?string $schemaId): void
    {
        $this->revision++;
        if (isset($this->schemas[$name]) && ($this->schemaIds[$name] ?? null) === $schemaId) {
            $this->schemas[$name] = $schema;
        }
    }

    /**
     * Reserve the final component name for a schema identity before its body is built, so a
     * self-reference found mid-expansion can `$ref` the exact name — collision suffix included —
     * that the schema will materialise under. The registry is the sole owner of component naming:
     * reserving one identity twice gives the same name, and a reservation occupies the namespace so
     * a different identity gets suffixed past it.
     */
    public function reserveSchemaName(string $name, string $schemaId): string
    {
        $this->revision++;

        // Already materialised or reserved under this identity — reuse that name.
        $existing = array_search($schemaId, $this->schemaIds, true);
        if ($existing !== false) {
            return (string) $existing;
        }
        $reserved = array_search($schemaId, $this->reservedIds, true);
        if ($reserved !== false) {
            return (string) $reserved;
        }

        $name = self::sanitize($name);
        $final = $name;
        $n = 1;
        while (isset($this->schemas[$final]) || isset($this->reservedIds[$final])) {
            $n++;
            $final = $name.'_'.$n;
        }

        $this->reservedIds[$final] = $schemaId;
        $this->schemaBases[$final] = $name;

        return $final;
    }

    /**
     * `$schema` with each reference to a component schema made to the one `$to` names, wherever a schema makes one: a
     * property only called `default` holds a schema, and what an `example` states does not.
     *
     * @param  array<string, mixed>  $schema
     * @param  callable(string): string  $to
     * @return array<string, mixed>
     */
    public function withSchemaReferences(array $schema, callable $to): array
    {
        $names = [];
        foreach (array_unique(ComponentNames::referenced($schema)) as $name) {
            $named = $to($name);
            if ($named !== $name) {
                $names[$name] = $named;
            }
        }

        return ComponentNames::rename($schema, $names);
    }

    /**
     * The name each schema is published under, where that differs from the provisional slot
     * registration handed it: slot → published name. Derived from what the claims say about
     * themselves, so it survives a build whose routes were discovered in another order — and, being
     * computed from the finished registry, it is the same on a warm cache hit, where nothing
     * re-registers.
     *
     * @return array<string, string>
     */
    public function schemaRenames(): array
    {
        return $this->settled('schemas')[0];
    }

    /**
     * One bucket's settled renames and contests, computed once per revision — the rename accessor and
     * the collision report both want the same answer, and settling is a fixed point over every claim.
     *
     * @return array{array<string, string>, array<string, array<string, string>>}
     */
    private function settled(string $bucket): array
    {
        [$revision, $settlement] = $this->settlements[$bucket] ?? [-1, null];
        if ($revision === $this->revision && $settlement !== null) {
            return $settlement;
        }

        $settlement = ComponentNames::settlement(match ($bucket) {
            'schemas' => $this->schemaClaims(),
            'responses' => $this->namedClaims($this->askedBodies('responses'), $this->responseBases),
            default => $this->namedClaims($this->securitySchemes, $this->securitySchemeBases),
        });
        $this->settlements[$bucket] = [$this->revision, $settlement];

        return $settlement;
    }

    /**
     * What every registered schema claims, by slot. One with an identity is told apart by that alone, so only the
     * others state their content.
     *
     * @return array<string, Claim>
     */
    private function schemaClaims(): array
    {
        $bodies = $this->askedBodies('schemas');

        $claims = [];
        foreach (array_keys($this->schemas) as $key) {
            $slot = (string) $key;
            $identity = $this->schemaIds[$slot] ?? null;
            $claims[$slot] = [
                'base' => $this->schemaBases[$slot] ?? $slot,
                'identity' => $identity,
                'namespace' => $this->namespaceOf($identity),
                'content' => $identity === null ? Json::stable($bodies[$slot]) : '',
                'longer' => $this->instances[$identity ?? '']['longer'] ?? [],
            ];
        }

        return $claims;
    }

    /**
     * The bodies of a bucket that name no identity, as names and ids read them: a slot is whatever the build met
     * first, so each `$ref` is spelled as the name its component asked for. Two bodies that say the same that way
     * refer to different components of one name, and are spelled with what those are instead.
     *
     * @param  'schemas'|'responses'  $bucket
     * @return array<string, array<string, mixed>>
     */
    private function askedBodies(string $bucket): array
    {
        [$bodies, $bases] = $bucket === 'schemas'
            ? [array_diff_key($this->schemas, $this->schemaIds), $this->schemaBases]
            : [$this->responses, $this->responseBases];

        $schemas = self::askedRenames($this->schemaBases);
        $responses = self::askedRenames($this->responseBases);
        if ($schemas === [] && $responses === []) {
            return $bodies;
        }

        $alike = [];
        foreach ($bodies as $slot => $body) {
            $bodies[$slot] = ComponentNames::rename(ComponentNames::rename($body, $schemas), $responses, 'responses');
            $alike[Json::stable([$bases[$slot] ?? $slot, $bodies[$slot]])][] = (string) $slot;
        }

        // A sibling asking for the same name may change what a body is called, so only the ones it ties with are spelled out.
        $tied = array_merge(...array_values(array_filter($alike, static fn (array $slots): bool => count($slots) > 1)));

        return array_replace($bodies, $this->spelledOut($bucket, $tied));
    }

    /**
     * Each slot that is not the name asked for → that name.
     *
     * @param  array<string, string>  $bases
     * @return array<string, string>
     */
    private static function askedRenames(array $bases): array
    {
        $renames = [];
        foreach ($bases as $slot => $base) {
            if ($base !== (string) $slot) {
                $renames[$slot] = $base;
            }
        }

        return $renames;
    }

    /**
     * The bodies in some slots of a bucket, with each `$ref` spelled as what its component is: its identity, or where
     * it has none a hash. That starts as the name it asked for and how many components it reaches, and each round
     * hashes every body again with the hashes before it, so it sees one `$ref` further. A body is what it reads after
     * two rounds for each one it reaches: enough to see them all, and nothing else in the document has a say in it.
     *
     * @param  'schemas'|'responses'  $bucket
     * @param  list<string>  $slots
     * @return array<string, array<string, mixed>>
     */
    private function spelledOut(string $bucket, array $slots): array
    {
        $reached = [];
        foreach ($slots as $slot) {
            $reached += $this->reachedFrom($bucket, $slot);
        }

        $spelled = ['schemas' => array_map(static fn (string $identity): string => '\\'.$identity, $this->schemaIds), 'responses' => []];
        $starts = $rounds = [];
        foreach ($reached as $key => [$kind, $slot]) {
            $count = count($this->reachedFrom($kind, $slot));
            $starts[$key] = (($kind === 'schemas' ? $this->schemaBases : $this->responseBases)[$slot] ?? $slot).' '.$count;
            $spelled[$kind][$slot] = $starts[$key];
            if ($kind === $bucket) {
                $rounds[$slot] = 2 * $count;
            }
        }

        $bodies = [];
        for ($round = 1; $round <= max([0, ...$rounds]); $round++) {
            $before = $spelled;
            foreach ($reached as $key => [$kind, $slot, $body]) {
                $body = ComponentNames::rename(ComponentNames::rename($body, $before['schemas']), $before['responses'], 'responses');
                $spelled[$kind][$slot] = hash('sha256', Json::stable([$starts[$key], $body]));
                if ($kind === $bucket && $round === $rounds[$slot]) {
                    $bodies[$slot] = $body;
                }
            }
        }

        return array_intersect_key($bodies, array_flip($slots));
    }

    /**
     * What a component leads to, itself included, as far as the first component with an identity on each way.
     *
     * @param  'schemas'|'responses'  $bucket
     * @return array<string, array{'schemas'|'responses', string, array<string, mixed>}> bucket, slot and body
     */
    private function reachedFrom(string $bucket, string $slot): array
    {
        $reached = [];
        /** @var list<array{'schemas'|'responses', string}> $pending */
        $pending = [[$bucket, $slot]];
        while ($pending !== []) {
            [$kind, $slot] = array_pop($pending);
            $body = $kind === 'schemas' ? $this->schemas[$slot] ?? null : $this->responses[$slot] ?? null;
            if ($body === null || isset($reached[$kind.'/'.$slot]) || ($kind === 'schemas' && isset($this->schemaIds[$slot]))) {
                continue;
            }

            $reached[$kind.'/'.$slot] = [$kind, $slot, $body];
            foreach (['schemas', 'responses'] as $to) {
                foreach (ComponentNames::referenced($body, $to) as $next) {
                    $pending[] = [$to, $next];
                }
            }
        }

        return $reached;
    }

    /**
     * One diagnostic per name two or more registrations contested, in any bucket, naming every claimant
     * and the name it was published under. A namespace- or content-derived name is only ever the
     * automatic answer, so the warning's job is to offer the better one: `#[SchemaName]` for a schema,
     * or a distinct registrar-chosen name for the other two.
     *
     * @return list<Diagnostic>
     */
    public function nameCollisions(): array
    {
        return [
            ...$this->collisionsIn('schemas', 'Those names are stable but automatic — name the shapes yourself with #[SchemaName] on the source classes.'),
            ...$this->givenNameCollisions(),
        ];
    }

    /**
     * The same for what has a name somebody gave it. A facts bundle has it under the name it is published by, so
     * these are known only where it was registered.
     *
     * @return list<Diagnostic>
     */
    public function givenNameCollisions(): array
    {
        return [
            ...$this->collisionsIn('responses', 'Those names are stable but automatic — register the distinct ones under names of their own.'),
            ...$this->collisionsIn('securitySchemes', 'Those names are stable but automatic — two definitions under one scheme name usually means one document is describing two audiences.'),
        ];
    }

    /**
     * @return list<Diagnostic>
     */
    private function collisionsIn(string $bucket, string $help): array
    {
        $contests = $this->settled($bucket)[1];
        ksort($contests);

        $out = [];
        foreach ($contests as $contested => $claimants) {
            ksort($claimants);

            $named = [];
            foreach ($claimants as $published => $identity) {
                $named[] = $identity.' as "'.$published.'"';
            }

            $out[] = new Diagnostic(
                severity: Severity::Warning,
                code: 'components.name-collision',
                message: sprintf('Component name "%s" is claimed by distinct entries of components.%s; each was published under its own name (%s).', $contested, $bucket, implode(', ', $named)),
                help: $help,
            );
        }

        return $out;
    }

    /**
     * Register a reusable response component and return the `{"$ref": …}` array pointing at its
     * final name. Mirrors {@see reference()} for schemas.
     *
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    public function referenceResponse(string $name, array $response): array
    {
        return ['$ref' => '#/components/responses/'.$this->registerResponse($name, $response)];
    }

    /**
     * Register a named response component, returning the SLOT it landed in. A shared response like
     * `ProblemUnauthenticated` dedupes to one hoist however many operations reference it.
     *
     * @param  array<string, mixed>  $response
     */
    public function registerResponse(string $name, array $response, ?string $base = null): string
    {
        return $this->registerNamed($this->responses, $this->responseBases, $name, $response, $base);
    }

    /**
     * Register a security scheme an integration auto-configured; the returned name is the SLOT, and
     * what an operation's `security` requirement references until {@see securitySchemeRenames()}
     * settles it. Dedupes, so a shared `sanctum` hoists once.
     *
     * @param  array<string, mixed>  $definition
     */
    public function registerSecurityScheme(string $name, array $definition, ?string $base = null): string
    {
        return $this->registerNamed($this->securitySchemes, $this->securitySchemeBases, $name, $definition, $base);
    }

    /**
     * Hoist a named body into a component bucket, deduping a structurally-equal body and suffixing a
     * genuine collision. Schemas need name reservation for self-reference cycles, so they keep their
     * own variant in {@see registerSchema()}.
     *
     * The suffix is a SLOT and never a published name ({@see ComponentNames}). `$base` is what the
     * registration asked to be called, which is the slot itself unless a warm cache hit is putting
     * back a component that was cached under a suffix a since-deleted route pushed it onto.
     *
     * @param  array<string, array<string, mixed>>  $bucket
     * @param  array<string, string>  $bases
     * @param  array<string, mixed>  $body
     */
    private function registerNamed(array &$bucket, array &$bases, string $name, array $body, ?string $base): string
    {
        $this->revision++;
        $name = self::sanitize($name);
        $base = $base === null ? $name : self::sanitize($base);

        $slot = $name;
        $n = 1;
        while (isset($bucket[$slot]) && ! self::structurallyEqual($bucket[$slot], $body)) {
            $n++;
            $slot = $name.'_'.$n;
        }

        if (! isset($bucket[$slot])) {
            $bucket[$slot] = $body;
            $bases[$slot] = $base;
        }

        return $slot;
    }

    /**
     * The name each response is published under, where that differs from the slot it registered in.
     * Same derivation as {@see schemaRenames()}: a response has no class identity, so what tells two
     * of them apart is the bytes they publish.
     *
     * @return array<string, string>
     */
    public function responseRenames(): array
    {
        return $this->settled('responses')[0];
    }

    /**
     * The same for `components.securitySchemes`. A registrar-chosen literal like `passport` looks
     * exempt and is not: an app that never called `Passport::tokensCan()` builds a different `passport`
     * definition per distinct scope set, so two of them really do contest the plain name.
     *
     * @return array<string, string>
     */
    public function securitySchemeRenames(): array
    {
        return $this->settled('securitySchemes')[0];
    }

    /**
     * What every registration in a named bucket claims. There is no identity to carry, so the bytes it
     * publishes stand in for one — which is what makes the ladder degenerate to the plain name and a
     * hash of the body.
     *
     * @param  array<string, array<string, mixed>>  $bucket
     * @param  array<string, string>  $bases
     * @return array<string, Claim>
     */
    private function namedClaims(array $bucket, array $bases): array
    {
        $claims = [];
        foreach ($bucket as $name => $body) {
            $claims[(string) $name] = [
                'base' => $bases[$name] ?? (string) $name,
                'identity' => null,
                'namespace' => [],
                'content' => Json::stable($body),
            ];
        }

        return $claims;
    }

    /**
     * A restorable snapshot of the whole registry: a route that fails mid-pipeline after registering
     * components rolls back, so it leaves no orphaned components, diagnostics or leaked name
     * reservations behind.
     *
     * @return Snapshot
     */
    public function snapshot(): array
    {
        return [
            'schemas' => $this->schemas,
            'schemaIds' => $this->schemaIds,
            'schemaBases' => $this->schemaBases,
            'reservedIds' => $this->reservedIds,
            'responses' => $this->responses,
            'responseBases' => $this->responseBases,
            'securitySchemes' => $this->securitySchemes,
            'securitySchemeBases' => $this->securitySchemeBases,
            'diagnostics' => $this->diagnostics,
        ];
    }

    /**
     * @param  Snapshot  $snapshot
     */
    public function restore(array $snapshot): void
    {
        $this->revision++;
        $this->nextSuffixes = [];
        $this->schemas = $snapshot['schemas'];
        $this->schemaIds = $snapshot['schemaIds'];
        $this->schemaBases = $snapshot['schemaBases'];
        $this->reservedIds = $snapshot['reservedIds'];
        $this->responses = $snapshot['responses'];
        $this->responseBases = $snapshot['responseBases'];
        $this->securitySchemes = $snapshot['securitySchemes'];
        $this->securitySchemeBases = $snapshot['securitySchemeBases'];
        $this->diagnostics = $snapshot['diagnostics'];
    }

    /**
     * Take the diagnostics recorded since a snapshot, removing them from the registry so the assembler
     * cannot report them twice. A route's component diagnostics belong to its fragment: that is what
     * replays them on a warm cache hit, where nothing re-registers and a registration-time report —
     * a name collision above all — would otherwise vanish from a build whose bytes still carry it.
     *
     * @param  Snapshot  $snapshot
     * @return list<Diagnostic>
     */
    public function takeDiagnosticsSince(array $snapshot): array
    {
        $taken = array_slice($this->diagnostics, count($snapshot['diagnostics']));
        $this->diagnostics = $snapshot['diagnostics'];

        return $taken;
    }

    /**
     * Rolls only `components.responses` back to a snapshot's, leaving schemas and diagnostics alone.
     * For an extension that asks a mapper for a shape and then inlines the content itself: the shared
     * response the mapper registered would be an orphan (nothing `$ref`s it, and a warm cache — which
     * re-registers only what an operation references — would never bring it back), while the schemas
     * that inlined content points at must survive.
     *
     * @param  Snapshot  $snapshot
     */
    public function restoreResponses(array $snapshot): void
    {
        $this->revision++;
        $this->responses = $snapshot['responses'];
        $this->responseBases = $snapshot['responseBases'];
    }

    /**
     * Keeps only the schemas and responses `$reached` names, by slot and section as
     * {@see ComponentNames::reached()} answers. A warm build re-registers only what an operation reaches,
     * so a body registered and then not used — overridden, restated inline, dropped — is published by a
     * cold build alone; settling names over what is kept makes the two agree, names and collisions
     * included. Security schemes are named by `security` rather than referenced, and are left alone.
     *
     * @param  array<string, array<string, true>>  $reached
     */
    public function retain(array $reached): void
    {
        $this->revision++;
        $this->nextSuffixes = [];

        $schemas = $reached['schemas'] ?? [];
        foreach (array_keys($this->schemas) as $slot) {
            if (! isset($schemas[$slot])) {
                unset($this->schemas[$slot], $this->schemaIds[$slot], $this->schemaBases[$slot]);
            }
        }

        $responses = $reached['responses'] ?? [];
        foreach (array_keys($this->responses) as $slot) {
            if (! isset($responses[$slot])) {
                unset($this->responses[$slot], $this->responseBases[$slot]);
            }
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function schemas(): array
    {
        return $this->schemas;
    }

    /**
     * @return array<string, string>
     */
    public function schemaIds(): array
    {
        return $this->schemaIds;
    }

    /**
     * The name each registered schema asked to be called. A fragment carries these so a warm hit
     * re-registers off the ask rather than off the slot it was cached in.
     *
     * @return array<string, string>
     */
    public function schemaBases(): array
    {
        return $this->schemaBases;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function responses(): array
    {
        return $this->responses;
    }

    /**
     * The name each registered response asked for. A fragment carries these for the same reason it
     * carries {@see schemaBases()}: a warm hit must re-register off the ask, not off a slot.
     *
     * @return array<string, string>
     */
    public function responseBases(): array
    {
        return $this->responseBases;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function securitySchemes(): array
    {
        return $this->securitySchemes;
    }

    /**
     * @return array<string, string>
     */
    public function securitySchemeBases(): array
    {
        return $this->securitySchemeBases;
    }

    /**
     * @return list<Diagnostic>
     */
    public function diagnostics(): array
    {
        return $this->diagnostics;
    }

    /**
     * Record a diagnostic raised while building components, e.g. a validation rule no transformer
     * handled. The assembler folds these into the document's diagnostic channel.
     */
    public function addDiagnostic(Diagnostic $diagnostic): void
    {
        $this->diagnostics[] = $diagnostic;
    }

    /**
     * The rule {@see isLegalName()} is the predicate for, in words a refused author can act on: the
     * extension author's view of {@see ComponentNames::LEGAL_NAME_HELP}, which is internal. An alias
     * rather than a restatement, so the sentence cannot drift from the character class it describes.
     */
    public const string LEGAL_NAME_HELP = ComponentNames::LEGAL_NAME_HELP;

    /** {@see ComponentNames::SPARSE}, for an extension that publishes such a shape. */
    public const string SPARSE = ComponentNames::SPARSE;

    /**
     * Whether a name is one a `$ref` could carry. The character class lives in
     * {@see ComponentNames::isLegal()} and nowhere else; this is the extension author's view of it, on
     * the same object as the diagnostic channel — so a producer handed a name by the application can tell
     * its author the name was refused, which a draft that drops it at the write has no way to say.
     */
    public function isLegalName(string $name): bool
    {
        return ComponentNames::isLegal($name);
    }

    private static function sanitize(string $name): string
    {
        return ComponentNames::sanitize($name);
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private static function structurallyEqual(array $a, array $b): bool
    {
        return Json::stable($a) === Json::stable($b);
    }
}
