<?php

declare(strict_types=1);

namespace Docuccino\Core\Packs;

/**
 * What became of one pack that read clean: applied, or skipped and why.
 *
 * @internal
 */
final readonly class PackStatus
{
    public function __construct(
        public string $name,
        public string $label,
        public ?string $skipped = null,
    ) {}
}
