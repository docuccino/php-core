<?php

declare(strict_types=1);

namespace Docuccino\Core\Packs;

use Docuccino\Core\Diagnostics\Diagnostic;

/**
 * What a set of packs says once every contest is settled: one entry for each rule and exception.
 *
 * @internal
 *
 * @phpstan-type ResolvedEntry array{pack: string, label: string, project: bool, entry: array<string, mixed>}
 */
final readonly class ResolvedPacks
{
    /**
     * @param  array<string, ResolvedEntry>  $constraints  by rule name or class
     * @param  array<string, ResolvedEntry>  $errors  by exception class
     * @param  list<PackStatus>  $statuses
     * @param  list<string>  $fingerprints  each pack's bytes and the version its `when` read, and each entry left out
     * @param  list<Diagnostic>  $diagnostics
     * @param  array<string, ResolvedEntry>  $middleware  by class
     */
    public function __construct(
        public array $constraints = [],
        public array $errors = [],
        public array $statuses = [],
        public array $fingerprints = [],
        public array $diagnostics = [],
        public array $middleware = [],
    ) {}
}
