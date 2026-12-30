<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

/**
 * A fact that states a type, which may name types of its bundle. {@see FactType::renamedIn()} renames those.
 *
 * @internal
 */
interface TypedFact extends Fact
{
    /**
     * Each type it states, by the part of the fact it is of: `''` for the type of the fact itself, and `header:<name>`.
     *
     * @return array<string, array<string, mixed>>
     */
    public function schemas(): array;

    /**
     * The same fact stating other types. `[]` accepts anything.
     *
     * @param  array<string, array<string, mixed>>  $schemas  by the part, and any left out stays as it is
     */
    public function withSchemas(array $schemas): static;
}
