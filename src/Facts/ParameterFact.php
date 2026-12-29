<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Patch\Contribution;
use LogicException;

/**
 * One parameter an operation takes, as whoever found it states it: the `parameter` fact of
 * docs/design/multi-language.md §4. It says nothing in PHP's or JSON Schema's words, because every
 * language's adapter has to be able to send one.
 *
 * @internal
 */
final readonly class ParameterFact implements Fact
{
    public const string KIND = 'parameter';

    /**
     * @param  'query'  $in
     * @param  'string'|'int'  $scalar
     * @param  list<string>  $notes  sentences that hold under any description, so they outlive one written over this
     * @param  int|null  $default  the value a request that sends none gets. This and the bounds are for an `int`
     *                             alone, and null leaves each unstated
     */
    public function __construct(
        public string $in,
        public string $name,
        public string $scalar,
        public bool $required,
        public Contribution $by,
        public ?string $description = null,
        public array $notes = [],
        public ?int $default = null,
        public ?int $minimum = null,
        public ?int $maximum = null,
    ) {
        // {@see ParameterFactReader} reads neither for any other type, so a fact stating one could be
        // published but never read back.
        if ($scalar !== 'int' && ($default ?? $minimum ?? $maximum) !== null) {
            throw new LogicException('A parameter fact can only state a default or a bound for an int.');
        }
    }

    public function applyTo(OperationDraft $operation): void
    {
        $parameter = $operation->parameter($this->in, $this->name);
        $parameter->setRequired($this->required, $this->by);
        $parameter->setDescription($this->description, $this->by);

        foreach ($this->notes as $note) {
            $parameter->declareDescriptionNote($note, $this->by, inOwnDescription: str_contains($this->description ?? '', $note));
        }

        $schema = $parameter->schema();
        $schema->set('type', match ($this->scalar) {
            'string' => 'string',
            'int' => 'integer',
        }, $this->by);
        $schema->set('default', $this->default, $this->by);
        $schema->set('minimum', $this->minimum, $this->by);
        $schema->set('maximum', $this->maximum, $this->by);
    }

    public function toArray(): array
    {
        $constraints = array_map(static fn (string $note): array => ['is' => 'note', 'note' => $note], $this->notes);
        foreach (['minimum' => $this->minimum, 'maximum' => $this->maximum] as $is => $value) {
            if ($value !== null) {
                $constraints[] = ['is' => $is, 'value' => $value];
            }
        }

        return [
            'fact' => self::KIND,
            'affects' => $this->in,
            'producer' => $this->by->producer,
            'layer' => $this->by->layer->label(),
            ...($this->by->specificity === 0 ? [] : ['specificity' => $this->by->specificity]),
            ...($this->by->confidence === null ? [] : ['confidence' => $this->by->confidence]),
            'name' => $this->name,
            'type' => ['kind' => 'scalar', 'scalar' => $this->scalar],
            'presence' => $this->required ? 'required' : 'optional',
            ...($this->description === null ? [] : ['description' => $this->description]),
            ...($this->default === null ? [] : ['default' => $this->default]),
            ...($constraints === [] ? [] : ['constraints' => $constraints]),
            ...($this->by->source === null ? [] : ['source' => $this->by->source->toArray()]),
        ];
    }
}
