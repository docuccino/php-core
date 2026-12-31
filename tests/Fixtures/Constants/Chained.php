<?php

declare(strict_types=1);

namespace Docuccino\Core\Tests\Fixtures\Constants;

final class Chained
{
    public const string FIRST = self::SECOND;

    public const string SECOND = Hue::Red->value;
}
