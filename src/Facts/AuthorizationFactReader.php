<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

/**
 * Reads an `authorization` fact. Its requirements are read whole or not at all, as {@see SecurityFactReader}
 * does and for the same reason; the note only repeats them, so it is left out alone.
 *
 * @phpstan-import-type Requirement from AuthorizationFact
 *
 * @internal
 */
final class AuthorizationFactReader
{
    /** @param  array<array-key, mixed>  $fact */
    public static function read(array $fact, string $at, ValueReader $reader): ?AuthorizationFact
    {
        $whole = $reader->reportUnread($fact, [...FactReader::MEMBERS, 'requires', 'note'], $at);

        $affects = $reader->oneOf($fact, 'affects', ['security'], $at);
        $by = $reader->contribution($fact, $at);
        $requires = self::requirements($fact['requires'] ?? null, $at.'.requires', $reader);
        if ($requires === []) {
            $reader->report($at.'.requires', 'is not a list of requirements');
        }

        return ! $whole || $affects === null || $by === null || $requires === null || $requires === []
            ? null
            : new AuthorizationFact($requires, $by, $reader->optionalProse($fact, 'note', $at));
    }

    /** @return list<Requirement>|null */
    public static function requirements(mixed $value, string $at, ValueReader $reader): ?array
    {
        return $reader->items($value, $at, static fn (mixed $sent, string $at): ?array => self::requirement($sent, $at, $reader), 'is not a list of requirements');
    }

    /** @return Requirement|null */
    private static function requirement(mixed $value, string $at, ValueReader $reader): ?array
    {
        $sent = $reader->object($value, $at);
        if ($sent === null) {
            return null;
        }

        $whole = $reader->reportUnread($sent, ['grant', 'match', 'values', 'realm'], $at);

        $grant = $reader->oneOf($sent, 'grant', ['permission', 'role', 'roleOrPermission', 'tokenAbility'], $at);
        $match = $reader->oneOf($sent, 'match', ['any', 'all'], $at);
        $values = $reader->names($sent['values'] ?? null, $at.'.values');
        $realm = $reader->optionalText($sent, 'realm', $at);

        if (! $whole || $grant === null || $match === null || $values === null || ($realm === null && array_key_exists('realm', $sent))) {
            return null;
        }

        if ($values === []) {
            $reader->report($at.'.values', 'names nothing to ask for');

            return null;
        }

        $requirement = ['grant' => $grant, 'match' => $match, 'values' => $values, 'realm' => $realm];
        if (! AuthorizationFact::canPublish($requirement)) {
            $reader->report($at, 'asks for what the document has no way to say');

            return null;
        }

        return $requirement;
    }
}
