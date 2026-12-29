<?php

declare(strict_types=1);

namespace Docuccino\Core\Tests\Fixtures;

use Docuccino\Attributes\Hidden;

/** Hides its only property, and one it no longer has. */
#[Hidden('secret', 'renamed_away')]
final readonly class StaleHiddenNode
{
    public function __construct(
        public string $secret,
    ) {}
}
