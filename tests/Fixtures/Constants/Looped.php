<?php

declare(strict_types=1);

namespace Docuccino\Core\Tests\Fixtures\Constants;

final class Looped
{
    public const string ONE = Words::PLAIN.LoopedBack::NAME;
}
