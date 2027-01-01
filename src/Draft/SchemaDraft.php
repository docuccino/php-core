<?php

declare(strict_types=1);

namespace Docuccino\Core\Draft;

use Docuccino\Core\Document\NodeExtension;
use Docuccino\Core\Document\SchemaObject;
use Docuccino\Core\Extensions\Validation\DeepObjectMembers;
use Docuccino\Core\Facts\ErrorName;
use Docuccino\Core\Facts\FactLog;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Patch\PatchGuard;
use Docuccino\Core\Patch\PatchResult;
use Docuccino\Core\Patch\Remove;
use Docuccino\Core\Support\Arr;
use Docuccino\Core\Support\Json;
use Docuccino\Core\Support\JsonValue;
use LogicException;

/**
 * A mutable JSON Schema builder. Scalar keywords (type, format, enum, required, …) go through the
 * guard; nested object properties merge by name, so a later layer can patch a single property without
 * discarding inferred siblings.
 */
final class SchemaDraft
{
    private readonly PatchGuard $guard;

    /** What producers have stated about individual members' requiredness — see {@see requirements()}. */
    private readonly PatchGuard $requiredMembers;

    /**
     * @var array<string, SchemaDraft>
     */
    private array $properties = [];

    /**
     * Member names a subtraction took off this schema ({@see removeProperty()}).
     *
     * @var list<string>
     */
    private array $removed = [];

    /** Who last wrote a shape here whole ({@see declareShape()}), and null where nobody did. */
    private ?Contribution $declaredBy = null;

    /**
     * The bodies errors are sent as, each kept apart as well as patched in ({@see throwing()}).
     *
     * @var list<array{schema: array<string, mixed>, by: Contribution, name: ?ErrorName}>
     */
    private array $thrown = [];

    /** What is stated here beside those, and null where nothing is ({@see answered()}). */
    private ?PatchGuard $answered = null;

    private ?string $id = null;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $mock = null;

    /**
     * Additive semantic facts recorded under this schema's `x-docuccino.facts`, as a parameter's are
     * ({@see ParameterDraft::setDocuccinoFact()}): nothing contests them, so they skip the guard.
     *
     * @var array<string, mixed>
     */
    private array $facts = [];

    private readonly DescriptionNotes $descriptionNotes;

    /**
     * @internal An extension is given one by the draft it is part of.
     *
     * @param  FactLog|null  $log  where it is, if what is written to it is kept
     */
    public function __construct(private readonly ?FactLog $log = null)
    {
        $this->guard = new PatchGuard($log);
        $this->requiredMembers = new PatchGuard($log?->at('required'));
        $this->descriptionNotes = new DescriptionNotes;
    }

    /**
     * Add a sentence beneath whatever description wins, such as what a member's validation enforces,
     * rather than contesting the description itself ({@see DescriptionNotes}). `$inOwnDescription` where
     * the description `$by` writes already states it.
     */
    public function declareDescriptionNote(string $note, Contribution $by, bool $inOwnDescription = false): void
    {
        $this->log?->at('description')->wrote($note, $by, isNote: true, inDescription: $inOwnDescription);
        $this->descriptionNotes->declare($note, $by, $inOwnDescription);
    }

    public function set(string $keyword, mixed $value, Contribution $by): PatchResult
    {
        if ($this->thrown !== [] || $this->answered !== null) {
            $this->answered()->apply($keyword, $value, $by);
        }

        return $this->guard->apply($keyword, $value, $by);
    }

    /**
     * State the body an error is sent as. It is patched in as any other, unless the status also answers with a
     * body the action returns: then {@see freeze()} publishes the two, whichever was stated first.
     *
     * @internal
     *
     * @param  array<array-key, mixed>  $schema
     */
    public function throwing(array $schema, Contribution $by, ?ErrorName $name = null): void
    {
        $schema = Arr::stringKeyed(array_diff_key($schema, ['x-docuccino' => true]));
        if ($this->thrown === [] && $this->guard->fields() !== []) {
            $this->answered();
        }
        $this->thrown[] = ['schema' => $schema, 'by' => $by, 'name' => $name];
        foreach ($schema as $keyword => $value) {
            $this->guard->apply($keyword, $value, $by);
        }
    }

    /**
     * What is stated here beside the bodies thrown. Asking says there is such a body, whatever its shape.
     *
     * @internal
     */
    public function answered(): PatchGuard
    {
        if ($this->answered === null) {
            $this->answered = new PatchGuard;
            foreach ($this->thrown === [] ? $this->guard->contributions() : [] as $keyword => ['value' => $value, 'by' => $by]) {
                $this->answered->apply($keyword, $value, $by);
            }
        }

        return $this->answered;
    }

