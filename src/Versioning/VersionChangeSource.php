<?php

declare(strict_types=1);

namespace Docuccino\Core\Versioning;

use Docuccino\Core\Extensions\Context\DocumentConfig;

/**
 * The version changes one document declares, already in order. What applies them asks this, so it never learns that they
 * are written as PHP classes.
 *
 * @internal
 */
interface VersionChangeSource
{
    public function collect(DocumentConfig $document): VersionChangeSet;
}
