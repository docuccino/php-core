<?php

declare(strict_types=1);

namespace Docuccino\Core\Versioning;

/**
 * One thing a change did to the API, in its author's own words: an `edit` of docs/design/multi-language.md. Nothing
 * here is checked, or even trimmed; {@see VerbOrder} does that.
 *
 * @internal
 */
final readonly class VersionEdit
{
    public const string RESPONSE_FIELD_MADE_REQUIRED = 'responseField.madeRequired';

    public const string RESPONSE_FIELD_MADE_OPTIONAL = 'responseField.madeOptional';

    public const string RESPONSE_FIELD_REMOVED = 'responseField.removed';

    public const string RESPONSE_FIELD_RENAMED = 'responseField.renamed';

    public const string REQUEST_FIELD_MADE_OPTIONAL = 'requestField.madeOptional';

    public const string REQUEST_FIELD_RENAMED = 'requestField.renamed';

    public const string ENUM_VALUE_ADDED = 'enumValue.added';

    public const string ENUM_VALUE_REMOVED = 'enumValue.removed';

    public const string PARAMETER_RENAMED = 'parameter.renamed';

    public const string OPERATION_ADDED = 'operation.added';

    /** Kind => what it has to say, and what it may. */
    public const array KINDS = [
        self::RESPONSE_FIELD_MADE_REQUIRED => [['schema', 'field'], ['schemaId']],
        self::RESPONSE_FIELD_MADE_OPTIONAL => [['schema', 'field'], ['schemaId']],
        self::RESPONSE_FIELD_REMOVED => [['schema', 'field'], ['schemaId', 'type', 'typeId', 'required', 'description']],
        self::RESPONSE_FIELD_RENAMED => [['schema', 'from', 'to'], ['schemaId']],
        self::REQUEST_FIELD_MADE_OPTIONAL => [['schema', 'field'], ['schemaId']],
        self::REQUEST_FIELD_RENAMED => [['schema', 'from', 'to'], ['schemaId']],
        self::ENUM_VALUE_ADDED => [['schema', 'value'], ['schemaId']],
        self::ENUM_VALUE_REMOVED => [['schema', 'value'], ['schemaId', 'name', 'description']],
        self::PARAMETER_RENAMED => [['in', 'from', 'to'], []],
        self::OPERATION_ADDED => [['operation'], []],
    ];

    /**
     * @param  key-of<self::KINDS>  $edit
     * @param  string|null  $schemaId  the identity `schema` pins for itself, where it is not its name
     * @param  string|null  $typeId  the same of a class `type` names
     */
    public function __construct(
        public string $edit,
        public string $schema = '',
        public string $field = '',
        public string $from = '',
        public string $to = '',
        public string $in = '',
        public string|int $value = '',
        public string $type = '',
        public bool $required = false,
        public string $name = '',
        public string $description = '',
        public string $operation = '',
        public ?string $schemaId = null,
        public ?string $typeId = null,
    ) {}

    /** The same edit with what the classes it names pin. */
    public function identifiedBy(?string $schemaId, ?string $typeId): self
    {
        return new self($this->edit, $this->schema, $this->field, $this->from, $this->to, $this->in, $this->value, $this->type, $this->required, $this->name, $this->description, $this->operation, $schemaId, $typeId);
    }

    /** @return array<string, string|int|bool> what it has to say, and of the rest what it does say */
    public function toArray(): array
    {
        [$required, $optional] = self::KINDS[$this->edit];
        $said = ['edit' => $this->edit];
        foreach ($required as $member) {
            $said[$member] = $this->{$member};
        }
        foreach ($optional as $member) {
            if (! in_array($this->{$member}, [null, '', false], true)) {
                $said[$member] = $this->{$member};
            }
        }

        return $said;
    }
}
