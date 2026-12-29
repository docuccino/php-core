<?php

declare(strict_types=1);

namespace Docuccino\Core\Tests\Fixtures;

use Docuccino\Attributes\Example;
use Docuccino\Attributes\Mock;

/** A mock hint PHP cannot construct, on a property beside one whose example is only unusable. */
final class UnreadableMockNode
{
    #[Example]
    public string $label = '';

    #[Mock(faker: [])]
    public string $slug = '';
}
