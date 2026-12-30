<?php

declare(strict_types=1);

namespace Docuccino\Core\Links;

use Docuccino\Core\Extensions\Context\DocumentConfig;

/**
 * Which response members a document publishes under another name than the facts about its links use. An adapter
 * that can document an older version of an API answers this; without one, no member is renamed.
 *
 * @internal
 */
interface RenamedMembers
{
    /**
     * @return array<string, array<string, true>> the shape, as {@see BodyGive::$body} names it → the names the facts use
     */
    public function of(DocumentConfig $document): array;
}
