<?php

declare(strict_types=1);

namespace Docuccino\Core\Tests\Fixtures\Tagged;

use Docuccino\Core\Tests\Fixtures\WidgetStock;

final readonly class HalfSealedMember implements HalfSealed
{
    public function __construct(public WidgetStock $stock) {}
}
