<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

/**
 * Reads a `body` fact. Every part of it says what a request has to send, so one that cannot be read leaves the fact out.
 *
 * @internal
 */
final class BodyFactReader
{
    /** What a media type looks like: two tokens of RFC 9110, and maybe parameters. */
    private const string MEDIA_TYPE = '~\A[!#$%&\'*+.^_`|\~0-9A-Za-z-]+/[!#$%&\'*+.^_`|\~0-9A-Za-z-]+( *;[ -\~]+)?\z~';

    /** @param  array<array-key, mixed>  $fact */
    public static function read(array $fact, string $at, ValueReader $reader): ?BodyFact
    {
        $reader->reportUnread($fact, [...FactReader::MEMBERS, 'type', 'schema', 'mediaTypes', 'presence'], $at);

        $literal = array_key_exists('schema', $fact);
        if ($literal && array_key_exists('type', $fact)) {
            $reader->report($at, 'has a `type` and a `schema`, which may say two things');

            return null;
        }

        $affects = $reader->oneOf($fact, 'affects', ['body'], $at);
        $schema = $literal
            ? TypeReader::literal($fact['schema'], $at.'.schema', $reader)
            : FactType::read($fact['type'] ?? null, $at.'.type', $reader);
        $mediaTypes = $reader->items($fact['mediaTypes'] ?? null, $at.'.mediaTypes', static fn (mixed $sent, string $at): ?string => self::mediaType($sent, $at, $reader));
        $presence = array_key_exists('presence', $fact) ? $reader->oneOf($fact, 'presence', ['required', 'optional'], $at) : 'required';
        $by = $reader->contribution($fact, $at);

        if ($mediaTypes === []) {
            $reader->report($at.'.mediaTypes', 'names none, and a body is sent as something');
        }

        return $affects === null || $schema === null || $mediaTypes === null || $mediaTypes === [] || $presence === null || $by === null
            ? null
            : new BodyFact($schema, $mediaTypes, $presence === 'required', $by);
    }

    private static function mediaType(mixed $sent, string $at, ValueReader $reader): ?string
    {
        if (is_string($sent) && preg_match(self::MEDIA_TYPE, $sent) === 1) {
            return $sent;
        }
        $reader->report($at, 'is not a media type');

        return null;
    }
}