    /**
     * @internal
     *
     * @return list<array{schema: array<string, mixed>, by: Contribution, name: ?ErrorName}>
     */
    public function thrown(): array
    {
        return $this->thrown;
    }

    /**
     * The bodies returned and thrown here as one, or null where there is only one, or where somebody who outranks
     * inference has said what is sent.
     *
     * @internal
     */
    public function joined(): ?JoinedBody
    {
        $above = Contribution::integration('');

        if ($this->thrown === [] || $this->properties !== [] || $this->declaredBy?->outranks($above) === true) {
            return null;
        }
        if ($this->answered !== null) {
            return $this->answered->outranksAll($above) ? JoinedBody::of($this->answered->resolved(), $this->thrown) : null;
        }

        // Errors alone, each sent with a body of its own: patched into one they would describe none of them.
        return count(array_unique(array_map(Json::stable(...), array_column($this->thrown, 'schema')))) > 1
            ? JoinedBody::of(null, $this->thrown)
            : null;
    }

    /**
     * Write a whole schema as ONE declared shape: the keywords it states are applied, and the ones it
     * leaves out are retracted wherever it outranks them. Use this for a converted type — a
     * `#[Response(type: …)]` body, a parameter's declared type, an envelope a trace worked out — and
     * {@see set()} for patching a single keyword.
     *
     * The rule, stated once: **a declaration states its shape whole.** Keywords compose as a
     * conjunction, so a superseded one left standing publishes something nobody declared — a map
     * inference's `additionalProperties` beside a declared closed shape says extra keys are allowed,
     * an inferred `type`/`items` beside a declared `$ref` says the body must satisfy both. Which
     * keywords a shape supersedes is {@see SchemaKeywords}: the ones describing the value's shape go
     * unless restated, the ones refining a type go once the declared shape is not that type, and
     * annotations — a description, an authored example — stay, because they were never about the
     * shape. A write that states no shape at all supersedes nothing.
     *
     * Retraction is a guarded write like any other, so it is bounded by precedence: an overlay-stated
     * keyword survives an attribute-declared shape. And a shape that stands already keeps out what it
     * supersedes of one that cannot outrank it, whichever of the two is written first ({@see under()}).
     *
     * @param  array<string, mixed>  $schema
     */
    public function declareShape(array $schema, Contribution $by): void
    {
        if ($this->log === null) {
            $this->writeShape($schema, $by);

            return;
        }

        $this->log->wrote($schema, $by, fn () => $this->writeShape($schema, $by), isWhole: true);
    }

    /** @param  array<string, mixed>  $schema */
    private function writeShape(array $schema, Contribution $by): void
    {
        $this->declaredBy = $by;
        $under = $this->under($schema, $by);
        if ($under !== null) {
            foreach (array_diff_key($schema, $under['left']) as $keyword => $lost) {
                // Taken out by the shape that stands, so the trail still says what was declared.
                $this->guard->apply((string) $keyword, Remove::value(), $under['of']);
            }
            $schema = [...$schema, ...$under['left']];
        } elseif (SchemaKeywords::statesShape($schema)) {
            $standing = $this->guard->resolved();
            foreach (SchemaKeywords::survivors($schema, $standing) as $keyword => $survivor) {
                if ($survivor === null) {
                    $this->guard->apply($keyword, Remove::value(), $by);
                } elseif ($survivor[0] !== $standing[$keyword]) {
                    $this->guard->apply($keyword, $survivor[0], $by);
                }
            }

            // Nested property drafts are the other half of `properties`, and freeze() publishes them
            // over the keyword — so a shape that supersedes the keyword has to take them with it, or
            // the declared body would lose to the properties it replaced.
            foreach ($this->properties as $name => $property) {
                if ($property->isSupersededBy($by)) {
                    unset($this->properties[$name]);
                }
            }
        }

        foreach ($schema as $keyword => $value) {
            $this->set((string) $keyword, $value, $by);
        }
    }

