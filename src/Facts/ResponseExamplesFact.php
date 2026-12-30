<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Draft\ResponseDraft;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Patch\Layer;

/**
 * Bodies an operation sends at one status in one media type. At the attribute layer an author declares them, and
 * elsewhere they illustrate, stepping aside for one that is declared. They are published only beside a body.
 *
 * @internal
 */
final readonly class ResponseExamplesFact implements Fact
{
    public const string KIND = 'response.examples';

    /**
     * @param  array{example?: mixed}  $unnamed  one with no name, which may be null
     * @param  list<string>  $filled  its members made up from their type rather than read ({@see ResponseDraft::setExample()})
     * @param  array<string, array<string, mixed>>  $named  each an Example Object by its name
     */
    public function __construct(
        public string $status,
        public string $mediaType,
        public Contribution $by,
        public array $unnamed = [],
        public array $filled = [],
        public array $named = [],
    ) {}

    public function applyTo(OperationDraft $operation): void
    {
        $response = $operation->response($this->status);
        if ($this->by->layer === Layer::Attribute) {
            $response->declareExamples($this->mediaType, $this->named);
            if (array_key_exists('example', $this->unnamed)) {
                $response->declareExample($this->mediaType, $this->unnamed['example']);
            }

            return;
        }

        if (array_key_exists('example', $this->unnamed)) {
            $response->setExample($this->mediaType, $this->unnamed['example'], $this->filled);
        }
        $response->illustrateExamples($this->mediaType, $this->named);
    }

    public function toArray(): array
    {
        return [
            ...FactReader::envelope(self::KIND, 'response:'.$this->status, $this->by),
            'status' => ctype_digit($this->status) ? (int) $this->status : $this->status,
            'mediaType' => $this->mediaType,
            ...$this->unnamed,
            ...($this->filled === [] ? [] : ['filled' => $this->filled]),
            ...($this->named === [] ? [] : ['examples' => (object) $this->named]),
        ];
    }
}
