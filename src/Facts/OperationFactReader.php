<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

/**
 * Reads an `operation` fact. A part that cannot be read is left out alone, except whether the operation is
 * internal: that takes the fact with it, and {@see FactReader::mayRestrict()} the operation.
 *
 * @internal
 */
final class OperationFactReader
{
    /** @param  array<array-key, mixed>  $fact */
    public static function read(array $fact, string $at, ValueReader $reader): ?OperationFact
    {
        $reader->reportUnread($fact, [...FactReader::MEMBERS, 'operationId', 'summary', 'description', 'tags', 'deprecated', 'internal', 'requestDescription', 'servers', 'routeOperationId'], $at);

        $affects = $reader->oneOf($fact, 'affects', ['operation'], $at);
        $by = $reader->contribution($fact, $at);
        $internal = $reader->flag($fact, 'internal', $at);

        if ($affects === null || $by === null || ($internal === null && array_key_exists('internal', $fact))) {
            return null;
        }

        return new OperationFact(
            by: $by,
            operationId: $reader->optionalText($fact, 'operationId', $at),
            summary: $reader->optionalProse($fact, 'summary', $at),
            description: $reader->optionalProse($fact, 'description', $at),
            tags: array_key_exists('tags', $fact) ? $reader->names($fact['tags'], $at.'.tags') : null,
            deprecated: $reader->flag($fact, 'deprecated', $at),
            internal: $internal,
            requestDescription: $reader->optionalProse($fact, 'requestDescription', $at),
            servers: array_key_exists('servers', $fact) ? self::servers($fact['servers'], $at.'.servers', $reader) : null,
            routeOperationId: $reader->optionalText($fact, 'routeOperationId', $at),
        );
    }

    /** @return list<array<string, mixed>>|null */
    private static function servers(mixed $value, string $at, ValueReader $reader): ?array
    {
        if ($value === []) {
            $reader->report($at, 'is empty');

            return null;
        }

        return $reader->items($value, $at, static function (mixed $sent, string $at) use ($reader): ?array {
            $server = $reader->object($sent, $at);
            if ($server === null || $reader->text($server, 'url', $at) === null) {
                return null;
            }
            $reader->reportUnread($server, ['url', 'description', 'variables'], $at);

            $variables = [];
            foreach (array_key_exists('variables', $server) ? $reader->object($server['variables'], $at.'.variables') ?? [] : [] as $name => $variable) {
                $variables[$name] = self::variable($variable, "{$at}.variables.{$name}", $reader);
                if ($variables[$name] === null) {
                    return null;
                }
            }

            return array_filter(['url' => $server['url'], 'description' => $reader->optionalProse($server, 'description', $at), 'variables' => $variables], static fn (mixed $part): bool => $part !== null && $part !== []);
        });
    }

    /** @return array<string, mixed>|null */
    private static function variable(mixed $value, string $at, ValueReader $reader): ?array
    {
        $variable = $reader->object($value, $at);
        $values = $variable === null || ! array_key_exists('enum', $variable) ? null : $reader->proses($variable['enum'], $at.'.enum');
        if ($variable === null || ! is_string($variable['default'] ?? null) || $values === [] || ($values === null && array_key_exists('enum', $variable))) {
            $reader->report($at, 'is not a variable with a `default`, and an `enum` only where it is one of a few');

            return null;
        }
        $reader->reportUnread($variable, ['enum', 'default', 'description'], $at);

        return array_filter(['enum' => $values, 'default' => $variable['default'], 'description' => $reader->optionalProse($variable, 'description', $at)], static fn (mixed $part): bool => $part !== null);
    }
}
