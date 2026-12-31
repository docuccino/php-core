<?php

declare(strict_types=1);

namespace Docuccino\Core\Tests\Fixtures\Constants;

final class Inheriting extends BaseWords implements WordsContract
{
    use SharedWords;
}
