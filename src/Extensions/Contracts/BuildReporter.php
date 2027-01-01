<?php

declare(strict_types=1);

namespace Docuccino\Core\Extensions\Contracts;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Extensions\Context\BuildFindings;

/**
 * Reports once for the whole document what was found on its operations. It is asked before the document is assembled,
 * so what it says is in a facts bundle, where the report of a {@see DocumentTransformer} is not.
 *
 * @internal
 */
interface BuildReporter
{
    /** @return list<Diagnostic> */
    public function report(BuildFindings $found): array;
}
