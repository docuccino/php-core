<?php

declare(strict_types=1);

namespace Docuccino\Core\Packs;

/**
 * Who supplied a pack. Where two origins speak for one rule or error, the higher one is heard.
 *
 * @internal
 */
enum PackOrigin: int
{
    case Adapter = 1;
    case Package = 2;
    case Project = 3;
}
