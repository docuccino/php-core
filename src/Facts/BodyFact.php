<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Draft\SchemaNotes;
use Docuccino\Core\Extensions\Schema\EnumDecoration;
use Docuccino\Core\Patch\Contribution;

/**
 * What a request may send in its body: the `body` fact of docs/design/multi-language.md §4. It says all there is to
 * say of the body, so the one that wins is published whole.
 *
 * @internal
 */
final readonly class BodyFact implements TypedFact
{
    public const string KIND = 'body';

    /**
     * @param  array<string, mixed>  $schema  `[]` says that anything is accepted
     * @param  non-empty-list<string>  $mediaTypes  each of them may carry it
     */
    public function __construct(
        public array $schema,
        public array $mediaTypes,
        public bool $required,
        public Contribution $by,
    ) {}

    public function schemas(): array
    {
        return ['' => $this->schema];
    }

    public function withSchemas(array $schemas): static
    {
        return new self($schemas[''] ?? $this->schema, $this->mediaTypes, $this->required, $this->by);
    }

    public function applyTo(OperationDraft $operation): void
    {
        // A closed list comes with its names or has none, and the document says only how they are spelled.
        $schema = EnumDecoration::named($this->schema, $operation->representation()->enumNaming, derive: false);
        $operation->set('requestBody', [
            ...($this->required ? ['required' => true] : []),
            'content' => array_fill_keys($this->mediaTypes, ['schema' => $schema]),
        ], $this->by);
    }

    public function toArray(): array
    {
        return [
            ...FactReader::envelope(self::KIND, 'body', $this->by),
            // The notes of a field are sent as the description they are published as.
            ...FactType::toArray(SchemaNotes::rendered($this->schema)),
            'mediaTypes' => $this->mediaTypes,
            ...($this->required ? [] : ['presence' => 'optional']),
        ];
    }
}
