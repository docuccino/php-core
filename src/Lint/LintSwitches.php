<?php

declare(strict_types=1);

namespace Docuccino\Core\Lint;

use Docuccino\Core\Support\ConfiguredFlag;

/**
 * Whether each lint rule is on, out of its own `lint.<rule>` bag. The one table of defaults the lint bindings,
 * {@see LeakageOptions} and the report on a switch that holds no switch all read, so they cannot drift apart.
 *
 * @internal
 */
final class LintSwitches
{
    /**
     * Rule => its answer when `enabled` is absent, so a config file predating a rule keeps whatever shipped
     * with it.
     *
     * @var array<string, bool>
     */
    public const array DEFAULTS = [
        'leakage' => true,
        'descriptions' => false,
        'operation_ids' => true,
        'tags' => false,
        'vacuous_union' => true,
        'examples' => true,
        'unpinned_redirect' => true,
    ];

    /**
     * @param  key-of<self::DEFAULTS>  $rule
     * @param  array<string, mixed>  $bag
     */
    public static function enabled(string $rule, array $bag): bool
    {
        return ConfiguredFlag::read($bag, 'enabled', self::DEFAULTS[$rule])->on;
    }
}
