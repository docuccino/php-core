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
    /** @return array<string, mixed>|null */
    public function schema(): ?array;

    /**
     * The same fact stating another type. `[]` accepts anything.
     *
     * @param  array<string, mixed>  $schema
     */
    public function withSchema(array $schema): static;
}
