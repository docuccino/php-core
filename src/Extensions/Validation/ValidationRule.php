<?php

declare(strict_types=1);

namespace Docuccino\Core\Extensions\Validation;

use Docuccino\Core\Extensions\Context\RouteContext;

/**
 * One recovered validation rule: its lower-cased name and string parameters (`max:100` → `['100']`,
 * `in:a,b` → `['a', 'b']`). Rules are recovered statically, never executed — the adapter folds a
 * `'a|b:c'` string, a `['a', 'b:c']` array or a `Rule::*` descriptor into these. `note` carries
 * optional prose a transformer may surface in the description: an enum FQCN for a choice rule, or why
 * a descriptor couldn't be fully folded.
 *
 * A rule OBJECT something explains ({@see RouteContext::explainsRule()}) is named by its class, and
 * `arguments` holds the constructor arguments that could be read, by parameter name.
 */
final readonly class ValidationRule
{
    /**
     * @param  list<string>  $parameters
     * @param  array<string, scalar|list<scalar>>  $arguments
     */
    public function __construct(
        public string $name,
        public array $parameters = [],
        public ?string $note = null,
        public array $arguments = [],
    ) {}

    /**
     * @param  list<string>  $parameters
     */
    public static function of(string $name, array $parameters = [], ?string $note = null): self
    {
        return new self(strtolower(trim($name)), $parameters, $note);
    }

    /** The first parameter, or null. */
    public function parameter(int $index = 0): ?string
    {
        return $this->parameters[$index] ?? null;
    }
}
