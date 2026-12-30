<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Draft\ParameterDraft;
use Docuccino\Core\Draft\SchemaDraft;
use Docuccino\Core\Draft\SchemaKeywords;
use Docuccino\Core\Draft\SchemaNotes;
use Docuccino\Core\Extensions\Schema\EnumDecoration;
use Docuccino\Core\Extensions\Validation\DeepObjectMembers;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Patch\Layer;
use Docuccino\Core\Patch\Remove;
use Docuccino\Core\Support\Arr;
use stdClass;

/**
 * What is known of one parameter, or part of it: the `parameter` fact of docs/design/multi-language.md §4. A part
 * left null is not stated. At the attribute layer the type is the whole type, and elsewhere it adds to what is there.
 *
 * @internal
 */
final readonly class ParameterFact implements TypedFact
{
    public const string KIND = 'parameter';

    /** What may be a header's name, which is a token of RFC 9110. */
    private const string TOKEN = '/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/';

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
     * @param  bool  $commaSeparated  whether the values of a list are sent as one, with a `,` between them
     * @param  string|null  $memberOf  the query parameter this is one key of, sent as `memberOf[name]=value`
     * @param  bool  $keyOptional  whether `memberOf=value` says the same, with the key left out
     * @param  bool  $group  whether this only names what others are a key of, and is sent only as them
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
        public bool $commaSeparated = false,
        public ?string $memberOf = null,
        public bool $keyOptional = false,
        public bool $group = false,
    ) {}

    /**
     * One whose schema holds all that is known of it, the description and the notes too, as validation rules leave it.
     *
     * @param  'path'|'query'|'header'|'cookie'  $in
     * @param  array<array-key, mixed>  $schema
     */
    public static function ofSchema(string $in, string $name, array $schema, bool $required, Contribution $by): self
    {
        [$schema, $note] = SchemaNotes::take($schema);
        $description = is_string($schema['description'] ?? null) ? $schema['description'] : null;
        unset($schema['description']);

        return new self($in, $name, $schema, $required, $by, $description, $note === null ? [] : [$note], bracketed: $in === 'query' && self::hasKeys($schema));
    }

    /**
     * Whether what a schema describes is sent a part at a time, each with its key in brackets.
     *
     * @param  array<string, mixed>  $schema
     */
    private static function hasKeys(array $schema): bool
    {
        $types = (array) ($schema['type'] ?? []);

        return isset($schema['properties']) || isset($schema['items']) || in_array('object', $types, true) || in_array('array', $types, true);
    }

    /** Whether a request can send one of this name. An author may declare another, which only a document can say. */
    public static function canBeNamed(string $in, string $name): bool
    {
        return preg_match($in === 'header' ? self::TOKEN : ValueReader::TEXT, $name) === 1;
    }

    /** One key of a query parameter, as a request sends it. */
    public static function memberName(string $of, string $name): string
    {
        return "{$of}[{$name}]";
    }

    /** What it is called as a parameter of its own. */
    public function parameterName(): string
    {
        return match (true) {
            $this->memberOf === null => $this->name,
            $this->keyOptional => $this->memberOf,
            default => self::memberName($this->memberOf, $this->name),
        };
    }

    public function schemas(): array
    {
        return $this->schema === null ? [] : ['' => $this->schema];
    }

    public function withSchemas(array $schemas): static
    {
        return new self($this->in, $this->name, $schemas[''] ?? $this->schema, $this->required, $this->by, $this->description, $this->notes, $this->default, $this->format, $this->example, $this->paraphrased, $this->bracketed, $this->binding, $this->defaultUnchecked, $this->commaSeparated, $this->memberOf, $this->keyOptional, $this->group);
    }

    public function applyTo(OperationDraft $operation): void
    {
        $representation = $operation->representation();
        $schema = $this->group ? ['type' => 'object'] : $this->schema;
        // An author's own list stays as they wrote it.
        $named = $schema === null ? null : EnumDecoration::named($schema, $representation->enumNaming, derive: ! $this->isDeclared());

        if ($this->memberOf !== null && $representation->filtersDeepObject()) {
            $this->addMember($operation->parameter($this->in, $this->memberOf), $named);

            return;
        }
        // With each key a parameter of its own, there is nothing to publish of what they share.
        if ($this->group && ! $representation->filtersDeepObject()) {
            return;
        }

        $name = $this->parameterName();
        if ($this->in === 'query' && $this->memberOf === null) {
            $members = new DeepObjectMembers($operation);
            $member = $members->schemaFor($name);
            if ($member !== null) {
                if ($this->isDeclared()) {
                    $this->declareMember($member, $named);
                } else {
                    $this->addToMember($member, $named);
                }
                $members->stateRequired($name, $this->memberRequired());
                $members->flush($this->by);

                return;
            }
        }

        // The order fields are first written in is the order the trail lists what they overrode.
        $parameter = $operation->parameter($this->in, $name);
        $parameter->setRequired($this->required, $this->by);
        $parameter->setDescription($this->description, $this->by);
        $this->addNotes($parameter);
        if ($this->bracketed || $this->group) {
            $parameter->set('style', 'deepObject', $this->by);
            $parameter->set('explode', true, $this->by);
        }
        if ($this->commaSeparated) {
            $parameter->set('style', 'form', $this->by);
            $parameter->set('explode', false, $this->by);
        }
        $schema = $parameter->schema();
        // An example of a type somebody nearer replaced is no example of the parameter.
        $under = $schema->under(['example' => $this->example], $this->by);
        $parameter->set('example', $under === null ? $this->example : $under['left']['example'] ?? null, $this->by);
        if ($this->binding !== null) {
            $parameter->setDocuccinoFact('routeBinding', $this->binding);
        }
        if ($this->defaultUnchecked && is_int($this->default)) {
            $parameter->declareUncheckedDefault($this->default);
        }

        if ($this->isDeclared()) {
            $this->declareType($schema, $named, ['format' => $this->format, 'default' => $this->default]);
        } else {
            $this->addType($schema, $named);
            $schema->set('format', $this->format, $this->by);
        }
    }

    /**
     * What is found of one key of an object, on the schema that is all there is of it. Nothing there says how its
     * values are separated.
     *
     * @param  array<string, mixed>|null  $type
     */
    private function addMember(ParameterDraft $object, ?array $type): void
    {
        $object->set('style', 'deepObject', $this->by);
        $object->set('explode', true, $this->by);
        $object->schema()->set('type', 'object', $this->by);
        $required = $this->memberRequired();
        if ($required !== null) {
            $object->schema()->stateMemberRequired($this->name, $required, $this->by);
        }

        $this->addToMember($object->schema()->property($this->name), $type);
    }

    /** A key is optional until something says otherwise, so finding that it is takes nothing from what does. */
    private function memberRequired(): ?bool
    {
        return $this->required === false && ! $this->isDeclared() ? null : $this->required;
    }

    /** @param  array<string, mixed>|null  $type */
    private function addToMember(SchemaDraft $member, ?array $type): void
    {
        foreach (self::withoutHints($type ?? [], $member) as $keyword => $value) {
            $member->set($keyword, $value, $this->by);
        }
        $member->set('format', $this->format, $this->by);
        $member->set('description', $this->description, $this->by);
        $this->addNotes($member);
        $member->set('example', $this->example, $this->by);
        $member->set('default', $this->default, $this->by);
    }

    /**
     * What an author says of `filter[status]`, on the schema that is all there is of it.
     *
     * @param  array<string, mixed>|null  $type
     */
    private function declareMember(SchemaDraft $member, ?array $type): void
    {
        $this->declareType($member, $type, ['format' => $this->format, 'default' => $this->default, 'example' => $this->example]);
        $member->set('description', $this->description, $this->by);
        $this->addNotes($member);
    }

    private function isDeclared(): bool
    {
        return $this->by->layer === Layer::Attribute;
    }

    /**
     * @param  array<string, mixed>|null  $type
     * @param  array<string, mixed>  $beside  what is said of that type, each null where it is not said
     */
    private function declareType(SchemaDraft $schema, ?array $type, array $beside): void
    {
        $beside = array_filter($beside, static fn (mixed $value): bool => $value !== null);
        if ($type !== []) {
            $schema->declareShape(($type ?? []) + $beside, $this->by);

            return;
        }

        // Anything is accepted, and a limit found by somebody else would still refuse some of it.
        foreach ($schema->guard()->fields() as $keyword) {
            if (! SchemaKeywords::saysNothingAboutTheInstance($keyword)) {
                $schema->set($keyword, Remove::value(), $this->by);
            }
        }
        foreach ($beside as $keyword => $value) {
            $schema->set($keyword, $value, $this->by);
        }
    }

    /**
     * The type and its values, then the default, then what else limits it.
     *
     * @param  array<string, mixed>|null  $type
     */
    private function addType(SchemaDraft $schema, ?array $type): void
    {
        $default = $this->default;
        foreach (self::withoutHints($type ?? [], $schema) as $keyword => $value) {
            if ($keyword !== 'enum' && FactType::isConstraint($keyword)) {
                $schema->set('default', $default, $this->by);
                $default = null;
            }
            $schema->set($keyword, $value, $this->by);
        }
        $schema->set('default', $default, $this->by);
    }

    /**
     * The type without its `x-docuccino`, which is no keyword and so is put on the schema as it is.
     *
     * @param  array<string, mixed>  $type
     * @return array<string, mixed>
     */
    private static function withoutHints(array $type, SchemaDraft $schema): array
    {
        $hints = (array) ($type['x-docuccino'] ?? []);
        if (isset($hints['mock'])) {
            $schema->assignMock(Arr::stringKeyed((array) $hints['mock']));
        }
        foreach ((array) ($hints['facts'] ?? []) as $key => $fact) {
            $schema->setDocuccinoFact((string) $key, $fact);
        }
        unset($type['x-docuccino']);

        return $type;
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
        if (! self::canBeNamed($this->in, $this->name)) {
            // Sent as what it publishes, so whoever reads the bundle hears of it.
            return [
                ...FactReader::envelope('openapi', $this->in, $this->by),
                'target' => '/parameters/-',
                'value' => ['in' => $this->in, 'name' => $this->parameterName(), 'schema' => LiteralObjects::sent($this->schema ?? []) ?: new stdClass],
            ];
        }

        $type = $this->schema === null ? [] : FactType::toArray($this->schema);
        $constraints = [
            ...array_map(static fn (string $note): array => ['is' => 'note', 'note' => $note], $this->notes),
            ...array_map(static fn (string $note): array => ['is' => 'note', 'note' => $note, 'inDescription' => true], $this->paraphrased),
            ...($type['constraints'] ?? []),
            ...($this->format === null ? [] : [['is' => 'format', 'value' => $this->format]]),
        ];

        return [
            ...FactReader::envelope(self::KIND, $this->in, $this->by),
            'name' => $this->name,
            ...($this->memberOf === null ? [] : ['memberOf' => $this->memberOf]),
            ...($this->keyOptional ? ['keyOptional' => true] : []),
            ...($this->group ? ['group' => true] : []),
            ...array_diff_key($type, ['constraints' => true]),
            ...($this->required === null ? [] : ['presence' => $this->required ? 'required' : 'optional']),
            ...($this->description === null ? [] : ['description' => $this->description]),
            ...($this->default === null ? [] : ['default' => $this->default]),
            ...($this->defaultUnchecked ? ['defaultUnchecked' => true] : []),
            ...($this->example === null ? [] : ['examples' => [$this->example]]),
            ...($this->bracketed ? ['keys' => 'brackets'] : []),
            ...($this->commaSeparated ? ['delimiter' => ','] : []),
            ...($this->binding === null ? [] : ['binding' => $this->binding]),
            ...($constraints === [] ? [] : ['constraints' => $constraints]),
        ];
    }
}
