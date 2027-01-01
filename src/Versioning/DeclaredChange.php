<?php

declare(strict_types=1);

namespace Docuccino\Core\Versioning;

/**
 * One change as its author declared it, before {@see DeclaredVersions} reads it: what it is called, the version it
 * shipped in, what it says to a consumer, the operations it is about (none for every one) and what it did.
 *
 * @internal
 */
final readonly class DeclaredChange
{
    /**
     * @param  list<string>  $appliesTo
     * @param  list<VersionEdit>  $edits  of one kind in the order they were written
     */
    public function __construct(
        public string $name,
        public string $since,
        public string $description = '',
        public array $appliesTo = [],
        public array $edits = [],
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'since' => $this->since,
            ...($this->description === '' ? [] : ['description' => $this->description]),
            ...($this->appliesTo === [] ? [] : ['appliesTo' => $this->appliesTo]),
            'edits' => array_map(static fn (VersionEdit $edit): array => $edit->toArray(), $this->edits),
        ];
    }
}
