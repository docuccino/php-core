<?php

declare(strict_types=1);

namespace Docuccino\Core\Packs;

/**
 * A pack still to be read: where it is on this machine, and the name a message may give it, which never
 * holds an absolute path.
 *
 * @internal
 */
final readonly class PackFile
{
    public function __construct(
        public string $path,
        public string $label,
        public PackOrigin $origin,
    ) {}
}
