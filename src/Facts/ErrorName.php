<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Draft\ResponseDraft;

/**
 * What an error asks to be called where its body is shared ({@see ResponseDraft::claimComponentName()}).
 *
 * @internal
 */
final readonly class ErrorName
{
    /**
     * @param  bool  $isStatusDefault  whether it only says the status, and nobody chose it
     * @param  bool  $namesResponse  whether it speaks for every media type the status answers in
     * @param  string|null  $description  what the error is
     */
    public function __construct(
        public string $name,
        public bool $isStatusDefault = false,
        public bool $namesResponse = false,
        public ?string $description = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'component' => $this->name,
            ...($this->isStatusDefault ? ['componentChosen' => false] : []),
            ...($this->namesResponse ? ['componentCovers' => 'response'] : []),
            ...($this->description === null ? [] : ['componentDescription' => $this->description]),
        ];
    }
}