    /**
     * What a shape standing here leaves of `$schema` as `$by` declares it, and whose shape it is; null where
     * nothing `$by` cannot outrank states one.
     *
     * @internal
     *
     * @param  array<string, mixed>  $schema
     * @return array{left: array<string, mixed>, of: Contribution}|null
     */
    public function under(array $schema, Contribution $by): ?array
    {
        $held = array_filter($this->guard->contributions(), static fn (array $said): bool => ! $by->outranks($said['by']));
        $standing = array_map(static fn (array $said): mixed => $said['value'], $held);
        if ($held === [] || ! SchemaKeywords::statesShape($standing)) {
            return null;
        }

        $left = array_filter(SchemaKeywords::survivors($standing, $schema), static fn (?array $survivor): bool => $survivor !== null);
        // A union says its types in its branches, and one that admits the format has nothing against it.
        if (isset($schema['format']) && SchemaKeywords::admitsFormat($standing, $schema)) {
            $left['format'] = [$schema['format']];
        }

        return ['left' => array_map(static fn (array $survivor): mixed => $survivor[0], $left), 'of' => $held[array_key_first($held)]['by']];
    }

    /**
     * What each contribution says of this schema, and whether it declared a whole shape.
     *
     * @internal For {@see ResponseDraft::facts()}.
     *
     * @return list<array{by: Contribution, schema: array<string, mixed>, isWhole: bool}>
     */
    public function statements(): array
    {
        if ($this->properties !== []) {
            throw new LogicException('A schema built a property at a time cannot be stated: its properties are in no keyword.');
        }

        $statements = array_map(
            fn (array $said): array => ['by' => $said['by'], 'schema' => $said['fields'], 'isWhole' => $this->declaredBy?->equals($said['by']) === true],
            $this->guard->contributionsTogether(),
        );

        return $statements === [] && $this->declaredBy !== null ? [['by' => $this->declaredBy, 'schema' => [], 'isWhole' => true]] : $statements;
    }

    public function property(string $name): self
    {
        if (! isset($this->properties[$name])) {
            $log = $this->log?->part('properties', $name);
            $this->properties[$name] = $made = new self($log);
            $log?->while(fn (): bool => in_array($made, $this->properties, true));
        }

        return $this->properties[$name];
    }

    public function hasProperty(string $name): bool
    {
        return isset($this->properties[$name]);
    }

    /**
     * State whether ONE member belongs in this schema's `required` list ({@see requirements()}).
     *
     * @internal Core-only — an extension does not hold the parent, so it states one through
     * {@see DeepObjectMembers::stateRequired()}.
     */
    public function stateMemberRequired(string $member, bool $required, Contribution $by): PatchResult
    {
        return $this->requiredMembers->apply($member, $required, $by);
    }

    /**
     * {@see removeProperty()}'s own answer, asked without removing anything, so a caller judging a
     * subtraction and the subtraction itself cannot disagree.
     *
     * @internal Core-only — see {@see propertyNames()}.
     */
    public function publishesProperty(string $name): bool
    {
        return in_array($name, $this->propertyNames(), true);
    }

    /**
     * The member names {@see freeze()} will publish: the nested drafts where there are any, else the keys
     * of a `properties` written whole. Both, or a subtraction against a declared shape finds nothing.
     *
     * @internal Core-only — a name is a member of a CONTAINER, so an extension asks
     * {@see DeepObjectMembers} instead.
     *
     * @return list<string>
     */
    public function propertyNames(): array
    {
        $resolved = $this->resolvedField('properties');
        $names = $this->properties !== []
            ? array_keys($this->properties)
            : array_keys(is_array($resolved) ? $resolved : []);

        return array_values(array_diff(array_map(strval(...), $names), $this->removed));
    }

    /**
     * Take one member off this schema, and off the `required` list its PARENT keeps — the only place both
     * are in view. Answers whether the schema published the name. Applied at {@see freeze()} rather than
     * through the guard, so nothing outranks it, as {@see OperationDraft::removeParameter()} already does
     * for a whole parameter (docs/design/defect-classes.md §"A subtraction leaves no evidence").
     *
     * @internal Core-only — see {@see propertyNames()}.
     */
    public function removeProperty(string $name): bool
    {
        $this->log?->at('properties', $name)->wrote(null);
        $published = $this->publishesProperty($name);

        unset($this->properties[$name]);

        if (! in_array($name, $this->removed, true)) {
            $this->removed[] = $name;
        }

        return $published;
    }

    /**
     * @internal Not part of the frozen extension-author surface — an identity is a function of the
     * assembled document and is stamped on the frozen node, so nothing an extension sees decides one.
     */
    public function assignId(?string $id): self
    {
        $this->id = $id;

        return $this;
    }

    /**
     * @param  array<string, mixed>|null  $mock
     */
    public function assignMock(?array $mock): self
    {
        $this->log?->at('x-docuccino', 'mock')->wrote($mock === null ? null : (object) $mock);
        $this->mock = $mock;

        return $this;
    }

