<?php

declare(strict_types=1);

namespace Docuccino\Core\Draft;

use Docuccino\Core\Document\NodeExtension;
use Docuccino\Core\Document\Parameter;
use Docuccino\Core\Facts\FactLog;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Patch\PatchGuard;
use Docuccino\Core\Patch\PatchResult;
use Docuccino\Core\Support\Hydrate;

/**
 * A mutable OAS parameter builder, keyed in its parent operation by `(in, name)`. `in` and
 * `name` are fixed at construction (they form the identity); every other field is guarded.
 */
final class ParameterDraft
{
    private readonly PatchGuard $guard;

    private readonly SchemaDraft $schema;

    private readonly DescriptionNotes $descriptionNotes;

    /**
     * Additive semantic facts an integration records under this parameter's `x-docuccino.facts`.
     * Facts stay stable whatever the representation, and nothing contests them, so they skip the
     * guard.
     *
     * @var array<string, mixed>
     */
    private array $facts = [];

    /**
     * The named Example Objects an author declared ({@see declareExamples()}), name-sorted so adding
     * one never moves another.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $declaredExamples = [];

    /** @var list<int> */
    private array $uncheckedDefaults = [];

    private ?string $id = null;

    /**
     * @internal An extension is given one by the draft it is part of.
     *
     * @param  FactLog|null  $log  where it is, if what is written to it is kept
     */
    public function __construct(
        public readonly string $in,
        public readonly string $name,
        private readonly ?FactLog $log = null,
    ) {
        $this->guard = new PatchGuard($log);
        $this->schema = new SchemaDraft($log?->at('schema'));
        $this->descriptionNotes = new DescriptionNotes;
    }

    public function setDescription(?string $value, Contribution $by): PatchResult
    {
        return $this->guard->apply('description', $value, $by);
    }

    /**
     * Add a sentence beneath whatever description wins, such as how a bound segment resolves, rather than
     * contesting the description itself ({@see DescriptionNotes}). `$inOwnDescription` where the
     * description `$by` writes already states it.
     */
    public function declareDescriptionNote(string $note, Contribution $by, bool $inOwnDescription = false): void
    {
        $this->log?->at('description')->wrote($note, $by, isNote: true, inDescription: $inOwnDescription);
        $this->descriptionNotes->declare($note, $by, $inOwnDescription);
    }

    public function setRequired(?bool $value, Contribution $by): PatchResult
    {
        return $this->guard->apply('required', $value, $by);
    }

    public function setDeprecated(?bool $value, Contribution $by): PatchResult
    {
        return $this->guard->apply('deprecated', $value, $by);
    }

    public function set(string $field, mixed $value, Contribution $by): PatchResult
    {
        return $this->guard->apply($field, $value, $by);
    }

    public function schema(): SchemaDraft
    {
        return $this->schema;
    }

    /**
     * Attach named Example Objects to this parameter. Additive rather than guarded — nothing contests
     * an example — and OAS makes `example` and `examples` mutually exclusive, so a declared map
     * replaces the singular `example` a parameter attribute wrote.
     *
     * @param  array<string, array<string, mixed>>  $named
     */
    public function declareExamples(array $named): void
    {
        foreach ($this->log === null ? [] : $named as $name => $example) {
            $this->log?->at('examples', (string) $name)->wrote($example);
        }
        $merged = $this->declaredExamples + $named;
        ksort($merged);
        $this->declaredExamples = $merged;
    }

    /** Record an additive `x-docuccino` semantic fact on this parameter (e.g. a route-binding note). */
    public function setDocuccinoFact(string $key, mixed $value): void
    {
        $this->log?->at('x-docuccino', 'facts', $key)->wrote($value);
        $this->facts[$key] = $value;
    }

    /**
     * Say that the server uses this default without holding it to the limits of the type, so whoever knows the
     * last of those limits has to.
     *
     * @internal Stated by a fact, whose shape is still a draft.
     */
    public function declareUncheckedDefault(int $default): void
    {
        $this->uncheckedDefaults[] = $default;
    }

    /**
     * @internal
     *
     * @return list<int> every one declared, in order
     */
    public function uncheckedDefaults(): array
    {
        return $this->uncheckedDefaults;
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
     * @internal Not part of the frozen extension-author surface — it hands back the (also
     * `@internal`) {@see PatchGuard}. Extensions read winning state via {@see producerFor()} /
     * {@see resolvedField()}.
     */
    public function guard(): PatchGuard
    {
        return $this->guard;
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
     * The `in:name` collection key ({@see Parameter::keyFor()}); {@see OperationDraft} calls through here.
     */
    public static function keyFor(string $in, string $name): string
    {
        return Parameter::keyFor($in, $name);
    }

    public function key(): string
    {
        return self::keyFor($this->in, $this->name);
    }

    /**
     * @internal Not part of the frozen extension-author surface — it hands back the (also
     * `@internal`) {@see Parameter} document model. Extensions hand drafts back to the pipeline,
     * which freezes them.
     */
    public function freeze(): Parameter
    {
        $resolved = $this->guard->resolved();

        $description = $this->descriptionNotes->joinedTo(
            Hydrate::stringOrNull($resolved['description'] ?? null),
            $this->guard->contributions()['description']['by'] ?? null,
        );
        $required = Hydrate::boolOrNull($resolved['required'] ?? null);
        $deprecated = Hydrate::boolOrNull($resolved['deprecated'] ?? null);

        unset($resolved['description'], $resolved['required'], $resolved['deprecated']);

        if ($this->declaredExamples !== []) {
            unset($resolved['example']);
            $resolved['examples'] = $this->declaredExamples;
        }

        // OAS 3.x: a parameter states `schema` or `content`. An untouched schema draft still freezes to
        // the explicit unconstrained {} — dropping the member would make the document invalid, not vague.
        // Only a parameter stating its shape elsewhere ($ref/content) legitimately carries no schema.
        $schema = $this->schema->freeze();

        // A deepObject container whose schema requires a member — at any depth — is itself required:
        // the member has no parameter of its own under that representation, so an optional container
        // would tell a consumer that a request omitting a value the server demands is valid. The
        // derivation carries the authority of whoever stated the requirement rather than outranking
        // everyone, so a `required: false` stated strictly above it still stands.
        $requirement = $this->schema->memberRequirement();
        $stated = $this->guard->contributions()['required']['by'] ?? null;
        $derived = [];

        if ($requirement !== null && ($resolved['style'] ?? null) === 'deepObject'
            && ! ($stated !== null && $stated->outranks($requirement))) {
            $required = true;
            // Provenance names whoever required the member, not the producer just replaced.
            $derived['required'] = $requirement;
        }

        $statesShapeElsewhere = isset($resolved['content']) || isset($resolved['$ref']);
        $schemaOrNull = $schema->toArray() === [] && $statesShapeElsewhere ? null : $schema;

        $docuccino = new NodeExtension(
            id: $this->id,
            provenance: $this->guard->provenance($derived + $this->descriptionNotes->provenance(), array_keys($derived)),
            rest: $this->facts === [] ? [] : ['facts' => $this->facts],
        );

        return new Parameter(
            name: $this->name,
            in: $this->in,
            description: $description,
            required: $required,
            deprecated: $deprecated,
            schema: $schemaOrNull,
            docuccino: $docuccino->isEmpty() ? null : $docuccino,
            rest: $resolved,
        );
    }
}
