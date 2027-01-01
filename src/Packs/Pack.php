<?php

declare(strict_types=1);

namespace Docuccino\Core\Packs;

/**
 * One pack that read clean. `lines` says where each key is written, by JSON pointer, for a message raised
 * after the file was read.
 *
 * @internal
 *
 * @phpstan-type PackWhen array{package: string, from: ?string, below: ?string}
 * @phpstan-type PackEntry array<string, mixed>
 */
final readonly class Pack
{
    /**
     * @param  PackWhen|null  $when
     * @param  array<string, PackEntry>  $constraints  by rule name or class
     * @param  array<string, PackEntry>  $errors  by exception class
     * @param  array<string, int>  $lines
     * @param  array<string, PackEntry>  $middleware  by class
     */
    public function __construct(
        public string $name,
        public PackFile $file,
        public string $digest,
        public ?array $when = null,
        public array $constraints = [],
        public array $errors = [],
        public array $lines = [],
        public array $middleware = [],
    ) {}
}