    /**
     * Record an additive `x-docuccino` semantic fact on this schema.
     *
     * @internal Core-only: a fact a field's schema states reaches a parameter through the pipeline that
     * moved the schema there, and nothing an extension builds needs one.
     */
    public function setDocuccinoFact(string $key, mixed $value): self
    {
        $this->log?->at('x-docuccino', 'facts', $key)->wrote($value);
        $this->facts[$key] = $value;

        return $this;
    }

    /**
     * Take over another schema's keywords and properties, each at the contribution that wrote it — the
     * nested half of {@see ResponseDraft::absorb()}.
     *
     * @internal Core-only; extensions build drafts rather than move them about.
     */
    public function absorb(self $other): void
    {
        foreach ($other->guard->contributions() as $keyword => $write) {
            $this->guard->apply($keyword, $write['value'], $write['by']);
        }

        foreach ($other->properties as $name => $property) {
            $this->property((string) $name)->absorb($property);
        }
    }

    /** The provenance producer of the currently-winning contribution for a field, or null if unset. */
    public function producerFor(string $field): ?string
    {
        return $this->guard->producerFor($field);
    }

    /** The currently-resolved value of a field (Remove sentinels omitted), or null if unset. */
    public function resolvedField(string $field): mixed
    {
        return $this->guard->resolved()[$field] ?? null;
    }

