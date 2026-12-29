<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Draft\ParameterDraft;
use Docuccino\Core\Draft\SchemaDraft;
use Docuccino\Core\Draft\SchemaKeywords;
use Docuccino\Core\Extensions\Validation\DeepObjectMembers;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Patch\Layer;
use Docuccino\Core\Patch\Remove;

/**
 * What is known of one parameter, or part of it: the `parameter` fact of docs/design/multi-language.md §4. A part
 * left null is not stated. At the attribute layer the type is the whole type, and elsewhere it adds to what is there.
 *
 * @internal
 */
final readonly class ParameterFact implements TypedFact
{
    public const string KIND = 'parameter';

    /**
     * @param  'path'|'query'|'header'|'cookie'  $in
     * @param  array<string, mixed>|null  $schema  the type and what limits it; `[]` says that anything is accepted
     * @param  list<string>  $notes  sentences that hold under any description, so they outlive one written over this
     * @param  mixed  $default  the value a request that sends none gets
     * @param  string|null  $format  one stated apart from the type, which may have its own
     * @param  list<string>  $paraphrased  notes the description says already, in other words
     * @param  bool  $bracketed  whether each key of a map or an object is sent as `name[key]=value`
     * @param  array{key?: string, scopedTo?: string, withTrashed?: true}|null  $binding  how the record a path names is found
     * @param  bool  $defaultUnchecked  whether the server uses its default without holding it to the limits of the type
     */
    public function __construct(
        public string $in,
        public string $name,
        public ?array $schema,
        public ?bool $required,
        public Contribution $by,
        public ?string $description = null,
        public array $notes = [],
        public mixed $default = null,
        public ?string $format = null,
        public mixed $example = null,
        public array $paraphrased = [],
        public bool $bracketed = false,
        public ?array $binding = null,
        public bool $defaultUnchecked = false,
    ) {}

    public function schema(): ?array
    {
        return $this->schema;
    }

    public function withSchema(array $schema): static
    {
        return new self($this->in, $this->name, $schema, $this->required, $this->by, $this->description, $this->notes, $this->default, $this->format, $this->example, $this->paraphrased, $this->bracketed, $this->binding, $this->defaultUnchecked);
    }

    public function applyTo(OperationDraft $operation): void
    {
        if ($this->isDeclared() && $this->in === 'query') {
            $members = new DeepObjectMembers($operation);
            $member = $members->schemaFor($this->name);
            if ($member !== null) {
                $this->applyToMember($member);
                $members->stateRequired($this->name, $this->required);
                $members->flush($this->by);

                return;
            }
        }

        // The order fields are first written in is the order the trail lists what they overrode.
        $parameter = $operation->parameter($this->in, $this->name);
        $parameter->setRequired($this->required, $this->by);
        $parameter->setDescription($this->description, $this->by);
        $this->addNotes($parameter);
        if ($this->bracketed) {
            $parameter->set('style', 'deepObject', $this->by);
            $parameter->set('explode', true, $this->by);
        }
        $parameter->set('example', $this->example, $this->by);
        if ($this->binding !== null) {
            $parameter->setDocuccinoFact('routeBinding', $this->binding);
        }
        if ($this->defaultUnchecked && is_int($this->default)) {
            $parameter->declareUncheckedDefault($this->default);
        }

        $schema = $parameter->schema();
        if ($this->isDeclared()) {
            $this->declareType($schema);
            $schema->set('format', $this->format, $this->by);
            $schema->set('default', $this->default, $this->by);
        } else {
            $this->addType($schema);
            $schema->set('format', $this->format, $this->by);
        }
    }

    /** What an author says of `filter[status]`, on the schema that is all there is of it. */
    private function applyToMember(SchemaDraft $member): void
    {
        $this->declareType($member);
        $member->set('format', $this->format, $this->by);
        $member->set('description', $this->description, $this->by);
        $this->addNotes($member);
        $member->set('default', $this->default, $this->by);
        $member->set('example', $this->example, $this->by);
    }

    private function isDeclared(): bool
    {
        return $this->by->layer === Layer::Attribute;
    }

    private function declareType(SchemaDraft $schema): void
    {
        if ($this->schema !== []) {
            $schema->declareShape($this->schema ?? [], $this->by);

            return;
        }

        // Anything is accepted, and a limit found by somebody else would still refuse some of it.
        foreach ($schema->guard()->fields() as $keyword) {
            if (! SchemaKeywords::saysNothingAboutTheInstance($keyword)) {
                $schema->set($keyword, Remove::value(), $this->by);
            }
        }
    }

    /** The type, then the default, then what limits it. */
    private function addType(SchemaDraft $schema): void
    {
        $default = $this->default;
        foreach ($this->schema ?? [] as $keyword => $value) {
            if (FactType::isConstraint($keyword)) {
                $schema->set('default', $default, $this->by);
                $default = null;
            }
            $schema->set($keyword, $value, $this->by);
        }
        $schema->set('default', $default, $this->by);
    }

    private function addNotes(ParameterDraft|SchemaDraft $to): void
    {
        foreach ($this->notes as $note) {
            $to->declareDescriptionNote($note, $this->by, inOwnDescription: str_contains($this->description ?? '', $note));
        }
        foreach ($this->paraphrased as $note) {
            $to->declareDescriptionNote($note, $this->by, inOwnDescription: true);
        }
    }

    public function toArray(): array
    {
        ['constraints' => $limits] = $type = $this->schema === null ? ['constraints' => []] : FactType::toArray($this->schema);
        $constraints = [
            ...array_map(static fn (string $note): array => ['is' => 'note', 'note' => $note], $this->notes),
            ...array_map(static fn (string $note): array => ['is' => 'note', 'note' => $note, 'inDescription' => true], $this->paraphrased),
            ...$limits,
            ...($this->format === null ? [] : [['is' => 'format', 'value' => $this->format]]),
        ];

        return [
            ...FactReader::envelope(self::KIND, $this->in, $this->by),
            'name' => $this->name,
            ...array_diff_key($type, ['constraints' => true]),
            ...($this->required === null ? [] : ['presence' => $this->required ? 'required' : 'optional']),
            ...($this->description === null ? [] : ['description' => $this->description]),
            ...($this->default === null ? [] : ['default' => $this->default]),
            ...($this->defaultUnchecked ? ['defaultUnchecked' => true] : []),
            ...($this->example === null ? [] : ['examples' => [$this->example]]),
            ...($this->bracketed ? ['keys' => 'brackets'] : []),
            ...($this->binding === null ? [] : ['binding' => $this->binding]),
            ...($constraints === [] ? [] : ['constraints' => $constraints]),
        ];
    }
}
