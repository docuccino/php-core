<?php

declare(strict_types=1);

namespace Docuccino\Core\Extensions\Context;

use Docuccino\Attributes\Abilities;
use Docuccino\Attributes\OptionallyAuthenticated;
use Docuccino\Attributes\Security;
use Docuccino\Attributes\Unauthenticated;

/**
 * What an operation's author declared about who may call it. The declaration nearest the action decides, one PHP
 * could not build included, so an action protected inside an open controller is never open. On one level
 * `#[Unauthenticated]` beats the rest.
 */
final readonly class DeclaredAccess
{
    /**
     * @param  bool  $open  whether anybody may call it, whatever its middleware says
     * @param  bool  $optional  whether signing in is optional
     * @param  list<Security>  $requirements  the alternatives nearest the action
     */
    private function __construct(public bool $open, public bool $optional, public array $requirements) {}

    public static function of(AttributeSet $attributes): self
    {
        $protected = min($attributes->level(Security::class), $attributes->level(Abilities::class));
        $optional = $attributes->level(OptionallyAuthenticated::class);
        $open = $attributes->level(Unauthenticated::class);

        return new self(
            open: $attributes->has(Unauthenticated::class) && $open <= min($protected, $optional),
            optional: $attributes->has(OptionallyAuthenticated::class) && $optional <= min($protected, $open),
            requirements: $attributes->nearest(Security::class),
        );
    }
}