    /**
     * Whether this draft, as it stands, says nothing about the value it describes — every keyword an
     * annotation and no property written. What a producer reads when its claim is about the OUTCOME
     * rather than its own write; an unclassifiable keyword counts as saying something.
     */
    public function saysNothingAboutTheInstance(): bool
    {
        if ($this->properties !== []) {
            return false;
        }

        foreach (array_keys($this->guard->resolved()) as $keyword) {
            if (! SchemaKeywords::saysNothingAboutTheInstance((string) $keyword)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a contribution outranks every keyword written here and in every nested property, so it
     * speaks over the schema as a whole — the nested half of {@see ResponseDraft::isSupersededBy()}.
     *
     * @internal Core-only; the retraction paths ask this, extensions patch keywords.
     */
    public function isSupersededBy(Contribution $by): bool
    {
        if (! $this->guard->outranksAll($by)) {
            return false;
        }

        foreach ($this->properties as $property) {
            if (! $property->isSupersededBy($by)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @internal Not part of the frozen extension-author surface — it hands back the (also
     * `@internal`) {@see PatchGuard}. Extensions read winning state via {@see producerFor()} /
     * {@see resolvedField()}.
     */
    public function guard(): PatchGuard
    {
        return $this->guard;
    }

    /**
     * @internal Not part of the frozen extension-author surface — it hands back the (also
     * `@internal`) {@see SchemaObject} document model. Extensions hand drafts back to the pipeline,
     * which freezes them.
     */
    public function freeze(): SchemaObject
    {
        $data = $this->guard->resolved();

        $description = $this->descriptionNotes->joinedTo(
            is_string($data['description'] ?? null) ? $data['description'] : null,
            $this->guard->contributions()['description']['by'] ?? null,
        );
        if ($description !== null) {
            $data['description'] = $description;
        }

        $requirements = $this->requirements();
        $required = array_column($requirements, 0);
        $also = [];

        if ($required === []) {
            unset($data['required']);
        } else {
            $data['required'] = $required;
            // Attributed to the highest layer that put a member on the list: the guard holds no
            // winning write for a keyword assembled here.
            $also['required'] = array_reduce(
                $requirements,
                static fn (?Contribution $best, array $each): ?Contribution => self::higher($best, $each[1]),
            );
        }

        if ($this->properties !== []) {
            $properties = [];
            foreach ($this->properties as $name => $draft) {
                $properties[$name] = $draft->freeze()->toArray();
            }
            $data['properties'] = $properties;
        }

        $joined = $this->joined();
        if ($joined !== null && ! JsonValue::same($joined->schema, $data)) {
            $data = $joined->schema;
            // Whoever wrote either body wrote what is published for both.
            $also = array_fill_keys(array_keys($data), [...array_column($this->answered?->contributions() ?? [], 'by'), ...array_column($this->thrown, 'by')]);
        }

        if ($this->removed !== []) {
            $data = self::withoutProperties($data, $this->removed);
        }

        $except = array_values(array_diff($this->guard->fields(), array_map(strval(...), array_keys($data))));
        $except[] = 'required';

        $docuccino = new NodeExtension(
            id: $this->id,
            provenance: $this->guard->provenance(array_filter($also) + $this->descriptionNotes->provenance(), $except),
            mock: $this->mock,
            rest: $this->facts === [] ? [] : ['facts' => $this->facts],
        );

        if (! $docuccino->isEmpty()) {
            $data['x-docuccino'] = $docuccino->toArray();
        }

        return new SchemaObject($data);
    }

    /**
     * `$data` with every subtracted member gone from `properties`, the keyword dropped once it is empty.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $removed
     * @return array<string, mixed>
     */
    private static function withoutProperties(array $data, array $removed): array
    {
        $properties = $data['properties'] ?? null;
        if (! is_array($properties)) {
            return $data;
        }

        foreach ($removed as $name) {
            unset($properties[$name]);
        }

        $data['properties'] = $properties;
        if ($properties === []) {
            unset($data['properties']);
        }

        return $data;
    }

    /**
     * The ONE reading of this schema's `required` list: the keyword written whole, patched by the
     * per-member statements ({@see stateMemberRequired()}), minus what a subtraction took off. Per member
     * because the contested unit is the member — the guard arbitrates a FIELD, so a merged list would
     * shadow a lower layer's whole (docs/design/defect-classes.md §"A second reading, narrower than the
     * write it answers for"). Names are cast: PHP normalises the key `"2024"` to an int.
     *
     * @return list<array{0: string, 1: Contribution}>
     */
    private function requirements(): array
    {
        /** @var array<string, int> $at */
        $at = [];
        /** @var array<int, array{0: string, 1: Contribution}> $named */
        $named = [];

        $keyword = $this->guard->contributions()['required'] ?? null;
        if ($keyword !== null && is_array($keyword['value'])) {
            foreach ($keyword['value'] as $each) {
                if (! is_string($each) && ! is_int($each)) {
                    continue;
                }

                $member = (string) $each;
                if (! isset($at[$member])) {
                    $at[$member] = count($named);
                    $named[count($named)] = [$member, $keyword['by']];
                }
            }
        }

        foreach ($this->requiredMembers->contributions() as $key => $write) {
            $member = (string) $key;
            $position = $at[$member] ?? null;

            if ($write['value'] !== true) {
                if ($position !== null) {
                    unset($named[$position], $at[$member]);
                }

                continue;
            }

            // A member already listed keeps its position: restating it must not reorder the list.
            $at[$member] ??= count($named);
            $named[$at[$member]] = [$member, $write['by']];
        }

        return array_values(array_filter(
            $named,
            fn (array $each): bool => ! in_array($each[0], $this->removed, true),
        ));
    }

    /**
     * The highest-ranking contribution behind this schema requiring a member, at any depth, or null.
     * A deepObject container's own requiredness is derived from it ({@see ParameterDraft::freeze()}).
     *
     * @internal Core-only.
     */
    public function memberRequirement(): ?Contribution
    {
        $best = null;

        foreach ($this->requirements() as [, $by]) {
            $best = self::higher($best, $by);
        }

        foreach ($this->properties as $name => $property) {
            if (in_array((string) $name, $this->removed, true)) {
                continue;
            }

            $best = self::higher($best, $property->memberRequirement());
        }

        // A `properties` map written whole, which freeze() publishes only where no draft does.
        $resolved = $this->resolvedField('properties');
        if ($this->properties === [] && is_array($resolved) && self::mapRequiresAMember($resolved, $this->removed)) {
            $best = self::higher($best, $this->guard->contributions()['properties']['by'] ?? null);
        }

        return $best;
    }

    /**
     * Whether a `properties` map written as a keyword requires a member of its own, at any depth.
     *
     * @param  array<array-key, mixed>  $properties
     * @param  list<string>  $removed
     */
    private static function mapRequiresAMember(array $properties, array $removed): bool
    {
        foreach ($properties as $name => $schema) {
            if (! is_array($schema) || in_array((string) $name, $removed, true)) {
                continue;
            }

            $required = $schema['required'] ?? null;
            if (is_array($required) && $required !== []) {
                return true;
            }

            $nested = $schema['properties'] ?? null;
            if (is_array($nested) && self::mapRequiresAMember($nested, [])) {
                return true;
            }
        }

        return false;
    }

    private static function higher(?Contribution $incumbent, ?Contribution $candidate): ?Contribution
    {
        if ($incumbent === null || $candidate === null) {
            return $incumbent ?? $candidate;
        }

        return $candidate->outranks($incumbent) ? $candidate : $incumbent;
    }
}
