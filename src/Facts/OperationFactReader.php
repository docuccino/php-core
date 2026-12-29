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
        $reader->reportUnread($fact, [...FactReader::MEMBERS, 'operationId', 'summary', 'description', 'tags', 'deprecated', 'internal', 'requestDescription'], $at);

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
        );
    }
}
