<?php

declare(strict_types=1);

namespace Docuccino\Core\Diff;

use Closure;
use Docuccino\Core\Draft\SchemaKeywords;
use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Support\Arr;
use Docuccino\Core\Support\Hydrate;
use stdClass;

/**
 * Field-level schema comparison with breaking-change classification. What a schema position describes is
 * the schema it RESOLVES to, so two positions spelling one pointer compare opaquely, by target string —
 * the referenced component's own changes are reported once, where that component is diffed by identity,
 * and nothing double-counts — while two positions pointing DIFFERENTLY are read through
 * {@see ComponentRefs::resolveSchema()} and compared as the shapes they name. Where a shape lives is not
 * a contract: the same changeset already carries `schema.added`/`schema.removed` for the component whose
 * arrival or departure is the whole of what moved, so an inline shape hoisted behind a pointer reports
 * nothing at the position, while a pointer repointed at another component keeps `schema.ref-changed` —
 * the name becomes a type in a generated client — and is compared body to body besides, because a
 * repointing that also narrows is a narrowing.
 *
 * A schema is the one Reference Object position that may reach ITSELF, so resolution is bounded rather
 * than trusted: the pair of pointers being resolved is held open for the length of the descent beneath
 * it ({@see compareSubschema()}), and a pair already open compares as written, so the walk terminates on
 * the product of the two schema buckets with no schema ever flattened into itself.
 *
 * That ONE bound covers a CHAIN as well as a descent, which is why {@see ComponentRefs::resolveSchema()}
 * takes a single hop and hands back whatever it lands on, pointer and all, rather than looping: a target
 * that is itself a pointer arrives back here as an ordinary schema position and is resolved again. So a
 * component naming itself, or two naming each other, meets an open pair and compares as written — a
 * degraded answer, and a true one, since a name resolving only to itself describes no value.
 *
 * Every DIRECTION this class computes — a type, an enum, a constraint, a bound, a branch, a tag, a
 * null — is turned into a verdict by one rule, stated in full at {@see verdict()} and nowhere else,
 * because it was written out in nine places and five of them drifted. Three readings part from it, each
 * where a member is a promise to a READER: a member newly `required` and a `format` arriving are safe on
 * a response, and `properties` reads a member as a field rather than a constraint. What every change is
 * worth on each side is the table in docs/design/uir-and-extensions.md §1 "The verdict table".
 *
 * An ANNOTATION keyword is the one class of edit that is never any of the above: it says what a value
 * means and nothing about what it may be, so a change to one is reported — a reviewer asking what moved
 * is owed the answer — and is never breaking under any versioning policy. Which keywords those are is
 * {@see SchemaKeywords::isAnnotationOnly()}'s answer and not a list kept here. Nothing here asks whether
 * an example is VALID: `ExampleSchemaLint` and `RecordedExampleAudit` hold every published example to
 * the schema beside it, on every build, with the same validator — the differ classifies the keyword,
 * the audit owns validity.
 *
 * A subschema may be a BOOLEAN, which is where the classification above stops being enough: `true` is
 * the empty schema and reads as one, but `false` is spelled by no set of keywords, so it is compared as
 * itself ({@see compareSubschema()}) and arriving is breaking on both sides — the tightest narrowing the
 * language has (docs/design/uir-and-extensions.md §1 "The empty-object invariant").
 *
 * EVERY subschema position is descended into, composition and conditional keywords included, and what
 * a change under one is worth is {@see SchemaPolarity}'s recorded decision per keyword rather than one
 * classification stretched over all of them — because the polarity DIFFERS by keyword, and a shared
 * classification would report the direction backwards. `properties` keeps a comparison of its own (a
 * member there is a property a consumer reads, not a constraint), the `contains` bounds are compared
 * beside the keyword they bound, and everything else runs through {@see comparePositions()}.
 *
 * Every REFINEMENT keyword is read too, and the direction is again a recorded decision per keyword
 * ({@see SchemaRefinement}) rather than one rule stretched over all of them, because `maximum` and
 * `minimum` sit at the same position and point opposite ways. What each direction is worth is
 * {@see verdict()}'s, the same answer the enum comparison beside it gets. `contains`' own
 * `minContains`/`maxContains` keep the comparison beside the keyword they bound
 * ({@see compareContainsBounds()}), because they are inert without it and because whether they assert
 * anything is what decides what that keyword's presence is worth.
 *
 * Everything else a Schema Object may carry — no subschema, no refinement — is {@see SchemaReading}'s
 * recorded decision, the third of the three sets and the one two derived guards could not see between
 * them: `discriminator`, `nullable`, `$id`, `$anchor` and `$schema` occupy no position and constrain no
 * instance type, so both scans walked past all five. A `discriminator` is the sharp one, because it
 * names the property a client switches on and the subschema each tag deserialises as: repoint a mapping
 * entry and the payload still validates, the client still compiles, and it fails in the consumer's
 * application as a mis-typed object. That table also records where a keyword IS read — `type`, `$ref`,
 * `required` and the annotations — and which are read by nothing, because a decision nobody wrote down
 * is how the first five went missing.
 *
 * Two things no decision here tries to answer, recorded because a silent limit reads as a claim.
 * A keyword's polarity is its own; where 2020-12 makes one keyword's outcome depend on a SIBLING —
 * `contains` and `then` marking items and properties evaluated, so an `unevaluatedItems: false` beside
 * them means something different, and draft-04's boolean `exclusiveMinimum` modifying the `minimum`
 * beside it — that interaction is unread, and both halves are reported on their own terms. `nullable`
 * is the one exception, read beside the type union it is the other dialect of, because there the two
 * spell one statement. And a `$ref` still compares opaquely, so a branch naming a component carries
 * whatever that component's own diff says.
 *
 * @phpstan-import-type Rule from SchemaPolarity
 */
final class SchemaComparator
{
    private const string ALWAYS_INVALID = 'schema.always-invalid-';

    /** The keywords saying which members an object may have, beside `properties`. */
    private const array MEMBER_KEYWORDS = ['additionalProperties', 'patternProperties', 'unevaluatedProperties'];

    /**
     * The pointer pairs open on the current descent path, keyed by the two `$ref`s being resolved. Held
     * on the instance because {@see compare()} makes a fresh one per walk and the descent beneath it is
     * depth-first and synchronous, so the set holds exactly the ancestors of wherever the walk has
     * reached.
     *
     * @var array<string, true>
     */
    private array $open = [];

    /** @var array<string, true>|null the keywords {@see anatomy()} reads as a composition, by name */
    private static ?array $compositions = null;

    /** What the walk's changes are about: the caller's to name, as `$path` and `$id` are. */
    private ?ChangeSubject $subject = null;

    /**
     * The two documents' component buckets, or null for a caller comparing two loose schemas — which is
     * every caller that has no document to resolve against, and for which a pointer is the whole of what
     * it says.
     */
    public function __construct(
        private readonly ?ComponentRefs $oldRefs = null,
        private readonly ?ComponentRefs $newRefs = null,
    ) {}

