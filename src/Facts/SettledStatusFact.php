<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Patch\Contribution;

/**
 * Somebody named the status that a key of the document only stood in for, so what was found under that key was
 * about the one named ({@see OperationDraft::supersedeStatusRange()}). A null status is one taken away since.
 *
 * @internal
 */
final readonly class SettledStatusFact implements Fact
{
    public const string KIND = 'response.settled';

    /** @param  string  $standIn  {@see OperationDraft::REDIRECT_RANGE} or {@see OperationDraft::UNREAD_STATUS} */
    public function __construct(
        public string $standIn,
        public ?string $status,
        public Contribution $by,
    ) {}

    public function applyTo(OperationDraft $operation): void
    {
        $operation->settle($this->standIn, $this->status, $this->by);
    }

    public function toArray(): array
    {
        return [
            ...FactReader::envelope(self::KIND, $this->status === null ? 'response' : 'response:'.$this->status, $this->by),
            'standIn' => $this->standIn,
            ...($this->status === null ? [] : ['status' => (int) $this->status]),
        ];
    }
}
