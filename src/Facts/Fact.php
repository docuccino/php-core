<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Draft\OperationDraft;

/**
 * One thing an adapter found out about an operation, in the terms of docs/design/multi-language.md §4.
 * {@see OperationDraft::state()} is how one is stated.
 *
 * @internal
 */
interface Fact
{
    /** Called only by {@see OperationDraft::state()}; any other call writes what was never recorded. */
    public function applyTo(OperationDraft $operation): void;

    /**
     * The fact as a bundle carries it, which {@see FactReader} reads back.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array;
}
