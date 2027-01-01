<?php

declare(strict_types=1);

namespace Docuccino\Core\Packs;

use Docuccino\Core\Facts\AuthorizationFact;

/**
 * What an entry about a middleware asks of a caller, and how that is said. The adapter finds the entry and
 * splits the arguments, so how a framework spells the two is nothing this knows.
 *
 * @internal
 *
 * @phpstan-import-type Requirement from AuthorizationFact
 *
 * @phpstan-type RequiresEntry array{grant: Requirement['grant'], match: 'any'|'all', values: string|array<array-key, int|string>, realm?: string|array{'$arg': int}}
 * @phpstan-type MiddlewareEntry array{requires?: RequiresEntry, denied?: string|int, guest?: string|int, deniedStatus?: int|null, pack?: string, from?: string}
 */
final class PackMiddleware
{
    /** Each grant as a sentence says it, for one value and for several. */
    private const array WORDS = [
        'permission' => ['permission', 'permissions'],
        'role' => ['role', 'roles'],
        'roleOrPermission' => ['role or permission', 'roles or permissions'],
        'tokenAbility' => ['token ability', 'token abilities'],
    ];

    /**
     * What an entry asks where a route gives the middleware these arguments, or null where that is nothing.
     *
     * @param  MiddlewareEntry  $entry
     * @param  list<string>  $arguments
     * @return Requirement|null
     */
    public static function requirement(array $entry, array $arguments): ?array
    {
        $requires = $entry['requires'] ?? null;
        $values = $requires === null ? [] : self::values($requires['values'], $arguments);
        if ($requires === null || $values === []) {
            return null;
        }

        $realm = $requires['realm'] ?? null;

        return [
            'grant' => $requires['grant'],
            'match' => $requires['match'],
            'values' => $values,
            'realm' => is_array($realm) ? (self::named([$arguments[$realm['$arg']] ?? ''])[0] ?? null) : $realm,
        ];
    }

    /**
     * Each requirement once, in the order they were first met. One without a realm may leave it out.
     *
     * @param  list<Requirement>  $requirements
     * @return list<Requirement>
     */
    public static function distinct(array $requirements): array
    {
        $distinct = [];
        foreach ($requirements as $requirement) {
            $requirement['realm'] ??= null;
            $distinct[serialize($requirement)] ??= $requirement;
        }

        return array_values($distinct);
    }

    /**
     * The requirements as sentences. Two that differ only by realm read the same, and a description says a sentence once.
     *
     * @param  list<Requirement>  $requirements
     */
    public static function note(array $requirements): string
    {
        return implode("\n\n", array_map(static function (array $requirement): string {
            [$one, $several] = self::WORDS[$requirement['grant']];
            $label = match (true) {
                count($requirement['values']) === 1 => $one,
                $requirement['match'] === 'any' => 'any of these '.$several,
                default => $several,
            };

            return 'Requires '.$label.': '.implode(', ', $requirement['values']);
        }, $requirements));
    }

    /**
     * @param  string|array<array-key, int|string>  $from  `$args`, one argument, or the values themselves
     * @param  list<string>  $arguments
     * @return list<string>
     */
    private static function values(string|array $from, array $arguments): array
    {
        $argument = is_array($from) ? $arguments[$from['$arg'] ?? -1] ?? '' : '';

        return self::named(match (true) {
            is_string($from) => $arguments,
            ! isset($from['$arg']) => array_map(strval(...), array_values($from)),
            isset($from['split']) && $from['split'] !== '' => explode((string) $from['split'], $argument),
            default => [$argument],
        });
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private static function named(array $values): array
    {
        return array_values(array_unique(array_filter(array_map(trim(...), $values), static fn (string $value): bool => $value !== '')));
    }
}
