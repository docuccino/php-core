<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

/**
 * Reads a `security` fact, whole or not at all: a requirement short of a scheme or a scope, or of a member a
 * later version added, would publish the operation as easier to call than it is. {@see FactReader::mayRestrict()} says what comes of one left out.
 *
 * @internal
 */
final class SecurityFactReader
{
    /** @param  array<array-key, mixed>  $fact */
    public static function read(array $fact, string $at, ValueReader $reader): ?SecurityFact
    {
        $whole = $reader->reportUnread($fact, [...FactReader::MEMBERS, 'anyOf'], $at);

        $affects = $reader->oneOf($fact, 'affects', ['security'], $at);
        $by = $reader->contribution($fact, $at);
        $anyOf = self::requirements($fact['anyOf'] ?? null, $at.'.anyOf', $reader);

        return ! $whole || $affects === null || $by === null || $anyOf === null ? null : new SecurityFact($anyOf, $by);
    }

    /** @return list<array<string, list<string>>>|null */
    public static function requirements(mixed $value, string $at, ValueReader $reader): ?array
    {
        return $reader->items($value, $at, static fn (mixed $sent, string $at): ?array => self::requirement($sent, $at, $reader), 'is not a list of requirements');
    }

    /** @return array<string, list<string>>|null */
    private static function requirement(mixed $value, string $at, ValueReader $reader): ?array
    {
        $sent = $reader->object($value, $at);
        if ($sent === null) {
            return null;
        }

        $names = $reader->names(array_map(strval(...), array_keys($sent)), $at);
        if ($names === null) {
            return null;
        }

        $requirement = [];
        foreach ($sent as $name => $scopes) {
            $scopes = $reader->names($scopes, "{$at}.{$name}");
            if ($scopes === null) {
                return null;
            }
            $requirement[$name] = $scopes;
        }

        /** @var array<string, list<string>> $requirement */
        return $requirement;
    }
}
