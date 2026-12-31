<?php

declare(strict_types=1);

namespace Docuccino\Core\Tests\Fixtures\Declaration;

use Vendor\Absent\Shape;

/** A class of a package that is not installed, so loading it is an error. */
final class UninstalledShape extends Shape {}