    /**
     * Two Schema Objects at one position. `mixed`, because a Schema Object may be a BOOLEAN at every
     * position OpenAPI puts one — a media type's `schema` as much as an `items` inside it.
     *
     * A caller with both documents in hand passes their resolvers, and one that knows what the position is
     * on passes that as `$subject`. Every call is a walk of its own, so neither the open-pair set nor the
     * subject of one position reaches the next.
     *
     * @return list<Change>
     */
    public function compare(mixed $old, mixed $new, string $path, string $id, bool $request, ?ComponentRefs $oldRefs = null, ?ComponentRefs $newRefs = null, ?ChangeSubject $subject = null): array
    {
        $walk = $oldRefs === null || $newRefs === null ? new self($this->oldRefs, $this->newRefs) : new self($oldRefs, $newRefs);
        $walk->subject = $subject;

        return $walk->compareSubschema($old, $new, $path, $id, $request);
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return list<Change>
     */
    private function compareKeywords(array $old, array $new, string $path, string $id, bool $request): array
    {
        $changes = [];

        $this->compareRef($old, $new, $path, $id, $changes);
        $this->compareAnnotations($old, $new, $path, $id, $changes);
        $this->compareType($old, $new, $path, $id, $request, $changes);
        $this->compareFormat($old, $new, $path, $id, $request, $changes);
        $this->compareEnum($old, $new, $path, $id, $request, $changes);
        $this->compareRequired($old, $new, $path, $id, $request, $changes);
        $this->compareReadings($old, $new, $path, $id, $request, $changes);
        $this->compareRefinements($old, $new, $path, $id, $request, $changes);
        $this->compareContainsBounds($old, $new, $path, $id, $request, $changes);
        $this->comparePositions($old, $new, $path, $id, $request, $changes);

        return $changes;
    }

    /**
     * Two subschemas at one position, either of which may be a boolean. A boolean IS a schema, and at
     * these positions it is the most load-bearing value there is: `true` is the empty schema and
     * normalises to one, so every comparison above reads it correctly, while `false` is satisfied by
     * nothing and is the one value compared as itself.
     *
     * An ABSENT subschema reads as the empty one, because that is what it means at nearly every position
     * — no `items` constrains no element, and `additionalProperties` defaults to `true`. So is a value
     * that is no schema at all, which is the widening the canonicaliser publishes for it. The positions
     * where absence says the OPPOSITE of the empty schema (`not: {}` rejects every value; `contains: {}`
     * demands an element) never reach here with one side absent: {@see compareSinglePosition()} settles
     * presence there first, on {@see SchemaPolarity}'s recorded decision.
     *
     * @return list<Change>
     */
    private function compareSubschema(mixed $old, mixed $new, string $path, string $id, bool $request): array
    {
        $readings = self::spellsComposition($old) || self::spellsComposition($new);
        $documents = $this->oldRefs !== null && $this->newRefs !== null;
        $oldBranch = $readings ? self::loneBranch($old, $new, $documents) : null;
        $newBranch = $readings ? self::loneBranch($new, $old, $documents) : null;

        if ($oldBranch !== null || $newBranch !== null) {
            return $this->compareSubschema($oldBranch ?? $old, $newBranch ?? $new, $path, $id, $request);
        }

        $beside = $readings ? $this->compareUnionBeside($old, $new, $path, $id, $request) : null;

        if ($beside !== null) {
            return $beside;
        }

        $refined = $readings ? $this->compareRefinedUnion($old, $new, $path, $id, $request) : null;

        if ($refined !== null) {
            return $refined;
        }

        $parts = $readings ? $this->compareIntersection($old, $new, $path, $id, $request) : null;

        if ($parts !== null) {
            return $parts;
        }

        $resolved = $this->resolvePointers($old, $new, $path, $id);

        if ($resolved !== null) {
            [$oldBody, $newBody, $pair, $changes] = $resolved;
            $this->open[$pair] = true;

            try {
                return [...$changes, ...$this->compareSubschema($oldBody, $newBody, $path, $id, $request)];
            } finally {
                unset($this->open[$pair]);
            }
        }

        $unread = $this->pointerToNothing($old, $new, $path, $id);

        if ($unread !== null) {
            return [$unread];
        }

        $wasNothing = $old === false;
        $isNothing = $new === false;

        if ($wasNothing === $isNothing) {
            // Two schemas that admit nothing are the same schema, whatever else either says.
            return $isNothing ? [] : $this->compareKeywords(self::asSchema($old), self::asSchema($new), $path, $id, $request);
        }

        // Arriving is the tightest narrowing there is. Going is its inverse, and widens like any dropped
        // constraint; {@see tolerated()} is the one reading of it that a response can shrug off.
        [$breaking] = self::verdict($isNothing ? RefinementMove::Narrowed : RefinementMove::Widened, $request);

        return [$this->change(ChangeKind::Changed, $id, $path, $breaking, self::ALWAYS_INVALID.($isNothing ? 'added' : 'removed'), null, null, null)];
    }

    /**
     * The two schemas to compare at this position when the sides point DIFFERENTLY, or null to compare
     * them as written. Null is the answer for a caller holding no documents, for two positions spelling
     * one pointer — which is where the component's own row reports its edits, once — for a pointer pair
     * already open further up this descent, and for a pointer neither side will follow.
     *
     * The pointer MOVE travels with the resolution rather than being left to {@see compareRef()}, which
     * never sees the bodies handed back: a pointer that still names a component after the move is a
     * published name, and a name is a type in a generated client. Inline becoming a pointer, or the
     * reverse, states no name at the position and reports nothing here — `schema.added` and
     * `schema.removed` in the same changeset are that component arriving or going.
     *
     * @return array{0: mixed, 1: mixed, 2: string, 3: list<Change>}|null
     */
    private function resolvePointers(mixed $old, mixed $new, string $path, string $id): ?array
    {
        if ($this->oldRefs === null || $this->newRefs === null) {
            return null;
        }

        $oldRef = is_array($old) ? Hydrate::stringOrNull($old['$ref'] ?? null) : null;
        $newRef = is_array($new) ? Hydrate::stringOrNull($new['$ref'] ?? null) : null;

        // Two pointers of which one leads nowhere are compared by name alone: there is one shape, and no other.
        if ($oldRef === $newRef || ($oldRef !== null && $newRef !== null && $this->oldRefs->declaresSchema($oldRef) !== $this->newRefs->declaresSchema($newRef))) {
            return null;
        }

        // A pointer is never empty, so the empty string cannot collide with one: the pair is exactly
        // "what these two sides point at", with absence spelled apart from every name.
        $pair = ($oldRef ?? '')."\0".($newRef ?? '');

        if (isset($this->open[$pair])) {
            return null;
        }

        $oldBody = is_array($old) && $oldRef !== null ? $this->oldRefs->resolveSchema(Arr::stringKeyed($old)) : null;
        $newBody = is_array($new) && $newRef !== null ? $this->newRefs->resolveSchema(Arr::stringKeyed($new)) : null;

        if ($oldBody === null && $newBody === null) {
            return null;
        }

        $moved = $oldRef !== null && $newRef !== null
            ? [$this->refMove($oldRef, $newRef, $path, $id)]
            : [];

        return [$oldBody ?? $old, $newBody ?? $new, $pair, $moved];
    }

    /**
     * A union refined member by member, spelled as its pointer with the refinements beside it on one side and
     * as its members listed on the other, compared refinement by refinement; or null to compare as written.
     * The reading is docs/design/uir-and-extensions.md §1 "Reading through a spelling".
     *
     * @return list<Change>|null
     */
    private function compareRefinedUnion(mixed $old, mixed $new, string $path, string $id, bool $request): ?array
    {
        if ($this->oldRefs === null || $this->newRefs === null) {
            return null;
        }

        $before = RefinedUnion::of($old, $this->oldRefs);
        $after = $before === null ? null : RefinedUnion::of($new, $this->newRefs);

        if ($before === null || $after === null || $before->listed === $after->listed
            || array_diff_key($before->members, $after->members) !== [] || array_diff_key($after->members, $before->members) !== []
            || ValueKey::of($before->discriminator) !== ValueKey::of($after->discriminator)) {
            return null;
        }

        $changes = $this->compareSubschema($before->rest, $after->rest, $path, $id, $request);

        foreach ($after->members as $pointer => $member) {
            array_push($changes, ...$this->compareSubschema($before->members[$pointer]['refinement'], $member['refinement'], $path.$member['at'], $id, $request));
        }

        return $changes;
    }

    /**
     * A pointer with an asserting sibling compared part by part, as the intersection it is, against a side
     * that does not spell the same pointer; or null to compare as written. The reading is
     * docs/design/uir-and-extensions.md §1 "Reading through a spelling".
     *
     * @return list<Change>|null
     */
    private function compareIntersection(mixed $old, mixed $new, string $path, string $id, bool $request): ?array
    {
        if ($this->oldRefs === null || $this->newRefs === null || $old === false || $new === false) {
            return null;
        }

        $old = self::asSchema($old);
        $new = self::asSchema($new);
        $oldRef = Hydrate::stringOrNull($old['$ref'] ?? null);
        $newRef = Hydrate::stringOrNull($new['$ref'] ?? null);
        $oldSiblings = $oldRef === null ? [] : ComponentRefs::siblings($old);
        $newSiblings = $newRef === null ? [] : ComponentRefs::siblings($new);

        if ($oldRef === $newRef || ($oldSiblings === [] && $newSiblings === [])) {
            return null;
        }

        return [
            ...$this->compareSubschema(array_diff_key($old, $oldSiblings), array_diff_key($new, $newSiblings), $path, $id, $request),
            ...$this->compareSubschema($oldSiblings, $newSiblings, $path, $id, $request),
        ];
    }

    /**
     * The schema a one-branch composition IS, its wrapper's annotations and `nullable` laid over it, or null
     * where `$schema` is not one or `$other` spells the same keyword. An asserting sibling merges only onto
     * a bare pointer, and without `$documents` only against a side naming a component. The reading is
     * docs/design/uir-and-extensions.md §1 "Reading through a spelling".
     *
     * @return array<string, mixed>|false|null
     */
    private static function loneBranch(mixed $schema, mixed $other, bool $documents = false): array|false|null
    {
        $map = Hydrate::mapOrNull($schema);
        $anatomy = $map === null ? null : self::anatomy($map);

        if ($map === null || $anatomy === null || count($anatomy['branches']) !== 1) {
            return null;
        }

        $keyword = $anatomy['keyword'];
        $branch = $anatomy['branches'][0];

        if (array_key_exists($keyword, Hydrate::mapOrNull($other) ?? [])) {
            return null;
        }

        if ($anatomy['asserts']) {
            $pointer = self::barePointer($branch);

            if ($pointer === null || (! $documents && self::componentOf($other) === null)) {
                return null;
            }

            $branch = $pointer;
        }

        // `false` admitting null is no schema a keyword map spells.
        if ($branch === false) {
            return ($map['nullable'] ?? null) === true ? null : false;
        }

        // Absent is not nullable, so `false` says nothing the branch does not.
        if (($map['nullable'] ?? null) === false) {
            unset($map['nullable']);
        }

        unset($map[$keyword]);

        return $map + self::asSchema($branch);
    }

    /**
     * Whether `$schema` spells what {@see loneBranch()}, {@see compareUnionBeside()} and
     * {@see compareIntersection()} read: a list keyword applying each member to the instance itself, or a
     * `$ref` with anything beside it. Where neither side does, each of them declines, so none is asked.
     */
    private static function spellsComposition(mixed $schema): bool
    {
        $map = $schema instanceof stdClass ? get_object_vars($schema) : $schema;

        if (! is_array($map)) {
            return false;
        }

        return (isset($map['$ref']) && count($map) > 1) || array_intersect_key($map, self::compositions()) !== [];
    }

    /**
     * The list keywords whose members are not tuple slots, so each applies to the instance itself.
     *
     * @return array<string, true>
     */
    private static function compositions(): array
    {
        return self::$compositions ??= array_fill_keys(array_filter(
            SchemaPolarity::decided(),
            static fn (string $keyword): bool => SchemaKeywords::positionOf($keyword) === SchemaKeywords::POSITION_SCHEMA_LIST && ! SchemaPolarity::rule($keyword)['pairsByIndex'],
        ), true);
    }

    /**
     * The one composition keyword `$map` spells, its branches, whether anything beside it but the asides
     * and a boolean `nullable` asserts, and that `nullable`; or null where it spells none, two, or a `$ref`.
     *
     * @param  array<string, mixed>  $map
     * @return array{keyword: string, branches: list<mixed>, asserts: bool, nullable: ?bool}|null
     */
    private static function anatomy(array $map): ?array
    {
        $keyword = null;
        $asserts = false;
        $nullable = null;

        foreach ($map as $member => $value) {
            $member = (string) $member;

            if (ComponentRefs::isAside($member)) {
                continue;
            }

            if ($member === 'nullable' && is_bool($value)) {
                $nullable = $value;

                continue;
            }

            if (isset(self::compositions()[$member])) {
                if ($keyword !== null) {
                    return null;
                }

                $keyword = $member;

                continue;
            }

            if ($member === '$ref') {
                return null;
            }

            $asserts = true;
        }

        return $keyword === null ? null : ['keyword' => $keyword, 'branches' => self::branches($map[$keyword]), 'asserts' => $asserts, 'nullable' => $nullable];
    }

    /**
     * `$schema` as the bare pointer it is, read through annotation-only wrappers, or null where it is not
     * one.
     *
     * @return array<string, mixed>|null
     */
    private static function barePointer(mixed $schema): ?array
    {
        $map = Hydrate::mapOrNull(self::unwrapped($schema));

        return $map !== null && is_string($map['$ref'] ?? null) && ComponentRefs::isBarePointer($map) ? $map : null;
    }

    /**
     * The component `$schema` names: its own pointer, or the bare pointer a one-branch composition holds
     * with siblings beside it.
     */
    private static function componentOf(mixed $schema): ?string
    {
        $ref = self::refKey($schema);
        $map = Hydrate::mapOrNull($schema);
        $anatomy = $ref !== null || $map === null ? null : self::anatomy($map);
        $branch = $anatomy !== null && count($anatomy['branches']) === 1 ? $anatomy['branches'][0] : null;

        return $ref ?? Hydrate::stringOrNull(self::barePointer($branch)['$ref'] ?? null);
    }

    /** `$schema` read through every one-branch composition with only annotations beside it. */
    private static function unwrapped(mixed $schema): mixed
    {
        while (($branch = self::loneBranch($schema, null)) !== null) {
            $schema = $branch;
        }

        return $schema;
    }

    /**
     * A union on one side one of whose branches IS the other side's schema — `X` becoming
     * `anyOf: [X, {type: null}]` — compared as its other branches arriving or going, or null to compare as
     * written. The reading is docs/design/uir-and-extensions.md §1 "Reading through a spelling".
     *
     * @return list<Change>|null
     */
    private function compareUnionBeside(mixed $old, mixed $new, string $path, string $id, bool $request): ?array
    {
        foreach ([true, false] as $arriving) {
            [$plain, $union, $plainRefs, $unionRefs] = $arriving
                ? [$old, $new, $this->oldRefs, $this->newRefs]
                : [$new, $old, $this->newRefs, $this->oldRefs];

            $beside = self::besideUnion($union, $plain);

            if ($beside === null) {
                continue;
            }

            [$keyword, $branch, $others] = $beside;
            $types = self::instanceTypes($plain, $plainRefs);

            if ($keyword === 'oneOf') {
                foreach ($others as $other) {
                    if (! self::disjoint($types, self::instanceTypes($other, $unionRefs))) {
                        continue 2;
                    }
                }
            }

            $changes = $arriving
                ? $this->compareSubschema($plain, $branch, $path, $id, $request)
                : $this->compareSubschema($branch, $plain, $path, $id, $request);

            $rule = SchemaPolarity::rule($keyword);
            $admitsNull = $types === null || isset($types['null']);
            $nullBeside = false;

            foreach ($others as $j => $other) {
                if (! $admitsNull && self::isNullOnly($other)) {
                    $nullBeside = true;

                    continue;
                }

                $changes[] = $this->presence($keyword, $rule, $arriving, SchemaPolarity::memberPresence($rule['member'], $arriving, $request), $request, $path.'.'.$keyword.'.'.$j, $id);
            }

            if ($nullBeside) {
                $changes[] = $this->nullabilityChange($arriving ? RefinementMove::Widened : RefinementMove::Narrowed, $request, $path, $id);
            }

            return $changes;
        }

        return null;
    }

    /**
     * The union keyword `$union` spells with nothing beside it but annotations, the union read as the
     * branch that is `$plain` (its annotations laid over that branch's, as {@see loneBranch()} does), and
     * the other branches by index; or null where `$plain` spells the same keyword or no branch is it.
     *
     * @return array{string, mixed, array<int, mixed>}|null
     */
    private static function besideUnion(mixed $union, mixed $plain): ?array
    {
        $map = Hydrate::mapOrNull($union);
        $anatomy = $map === null ? null : self::anatomy($map);

        if ($map === null || $anatomy === null || $anatomy['asserts'] || $anatomy['nullable'] !== null) {
            return null;
        }

        $keyword = $anatomy['keyword'];

        if (SchemaPolarity::rule($keyword)['member'] !== SchemaMember::Union || array_key_exists($keyword, Hydrate::mapOrNull($plain) ?? [])) {
            return null;
        }

        $branches = $anatomy['branches'];
        $isPlain = self::sameBranchAs($plain);

        foreach ($branches as $j => $branch) {
            if (! $isPlain($branch)) {
                continue;
            }

            unset($map[$keyword], $branches[$j]);

            return [$keyword, $branch === false ? false : $map + self::asSchema($branch), $branches];
        }

        return null;
    }

    /**
     * A test of whether a union branch is `$schema`: the component it names, its identity, or what it
     * asserts once annotations are set aside — never the inexact pairing {@see pairBranches()} falls back
     * on. `$schema` is read once however many branches are tested, and a branch naming other keywords is
     * settled without encoding either side.
     *
     * @return Closure(mixed): bool
     */
    private static function sameBranchAs(mixed $schema): Closure
    {
        $ref = self::refKey($schema);

        if ($ref !== null) {
            return static fn (mixed $branch): bool => $ref === self::refKey($branch);
        }

        $identity = self::identityKey($schema);
        $assertions = self::assertions($schema);
        $key = null;

        return static function (mixed $branch) use ($identity, $assertions, &$key): bool {
            if ($identity !== null && $identity === self::identityKey($branch)) {
                return true;
            }

            $other = self::assertions($branch);

            // Maps with different members never encode alike.
            if (is_array($assertions) && is_array($other) && (count($assertions) !== count($other) || array_diff_key($assertions, $other) !== [])) {
                return false;
            }

            $key ??= ValueKey::of($assertions);

            return $key === ValueKey::of($other);
        };
    }

    /** A subschema with its annotations and identity set aside: what it says about a value. */
    private static function assertions(mixed $schema): mixed
    {
        $map = Hydrate::mapOrNull($schema);

        if ($map === null) {
            return $schema;
        }

        return array_filter($map, static fn (string $member): bool => ! ComponentRefs::isAside($member), ARRAY_FILTER_USE_KEY);
    }

    /** Whether a branch admits null and nothing else, as `{type: null}` does. */
    private static function isNullOnly(mixed $branch): bool
    {
        $map = Hydrate::mapOrNull(self::assertions($branch));

        return $map !== null && array_keys($map) === ['type'] && self::typeSet($map) === ['null' => true];
    }

    /**
     * The instance types `$schema` may take, or null where nothing bounds them. A `type` bounds the value
     * whatever sits beside it, which is all a test of two schemas being disjoint needs. A pointer is read
     * through, each name once.
     *
     * @param  array<string, true>  $seen
     * @return array<string, true>|null
     */
    private static function instanceTypes(mixed $schema, ?ComponentRefs $refs, array $seen = []): ?array
    {
        $schema = self::unwrapped($schema);

        if ($schema === false) {
            return [];
        }

        $map = Hydrate::mapOrNull($schema);

        if ($map === null) {
            return null;
        }

        $types = self::typeSet($map);

        if ($types !== []) {
            return ($map['nullable'] ?? null) === true ? $types + ['null' => true] : $types;
        }

        $ref = Hydrate::stringOrNull($map['$ref'] ?? null);

        if ($ref === null || $refs === null || isset($seen[$ref])) {
            return null;
        }

        $body = $refs->resolveSchema($map);

        return $body === null ? null : self::instanceTypes($body, $refs, $seen + [$ref => true]);
    }

    /**
     * Whether no value is of both type sets, where both are known. An integer is a number.
     *
     * @param  array<string, true>|null  $a
     * @param  array<string, true>|null  $b
     */
    private static function disjoint(?array $a, ?array $b): bool
    {
        if ($a === null || $b === null) {
            return false;
        }

        $a += isset($a['integer']) ? ['number' => true] : [];
        $b += isset($b['integer']) ? ['number' => true] : [];

        return array_intersect_key($a, $b) === [];
    }

    /**
     * A schema written out on one side and a pointer that can't be read on the other. Compared as written, the pointer
     * would pass for a schema that accepts anything.
     */
    private function pointerToNothing(mixed $old, mixed $new, string $path, string $id): ?Change
    {
        // Whatever holds a pointer is the same on both sides of nearly every position, and need not be read.
        $holders = ['$ref' => true, 'allOf' => true, 'anyOf' => true, 'oneOf' => true];
        if (is_array($old) && is_array($new) && array_intersect_key($old, $holders) === array_intersect_key($new, $holders)) {
            return null;
        }

        $oldRef = self::refKey($old);
        $newRef = self::refKey($new);

        $unread = match (true) {
            $this->oldRefs === null || $this->newRefs === null || ($oldRef === null) === ($newRef === null) => false,
            $oldRef !== null => ! $this->oldRefs->declaresSchema($oldRef),
            default => ! $this->newRefs->declaresSchema((string) $newRef),
        };

        return $unread ? $this->refMove($oldRef, $newRef, $path, $id) : null;
    }

    /**
     * The pointer move at a position {@see resolvePointers()} declined to read through — a pair already
     * open, or one neither side will follow. Where it did read through, the move travels with the
     * resolution and the bodies handed back carry no `$ref`, so this reports nothing twice.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  list<Change>  $changes
     */
    private function compareRef(array $old, array $new, string $path, string $id, array &$changes): void
    {
        $oldRef = Hydrate::stringOrNull($old['$ref'] ?? null);
        $newRef = Hydrate::stringOrNull($new['$ref'] ?? null);

        if ($oldRef !== null && $newRef !== null && $oldRef !== $newRef) {
            $changes[] = $this->refMove($oldRef, $newRef, $path, $id);
        }
    }

    /**
     * A pointer moved from one name to another. The name itself moves no contract, and the two shapes are
     * compared beside it, so this gates only where a shape cannot be read: what moved is then unknown. An
     * old name its own document never declared is a broken pointer repaired.
     */
    private function refMove(?string $oldRef, ?string $newRef, string $path, string $id): Change
    {
        $unread = $this->oldRefs !== null && $this->newRefs !== null
            && (($newRef !== null && ! $this->newRefs->declaresSchema($newRef)) || ($oldRef !== null && ! ComponentRefs::namesSchema($oldRef)));

        return $this->change(ChangeKind::Changed, $id, $path.'.$ref', $unread, 'schema.ref-changed', '$ref', $oldRef, $newRef);
    }

    /**
     * Every annotation-only keyword either side carries, compared by the fingerprint {@see ValueKey}
     * rather than by `===`: two `stdClass` standing for one JSON object are never the identical one.
     * Non-breaking by construction, and the only place in this class where that is not a judgment about
     * the two values.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  list<Change>  $changes
     */
    private function compareAnnotations(array $old, array $new, string $path, string $id, array &$changes): void
    {
        foreach (Arr::sortedUnion(array_keys($old), array_keys($new)) as $keyword) {
            if (! SchemaKeywords::isAnnotationOnly($keyword)) {
                continue;
            }

            $before = $old[$keyword] ?? null;
            $after = $new[$keyword] ?? null;

            if (ValueKey::of($before) === ValueKey::of($after)) {
                continue;
            }

            $changes[] = $this->change(ChangeKind::Changed, $id, $path.'.'.$keyword, false, 'schema.annotation-changed', $keyword, $before, $after);
        }
    }

    /**
     * The instance types a value may take, read as the SET they are — so `string` becoming
     * `[string, integer]` is a direction and not a rewrite. Five codes name what moved and three
     * directions decide what it is worth: a type set that grew, or left entirely, WIDENS, and takes the
     * verdict every widening takes ({@see verdict()}). It did not always: `type` was classified before
     * any keyword here read the audience, so a response whose type set grew passed `--enforce` as safe
     * while the `enum` beside it — the same argument, a reader handed a value it has no case for — did
     * not.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  list<Change>  $changes
     */
    private function compareType(array $old, array $new, string $path, string $id, bool $request, array &$changes): void
    {
        $oldSet = self::withoutRedundantInteger(self::typeSet($old));
        $newSet = self::withoutRedundantInteger(self::typeSet($new));

        if ($oldSet === $newSet) {
            return;
        }

        // `null` in a type union and `nullable: true` are one statement in two dialects, and
        // {@see compareNullability()} is the one comparison that owns it. So where dropping `null` from
        // both sides leaves them equal, the whole difference IS that statement: reporting it here as
        // well would publish two findings for one edit, and — now that a widening gates a response — it
        // would fail a release gate on a 3.0 → 3.1 migration that moves no contract at all. Both sides
        // must still state a type besides `null`, or an untyped schema becoming `type: null` would
        // vanish instead of reporting the narrowing it is.
        $oldBare = $oldSet;
        $newBare = $newSet;
        unset($oldBare['null'], $newBare['null']);

        if ($oldBare === $newBare && $oldBare !== []) {
            // Unwritten on both sides, the keyword is no reading of its own and the type union is the
            // whole statement: exactly one side holds the `null`, so it was admitted or withdrawn.
            if (($old['nullable'] ?? null) === null && ($new['nullable'] ?? null) === null) {
                $changes[] = $this->nullabilityChange(isset($newSet['null']) ? RefinementMove::Widened : RefinementMove::Narrowed, $request, $path, $id);
            }

            return;
        }

        // A type arriving where the value was untyped narrows; the constraint leaving widens; and two
        // sets neither of which contains the other are a change nothing can order.
        [$code, $move] = match (true) {
            $oldSet === [] => ['schema.type-added', RefinementMove::Narrowed],
            $newSet === [] => ['schema.type-removed', RefinementMove::Widened],
            self::isSuperset($newSet, $oldSet) => ['schema.type-widened', RefinementMove::Widened],
            self::isSuperset($oldSet, $newSet) => ['schema.type-narrowed', RefinementMove::Narrowed],
            default => ['schema.type-changed', RefinementMove::Incomparable],
        };

        [$breaking] = self::verdict($move, $request);

        $changes[] = $this->change(
            ChangeKind::Changed,
            $id,
            $path.'.type',
            $breaking,
            $code,
            'type',
            $old['type'] ?? null,
            $new['type'] ?? null,
        );
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  list<Change>  $changes
     */
    private function compareFormat(array $old, array $new, string $path, string $id, bool $request, array &$changes): void
    {
        $oldFormat = $old['format'] ?? null;
        $newFormat = $new['format'] ?? null;

        if ($oldFormat === $newFormat) {
            return;
        }

        // A format is what a generated client types the value as. One arriving narrows, which a reader
        // still understands; one leaving widens; and two formats have no order.
        [$breaking] = match (true) {
            $oldFormat === null => [$request],
            $newFormat === null => self::verdict(RefinementMove::Widened, $request),
            default => self::verdict(RefinementMove::Incomparable, $request),
        };

        $changes[] = $this->change(ChangeKind::Changed, $id, $path.'.format', $breaking, 'schema.format-changed', 'format', $oldFormat, $newFormat);
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  list<Change>  $changes
     */
    private function compareEnum(array $old, array $new, string $path, string $id, bool $request, array &$changes): void
    {
        $hasOld = array_key_exists('enum', $old) && is_array($old['enum']);
        $hasNew = array_key_exists('enum', $new) && is_array($new['enum']);

        if (! $hasOld && ! $hasNew) {
            return;
        }

        $oldEnum = $hasOld ? array_values($old['enum']) : [];
        $newEnum = $hasNew ? array_values($new['enum']) : [];

        if (! $hasOld) {
            $changes[] = $this->change(ChangeKind::Changed, $id, $path.'.enum', true, 'schema.enum-added', 'enum', null, $newEnum);

            return;
        }

        if (! $hasNew) {
            // Dropping the constraint widens what a request accepts; on a response it turns a
            // closed set a reader typed against into anything at all.
            [$breaking] = self::verdict(RefinementMove::Widened, $request);
            $changes[] = $this->change(ChangeKind::Changed, $id, $path.'.enum', $breaking, 'schema.enum-removed', 'enum', $oldEnum, null);

            return;
        }

        $removed = self::valueDiff($oldEnum, $newEnum);
        $added = self::valueDiff($newEnum, $oldEnum);

        if ($removed !== []) {
            $changes[] = $this->change(ChangeKind::Changed, $id, $path.'.enum', true, 'schema.enum-value-removed', 'enum', $oldEnum, $newEnum);

            return;
        }

        if ($added !== []) {
            // The widening the whole verdict rule is named after, so it is the one place that argument
            // is made rather than applied: a new value widens what a request accepts, while a response
            // can now return something no existing reader has a case for and a strongly-typed generated
            // client fails outright.
            [$breaking] = self::verdict(RefinementMove::Widened, $request);
            $changes[] = $this->change(ChangeKind::Changed, $id, $path.'.enum', $breaking, 'schema.enum-value-added', 'enum', $oldEnum, $newEnum);
        }
    }

    /**
     * A member newly required refuses what a writer used to send and only promises a reader more; one no
     * longer required is the reverse, a member a reader relied on and may now find missing. A `readOnly`
     * member is never sent and a `writeOnly` one never comes back, so neither binds that side.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  list<Change>  $changes
     */
    private function compareRequired(array $old, array $new, string $path, string $id, bool $request, array &$changes): void
    {
        $oldRequired = Hydrate::stringList($old['required'] ?? null);
        $newRequired = Hydrate::stringList($new['required'] ?? null);

        $added = array_values(array_diff($newRequired, $oldRequired));
        $removed = array_values(array_diff($oldRequired, $newRequired));

        if ($added !== []) {
            $changes[] = $this->change(ChangeKind::Changed, $id, $path.'.required', $request && self::anyWithout('readOnly', $added, $new), 'schema.required-added', 'required', $oldRequired, $newRequired);
        }

        if ($removed !== []) {
            $changes[] = $this->change(ChangeKind::Changed, $id, $path.'.required', ! $request && self::anyWithout('writeOnly', $removed, $old), 'schema.required-removed', 'required', $oldRequired, $newRequired);
        }
    }

    /**
     * Whether any of the members is declared without `$keyword: true`.
     *
     * @param  list<string>  $members
     * @param  array<string, mixed>  $schema
     */
    private static function anyWithout(string $keyword, array $members, array $schema): bool
    {
        $properties = self::properties($schema);

        foreach ($members as $member) {
            if ((Hydrate::mapOrNull($properties[$member] ?? null)[$keyword] ?? null) !== true) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every keyword that carries no subschema and refines no value, in one sorted pass so the answer
     * never depends on which side declared what. What each is worth is {@see SchemaReading}'s recorded
     * decision — including the rows that say a keyword is read elsewhere, or read by nothing, because
     * those are what hold the three sets together against every keyword the draft model knows.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  list<Change>  $changes
     */
    private function compareReadings(array $old, array $new, string $path, string $id, bool $request, array &$changes): void
    {
        foreach (Arr::sortedUnion(array_keys($old), array_keys($new)) as $keyword) {
            $kind = SchemaReading::kindOf($keyword);

            if ($kind === null) {
                continue;
            }

            $found = match ($kind) {
                ReadingKind::Discriminator => $this->compareDiscriminator($old, $new, $path, $id, $request),
                ReadingKind::Nullability => $this->compareNullability($old, $new, $path, $id, $request),
                // `$anchor`: a `$ref` may name it and this class resolves none, so a name CHANGED or gone
                // may leave a pointer naming nothing — the reading a `$defs` member leaving already gets
                // — while one arriving is safe, nothing having been able to point at it before.
                ReadingKind::Identity => $this->compareMember($keyword, $old, $new, $path, $id, 'schema.identity-changed', ($old[$keyword] ?? null) !== null),
                // `$id` is that AND a base URI: one ARRIVING re-bases every `$ref` beneath it, so a
                // pointer that resolved at the document root now resolves inside the new resource and
                // every generated client's target moves. Nothing here resolves a `$ref`, so which
                // pointers moved is what cannot be computed and both directions gate.
                ReadingKind::Base => $this->compareMember($keyword, $old, $new, $path, $id, 'schema.identity-changed', true),
                // `$schema` names the dialect every keyword beside it is read in, so a comparison
                // spanning a change to it compared two languages; that and a keyword nobody has decided
                // are breaking for the same reason the indeterminate case always is.
                ReadingKind::Dialect => $this->compareMember($keyword, $old, $new, $path, $id, 'schema.dialect-changed', true),
                ReadingKind::Undecided => $this->compareMember($keyword, $old, $new, $path, $id, 'schema.keyword-changed', true),
                // Read by a comparison of its own, reported as the non-event it is by the annotation
                // comparison, or read by nothing — each named in the row that says so.
                ReadingKind::Elsewhere, ReadingKind::Annotation, ReadingKind::Unread => [],
            };

            foreach ($found as $change) {
                $changes[] = $change;
            }
        }
    }

    /**
     * The Discriminator Object: which subschema a payload deserialises as. The keyword ARRIVING narrows —
     * a client that could send any branch must now tag it — and it leaving widens the schema while taking
     * the tag a response reader was switching on with it, which is `schema.enum-removed`'s argument
     * exactly. What moved inside one both sides carry is {@see SchemaReading::discriminatorMoves()}'s
     * answer, and what each direction is worth is {@see verdict()}'s. A `propertyName` rewritten and a
     * mapping entry repointed are the changes nothing can order — the payload still validates and the
     * client still compiles while the object it builds is the wrong type.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return list<Change>
     */
    private function compareDiscriminator(array $old, array $new, string $path, string $id, bool $request): array
    {
        $child = $path.'.discriminator';
        $had = array_key_exists('discriminator', $old);
        $has = array_key_exists('discriminator', $new);

        if ($had !== $has) {
            [$breaking] = self::verdict($has ? RefinementMove::Narrowed : RefinementMove::Widened, $request);

            return [$this->change(
                $has ? ChangeKind::Added : ChangeKind::Removed,
                $id,
                $child,
                $breaking,
                'schema.discriminator-'.($has ? 'added' : 'removed'),
                null,
                null,
                null,
            )];
        }

        $changes = [];

        foreach (SchemaReading::discriminatorMoves($old['discriminator'] ?? null, $new['discriminator'] ?? null) as $member => $move) {
            [$breaking, $suffix] = self::verdict($move['move'], $request);

            $changes[] = $this->change(
                ChangeKind::Changed,
                $id,
                $child.'.'.$member,
                $breaking,
                'schema.discriminator-'.$suffix,
                (string) $member,
                $move['old'],
                $move['new'],
            );
        }

        return $changes;
    }

    /**
     * `nullable`, read beside the type union it is the other dialect of, so migrating one spelling to the
     * other reports nothing here ({@see SchemaReading::nullability()}). A null withdrawn narrows and one
     * admitted widens; the verdict each earns is {@see verdict()}'s.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return list<Change>
     */
    private function compareNullability(array $old, array $new, string $path, string $id, bool $request): array
    {
        $move = SchemaReading::nullability(
            $old,
            $new,
            isset(self::typeSet($old)['null']),
            isset(self::typeSet($new)['null']),
        );

        if ($move === RefinementMove::Unchanged) {
            return [];
        }

        return [$this->nullabilityChange($move, $request, $path, $id, $old['nullable'] ?? null, $new['nullable'] ?? null)];
    }

    /**
     * A null admitted or withdrawn, in whichever spelling: one code and one pointer, so the same edit is
     * the same finding however it was written. Where no side wrote the keyword, its fields say what it
     * would have said.
     */
    private function nullabilityChange(RefinementMove $move, bool $request, string $path, string $id, mixed $before = null, mixed $after = null): Change
    {
        [$breaking, $suffix] = self::verdict($move, $request);

        if ($before === null && $after === null) {
            $before = $move === RefinementMove::Narrowed;
            $after = $move === RefinementMove::Widened;
        }

        return $this->change(ChangeKind::Changed, $id, $path.'.nullable', $breaking, 'schema.nullable-'.$suffix, 'nullable', $before, $after);
    }

    /**
     * One member compared as a value, under the code and verdict its reading carries — the three readings
     * whose whole question is "did this change", each stated at the arm that names it. A keyword nobody
     * has decided lands here too, reported rather than passing as safe while its decision is owed: a
     * degradation and not a plan, since `SchemaReadingDiffTest` names the keyword until somebody writes
     * its row.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return list<Change>
     */
    private function compareMember(string $keyword, array $old, array $new, string $path, string $id, string $code, bool $breaking): array
    {
        $before = $old[$keyword] ?? null;
        $after = $new[$keyword] ?? null;

        if (ValueKey::of($before) === ValueKey::of($after)) {
            return [];
        }

        return [$this->change(ChangeKind::Changed, $id, $path.'.'.$keyword, $breaking, $code, $keyword, $before, $after)];
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  list<Change>  $changes
     */
    private function compareProperties(array $old, array $new, string $path, string $id, bool $request, array &$changes): void
    {
        $oldProps = self::properties($old);
        $newProps = self::properties($new);

        $names = Arr::sortedUnion(array_keys($oldProps), array_keys($newProps));

        foreach ($names as $name) {
            $propPath = $path.'.properties.'.$name;
            $oldProperty = $oldProps[$name] ?? null;
            $newProperty = $newProps[$name] ?? null;

            // A property declared `false` is FORBIDDEN, not declared — so it appearing or disappearing
            // is a constraint changing rather than a property changing, and never the `property-added`
            // a consumer can start reading. Reported as the narrowing it is, at either end.
            if ($oldProperty === false || $newProperty === false) {
                foreach (self::tolerated($this->compareSubschema($oldProperty, $newProperty, $propPath, $id, $request), $propPath) as $child) {
                    $changes[] = $child;
                }

                continue;
            }

            // `array_key_exists`, not `isset`: a property declared null publishes as the empty schema,
            // and reading it as a missing member reported the property removed when it was still there.
            if (! array_key_exists($name, $newProps)) {
                // Losing a response property breaks whoever read it. On a request a client may go on
                // sending it, unless the schema now refuses a member it does not declare.
                $changes[] = $this->change(ChangeKind::Removed, $id, $propPath, ! $request || self::refusesUndeclared($new), 'schema.property-removed', null, null, null);

                continue;
            }

            if (! array_key_exists($name, $oldProps)) {
                $changes[] = $this->change(ChangeKind::Added, $id, $propPath, false, 'schema.property-added', null, null, null);

                continue;
            }

            foreach ($this->compareSubschema($oldProperty, $newProperty, $propPath, $id, $request) as $child) {
                $changes[] = $child;
            }
        }
    }

    /**
     * Whether an object of `$schema` may hold only the members it declares.
     *
     * @param  array<string, mixed>  $schema
     */
    private static function refusesUndeclared(array $schema): bool
    {
        return ($schema['additionalProperties'] ?? null) === false || ($schema['unevaluatedProperties'] ?? null) === false;
    }

    /**
     * A member that was forbidden and may now appear is what a property added is: one more member, which
     * a reader passes over. So that one widening, at the member's own position, gates neither side.
     *
     * @param  list<Change>  $changes
     * @return list<Change>
     */
    private static function tolerated(array $changes, string $path): array
    {
        return array_map(static fn (Change $change): Change => $change->path === $path && $change->code === self::ALWAYS_INVALID.'removed'
            ? $change->withBreaking(false)
            : $change, $changes);
    }

    /**
     * Every subschema position either side carries, in one sorted pass so the answer never depends on
     * which side declared what. What a position is worth is {@see SchemaPolarity}'s recorded decision;
     * a keyword it has no row for is read conservatively rather than skipped.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  list<Change>  $changes
     */
    private function comparePositions(array $old, array $new, string $path, string $id, bool $request, array &$changes): void
    {
        foreach (Arr::sortedUnion(array_keys($old), array_keys($new)) as $keyword) {
            $position = SchemaKeywords::positionOf($keyword);

            if ($position === null) {
                continue;
            }

            $rule = SchemaPolarity::rule($keyword);

            if ($position === SchemaKeywords::POSITION_SCHEMA_MAP) {
                $this->compareMemberMap($keyword, $rule, $old, $new, $path, $id, $request, $changes);
            } elseif ($position === SchemaKeywords::POSITION_SCHEMA_LIST) {
                $this->compareMemberList($keyword, $rule, $old, $new, $path, $id, $request, $changes);
            } elseif ($position === SchemaKeywords::POSITION_STRING_LIST_MAP) {
                $this->compareDependentRequired($keyword, $rule, $old, $new, $path, $id, $request, $changes);
            } else {
                $this->compareSinglePosition($keyword, $rule, $old, $new, $path, $id, $request, $changes);
            }
        }
    }

    /**
     * One subschema at `$keyword`. Where the keyword's absence is a claim of its own — `not` and
     * `contains`, the two positions where no keyword and the empty schema say opposite things —
     * presence is settled first and the descent happens only where both sides carry one.
     *
     * @param  Rule  $rule
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  list<Change>  $changes
     */
    private function compareSinglePosition(string $keyword, array $rule, array $old, array $new, string $path, string $id, bool $request, array &$changes): void
    {
        $child = $path.'.'.$keyword;
        $had = array_key_exists($keyword, $old);
        $has = array_key_exists($keyword, $new);

        if ($rule['member'] !== SchemaMember::EmptySchema && $had !== $has) {
            $changes[] = $this->presence($keyword, $rule, $has, self::keywordGates($rule, $has, $has ? $new : $old), $request, $child, $id);

            return;
        }

        $found = $this->compareSubschema($old[$keyword] ?? null, $new[$keyword] ?? null, $child, $id, $request);

        foreach ($this->reclassified(in_array($keyword, self::MEMBER_KEYWORDS, true) ? self::tolerated($found, $child) : $found, $rule) as $change) {
            $changes[] = $change;
        }
    }

    /**
     * A map of subschemas. `properties` has its own comparison — a member there is a property a
     * consumer reads rather than a constraint on one — and at every other map an absent member says
     * what the empty schema says, so a member arriving or leaving needs no code of its own. A `$defs`
     * member is the exception: it is a store a `$ref` may name, so presence is a claim.
     *
     * @param  Rule  $rule
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  list<Change>  $changes
     */
    private function compareMemberMap(string $keyword, array $rule, array $old, array $new, string $path, string $id, bool $request, array &$changes): void
    {
        if ($rule['member'] === SchemaMember::Property) {
            $this->compareProperties($old, $new, $path, $id, $request, $changes);

            return;
        }

        $oldMembers = Hydrate::mapOrNull($old[$keyword] ?? null) ?? [];
        $newMembers = Hydrate::mapOrNull($new[$keyword] ?? null) ?? [];
        $child = $path.'.'.$keyword;

        foreach (Arr::sortedUnion(array_keys($oldMembers), array_keys($newMembers)) as $name) {
            $member = $child.'.'.$name;
            $had = array_key_exists($name, $oldMembers);
            $has = array_key_exists($name, $newMembers);

            if ($rule['member'] === SchemaMember::Store && $had !== $has) {
                $changes[] = $this->presence($keyword, $rule, $has, SchemaPolarity::memberPresence($rule['member'], $has, $request), $request, $member, $id);

                continue;
            }

            $found = $this->compareSubschema($oldMembers[$name] ?? null, $newMembers[$name] ?? null, $member, $id, $request);

            foreach ($this->reclassified(in_array($keyword, self::MEMBER_KEYWORDS, true) ? self::tolerated($found, $member) : $found, $rule) as $change) {
                $changes[] = $change;
            }
        }
    }

    /**
     * A list of subschemas — the composition keywords, plus `prefixItems`, where the INDEX is the
     * contract (index 2 constrains the third element and nothing else) so the index pairs and an
     * absent slot is an unconstrained one. Everywhere else the members pair by what they ARE
     * ({@see pairBranches()}), and the ones left over arrived or went.
     *
     * The KEYWORD arriving or leaving is settled first, exactly as at a single position, and it is a
     * different statement from a branch doing so: the side without an `anyOf` was not carrying an empty
     * union, it was carrying no union constraint at all, so every branch reading as arrived would report
     * the narrowing as the widening a branch added to an existing union is.
     *
     * @param  Rule  $rule
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  list<Change>  $changes
     */
    private function compareMemberList(string $keyword, array $rule, array $old, array $new, string $path, string $id, bool $request, array &$changes): void
    {
        $before = self::branches($old[$keyword] ?? null);
        $after = self::branches($new[$keyword] ?? null);
        $child = $path.'.'.$keyword;
        $had = array_key_exists($keyword, $old);
        $has = array_key_exists($keyword, $new);

        if ($rule['member'] !== SchemaMember::EmptySchema && $had !== $has) {
            $changes[] = $this->presence($keyword, $rule, $has, self::keywordGates($rule, $has, $has ? $new : $old), $request, $child, $id);

            return;
        }

        if ($rule['pairsByIndex']) {
            $slots = max(count($before), count($after));

            for ($i = 0; $i < $slots; $i++) {
                foreach ($this->reclassified($this->compareSubschema($before[$i] ?? null, $after[$i] ?? null, $child.'.'.$i, $id, $request), $rule) as $change) {
                    $changes[] = $change;
                }
            }

            return;
        }

        [$pairs, $gone, $arrived] = $this->pairBranches($before, $after);

        foreach ($pairs as [$i, $j]) {
            foreach ($this->reclassified($this->compareSubschema($before[$i], $after[$j], $child.'.'.$j, $id, $request), $rule) as $change) {
                $changes[] = $change;
            }
        }

        foreach ($gone as $i) {
            $changes[] = $this->presence($keyword, $rule, false, SchemaPolarity::memberPresence($rule['member'], false, $request), $request, $child.'.'.$i, $id);
        }

        foreach ($arrived as $j) {
            $changes[] = $this->presence($keyword, $rule, true, SchemaPolarity::memberPresence($rule['member'], true, $request), $request, $child.'.'.$j, $id);
        }
    }

    /**
     * `dependentRequired`: per property, the properties its presence makes required. A dependency
     * arriving or leaving is a presence question like any other, so the verdict is
     * {@see SchemaPolarity::memberPresence()}'s rather than one made here, under the verdict rule every
     * direction in this class gets ({@see verdict()}).
     *
     * @param  Rule  $rule
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  list<Change>  $changes
     */
    private function compareDependentRequired(string $keyword, array $rule, array $old, array $new, string $path, string $id, bool $request, array &$changes): void
    {
        $oldMap = Hydrate::mapOrNull($old[$keyword] ?? null) ?? [];
        $newMap = Hydrate::mapOrNull($new[$keyword] ?? null) ?? [];
        $stem = $rule['code'] ?? $keyword;

        foreach (Arr::sortedUnion(array_keys($oldMap), array_keys($newMap)) as $name) {
            $before = Hydrate::stringList($oldMap[$name] ?? null);
            $after = Hydrate::stringList($newMap[$name] ?? null);
            $member = $path.'.'.$keyword.'.'.$name;

            if (array_diff($after, $before) !== []) {
                [$breaking] = self::verdict(SchemaPolarity::memberPresence($rule['member'], true, $request), $request);
                $changes[] = $this->change(ChangeKind::Changed, $id, $member, $breaking, 'schema.'.$stem.'-added', $name, $before, $after);
            }

            if (array_diff($before, $after) !== []) {
                [$breaking] = self::verdict(SchemaPolarity::memberPresence($rule['member'], false, $request), $request);
                $changes[] = $this->change(ChangeKind::Changed, $id, $member, $breaking, 'schema.'.$stem.'-removed', $name, $before, $after);
            }
        }
    }

    /**
     * Every refinement keyword either side carries, in one sorted pass so the answer never depends on
     * which side declared what. Which way each moved is {@see SchemaRefinement}'s recorded decision;
     * what that direction is worth is {@see verdict()}'s, the one rule the enum comparison beside it
     * already gets.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  list<Change>  $changes
     */
    private function compareRefinements(array $old, array $new, string $path, string $id, bool $request, array &$changes): void
    {
        foreach (Arr::sortedUnion(array_keys($old), array_keys($new)) as $keyword) {
            $kind = SchemaRefinement::kindOf($keyword);

            // Not a refinement, or one with a comparison of its own — `enum`, `format`, `contentSchema`
            // and the two `contains` bounds, each named in the rule that sends it there.
            if ($kind === null || $kind === RefinementKind::Elsewhere) {
                continue;
            }

            $move = SchemaRefinement::move($keyword, $old, $new);

            if ($move === RefinementMove::Unchanged) {
                continue;
            }

            [$breaking, $suffix] = self::verdict($move, $request);

            $changes[] = $this->change(
                ChangeKind::Changed,
                $id,
                $path.'.'.$keyword,
                $breaking,
                'schema.refinement-'.$suffix,
                $keyword,
                $old[$keyword] ?? null,
                $new[$keyword] ?? null,
            );
        }
    }

    /**
     * `minContains`/`maxContains`, the bounds on how many items `contains` has to match. Both are inert
     * with no `contains` beside them, so they are read only where both sides carry one; where `contains`
     * itself arrives or leaves, that is the whole change and {@see presence()} states it.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  list<Change>  $changes
     */
    private function compareContainsBounds(array $old, array $new, string $path, string $id, bool $request, array &$changes): void
    {
        if (! array_key_exists('contains', $old) || ! array_key_exists('contains', $new)) {
            return;
        }

        $wasAtLeast = SchemaKeywords::minContains($old);
        $isAtLeast = SchemaKeywords::minContains($new);

        if ($wasAtLeast !== $isAtLeast) {
            $changes[] = $this->containsBound(
                self::moved($isAtLeast > $wasAtLeast),
                $request,
                $path.'.minContains',
                $id,
                'minContains',
                $wasAtLeast,
                $isAtLeast,
            );
        }

        $wasCapped = SchemaKeywords::maxContains($old);
        $isCapped = SchemaKeywords::maxContains($new);

        if ($wasCapped !== $isCapped) {
            // No cap is no bound at all, so one arriving narrows however high it is set.
            $narrowed = $isCapped !== null && ($wasCapped === null || $isCapped < $wasCapped);
            $changes[] = $this->containsBound(
                self::moved($narrowed),
                $request,
                $path.'.maxContains',
                $id,
                'maxContains',
                $wasCapped,
                $isCapped,
            );
        }
    }

    /** A bound that moved one way or the other — the two directions a numeric bound has between them. */
    private static function moved(bool $narrowed): RefinementMove
    {
        return $narrowed ? RefinementMove::Narrowed : RefinementMove::Widened;
    }

    /**
     * The KEYWORD arriving or leaving, where the schema that has it is the only side that can say
     * whether it asserts anything. That is `contains` and only `contains`: its own bounds are what
     * decide it, which is a fact about the schema rather than about the keyword, so the decision table
     * is handed the answer instead of reading it.
     *
     * @param  Rule  $rule
     * @param  array<string, mixed>  $carrier  the side that HAS the keyword
     */
    private static function keywordGates(array $rule, bool $arriving, array $carrier): RefinementMove
    {
        return SchemaPolarity::keywordPresence(
            $rule['member'],
            $arriving,
            SchemaKeywords::containsAsserts($carrier),
        );
    }

    /**
     * What a direction is worth — the ONE rule this class applies wherever one has been computed, and
     * the reason {@see SchemaPolarity}, {@see SchemaRefinement} and {@see SchemaReading} all answer in
     * the same vocabulary. NARROWED is breaking on both sides: a request rejects a body a writer used
     * to send, and a schema's `request` flag can under-state its audience, a shared component serving
     * both directions. INCOMPARABLE is breaking for that reason and one more — a false alarm costs the
     * author one look, while a false "safe" costs the consumer a broken client. WIDENED is the
     * asymmetric one, and the argument `schema.enum-value-added` is named after: a writer stays valid,
     * while a response reader meets a value, a branch, a shape or a tag it has no case for, which is
     * where a strongly-typed generated client fails outright. UNCHANGED reaches here only from a
     * presence question whose answer is that nothing moved at all.
     *
     * NARROWED gating a response is caution rather than contract: every value a reader can meet it could
     * meet before, and what may break is a generated type that lost a case.
     *
     * Three exceptions are deliberate and live elsewhere, each stated where it is made: a member newly
     * `required` and a `format` arriving narrow a response without gating it ({@see compareRequired()},
     * {@see compareFormat()}); a `properties` member is read as a field a consumer reads rather than as a
     * constraint on one ({@see compareProperties()}, {@see tolerated()}); and a change
     * under an INVERSE or CONDITIONAL position has no computable direction to hand here at all
     * ({@see reclassified()}). `type` was a fourth and is not one any more: it was classified before
     * any keyword read the audience, so its widenings were safe on both sides by omission rather than
     * by argument ({@see compareType()}).
     *
     * @return array{bool, string} whether it gates, and the suffix its `-narrowed`/`-widened`/`-changed` code takes
     */
    private static function verdict(RefinementMove $move, bool $request): array
    {
        $breaking = match ($move) {
            RefinementMove::Narrowed, RefinementMove::Incomparable => true,
            RefinementMove::Widened => ! $request,
            RefinementMove::Unchanged => false,
        };

        return [$breaking, $move->suffix()];
    }

    /**
     * A position, or one of its members, arriving or leaving — reported wherever that is not the same
     * statement as the empty schema arriving. Which way it moved is {@see SchemaPolarity}'s recorded
     * decision, settled by the caller because which of its two tables applies is the caller's question;
     * what that move is worth is {@see verdict()}'s, here as everywhere.
     *
     * @param  Rule  $rule
     */
    private function presence(string $keyword, array $rule, bool $arriving, RefinementMove $move, bool $request, string $path, string $id): Change
    {
        [$breaking] = self::verdict($move, $request);

        return $this->change(
            $arriving ? ChangeKind::Added : ChangeKind::Removed,
            $id,
            $path,
            $breaking,
            'schema.'.($rule['code'] ?? $keyword).'-'.($arriving ? 'added' : 'removed'),
            null,
            null,
            null,
        );
    }

    /**
     * The child's changes as the parent's. At a DIRECT position they already are the parent's; anywhere
     * else the verdict is forced to breaking and each change keeps its own code and path, which
     * {@see SchemaPolarity} states in full. An annotation-only edit is the exception, moving no contract
     * at any position.
     *
     * @param  list<Change>  $changes
     * @param  Rule  $rule
     * @return list<Change>
     */
    private function reclassified(array $changes, array $rule): array
    {
        if ($rule['polarity'] === SchemaPolarity::DIRECT) {
            return $changes;
        }

        $out = [];

        foreach ($changes as $change) {
            $out[] = $change->breaking || $change->code === 'schema.annotation-changed'
                ? $change
                : $change->withBreaking(true);
        }

        return $out;
    }

    /**
     * One of `contains`' own bounds, which keep a code of their own because they bound a keyword rather
     * than the value. The direction is the caller's — no cap is no bound, so one arriving narrows
     * however high it is set — and the verdict is {@see verdict()}'s, the same rule `maxItems` gets one
     * table over.
     */
    private function containsBound(RefinementMove $move, bool $request, string $path, string $id, string $field, ?int $old, ?int $new): Change
    {
        [$breaking, $suffix] = self::verdict($move, $request);

        return $this->change(
            ChangeKind::Changed,
            $id,
            $path,
            $breaking,
            'schema.contains-bound-'.$suffix,
            $field,
            $old,
            $new,
        );
    }

    /**
     * One list position's members. A value that is no list is no branch at all — which is the widening
     * the canonicaliser publishes for it — so a garbage `allOf` reads as absent rather than as a branch
     * nobody wrote.
     *
     * @return list<mixed>
     */
    private static function branches(mixed $value): array
    {
        return is_array($value) && array_is_list($value) ? $value : [];
    }

    /**
     * Which of two lists' branches are the same branch. The ladder is
     * {@see ComponentNames}' rule applied to a list of branches: a member's own identity, then the
     * component it names, then what it refines ({@see RefinedUnion::key()}), then its content — never its
     * position, or reordering `oneOf` would read as rewriting every branch. Where one rung matches two members on a side they pair in index order,
     * which is immaterial while the rung is what makes them equal.
     *
     * The last rung is the only inexact one, and it is why an inline branch edited in place reads as an
     * edit rather than as one branch gone and another arrived: ONE left over on each side, neither
     * naming a component, is one branch changed. Two members naming DIFFERENT components are never
     * that — a branch naming a component IS that component, so swapping the name swaps the branch, and
     * pairing them would publish `schema.ref-changed` (non-breaking) over a union branch a consumer has
     * no case for. A list of ONE on each side is the exception, because a one-branch composition is its
     * branch: its branch repointed is the schema repointed, read as a bare pointer's move is.
     *
     * @param  list<mixed>  $old
     * @param  list<mixed>  $new
     * @return array{list<array{int, int}>, list<int>, list<int>}
     */
    private function pairBranches(array $old, array $new): array
    {
        $refined = fn (?ComponentRefs $refs): Closure => static fn (mixed $branch): ?string => $refs === null ? null : RefinedUnion::key($branch, $refs);

        /** @var list<array{callable(mixed): ?string, callable(mixed): ?string}> $rungs */
        $rungs = [
            [self::identityKey(...), self::identityKey(...)],
            [self::refKey(...), self::refKey(...)],
            [$refined($this->oldRefs), $refined($this->newRefs)],
            [ValueKey::of(...), ValueKey::of(...)],
        ];

        $pairs = [];
        $oldLeft = array_keys($old);
        $newLeft = array_keys($new);

        foreach ($rungs as [$oldRung, $newRung]) {
            /** @var array<string, list<int>> $waiting */
            $waiting = [];

            foreach ($newLeft as $j) {
                $key = $newRung($new[$j]);

                if ($key !== null) {
                    $waiting[$key][] = $j;
                }
            }

            $unpaired = [];
            $taken = [];

            foreach ($oldLeft as $i) {
                $key = $oldRung($old[$i]);

                if ($key === null || ($waiting[$key] ?? []) === []) {
                    $unpaired[] = $i;

                    continue;
                }

                $j = (int) array_shift($waiting[$key]);
                $pairs[] = [$i, $j];
                $taken[$j] = true;
            }

            $oldLeft = $unpaired;
            $newLeft = array_values(array_filter($newLeft, static fn (int $j): bool => ! isset($taken[$j])));
        }

        if (count($oldLeft) === 1 && count($newLeft) === 1
            && ((count($old) === 1 && count($new) === 1)
                || (self::refKey($old[$oldLeft[0]]) === null && self::refKey($new[$newLeft[0]]) === null))) {
            $pairs[] = [$oldLeft[0], $newLeft[0]];
            $oldLeft = [];
            $newLeft = [];
        }

        usort($pairs, static fn (array $a, array $b): int => [$a[1], $a[0]] <=> [$b[1], $b[0]]);

        return [$pairs, $oldLeft, $newLeft];
    }

    /** The Docuccino id a branch carries — the identity every other pairing in the diff runs on. */
    private static function identityKey(mixed $member): ?string
    {
        $map = Hydrate::mapOrNull($member);
        $meta = $map === null ? null : Hydrate::mapOrNull($map['x-docuccino'] ?? null);

        return $meta === null ? null : Hydrate::stringOrNull($meta['id'] ?? null);
    }

    /** The component a branch names, which is what the branch IS — wrapped in a one-branch composition or not. */
    private static function refKey(mixed $member): ?string
    {
        $map = Hydrate::mapOrNull(self::unwrapped($member));

        return $map === null ? null : Hydrate::stringOrNull($map['$ref'] ?? null);
    }

    private function change(ChangeKind $kind, string $id, string $path, bool $breaking, string $code, ?string $field, mixed $old, mixed $new): Change
    {
        $fields = $field === null ? [] : [new FieldChange($field, $old, $new)];

        return new Change($kind, ChangeTarget::Schema, $id, $path, $breaking, $code, $fields, $this->subject);
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, true>
     */
    private static function typeSet(array $schema): array
    {
        $type = $schema['type'] ?? null;

        $set = [];
        if (is_string($type)) {
            $set[$type] = true;
        } elseif (is_array($type)) {
            foreach ($type as $item) {
                if (is_string($item)) {
                    $set[$item] = true;
                }
            }
        }

        return $set;
    }

    /**
     * The declared properties, each RAW: what a member is worth is {@see compareSubschema()}'s question,
     * and a reader that keeps only the members it recognises as maps drops the rest — a comparison that
     * never sees a member reports it added or removed, which is how a property declared `false` read as
     * a property that had gone.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private static function properties(array $schema): array
    {
        // Through `mapOrNull`, not `is_array`: `properties: {}` — no declared properties, which is what
        // an object of unknown shape publishes — arrives as a stdClass from any faithful read of an
        // artifact, and a null here would have every property read as added.
        return Hydrate::mapOrNull($schema['properties'] ?? null) ?? [];
    }

    /**
     * One subschema as the keyword map the comparisons want. `true`, an absent member and anything that
     * is no schema at all are the empty schema, which is what each of them means and publishes.
     *
     * @return array<string, mixed>
     */
    private static function asSchema(mixed $value): array
    {
        return Hydrate::mapOrNull($value) ?? [];
    }

    /**
     * `number` admits every integer, so `integer` beside it says nothing.
     *
     * @param  array<string, true>  $types
     * @return array<string, true>
     */
    private static function withoutRedundantInteger(array $types): array
    {
        return isset($types['number']) ? array_diff_key($types, ['integer' => true]) : $types;
    }

    /**
     * Whether `$superset` admits every type in `$subset`. An integer is a number.
     *
     * @param  array<string, true>  $superset
     * @param  array<string, true>  $subset
     */
    private static function isSuperset(array $superset, array $subset): bool
    {
        foreach ($subset as $key => $_) {
            if (! isset($superset[$key]) && ! ($key === 'integer' && isset($superset['number']))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<mixed>  $from
     * @param  list<mixed>  $against
     * @return list<mixed>
     */
    private static function valueDiff(array $from, array $against): array
    {
        $againstKeys = [];
        foreach ($against as $value) {
            $againstKeys[ValueKey::of($value)] = true;
        }

        $out = [];
        foreach ($from as $value) {
            if (! isset($againstKeys[ValueKey::of($value)])) {
                $out[] = $value;
            }
        }

        return $out;
    }
}
