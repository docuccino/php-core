<?php

declare(strict_types=1);

namespace Docuccino\Core\Tests\Fixtures;

use Docuccino\Attributes\Hidden;

/** A deny-list PHP cannot construct: what it was written to keep out is unknown, so nothing may be published. */
#[Hidden(['secret'])]
final class UnreadableHiddenNode
{
    public string $secret = '';
}
