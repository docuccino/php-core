<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

/**
 * Reads an `openapi` fact. One with any part that cannot be read, or with no place to go, is left out whole, and
 * {@see FactReader::mayRestrict()} says whether its operation is too.
 *
 * @internal
 */
final class OpenApiFactReader
{
    /** @param  array<array-key, mixed>  $fact */
    public static function read(array $fact, string $at, ValueReader $reader): ?OpenApiFact
    {
        $reader->reportUnread($fact, [...FactReader::MEMBERS, 'target', 'value', 'isWhole', 'isNote', 'inDescription'], $at);
        $by = $reader->contribution($fact, $at, asWritten: true);
        $target = $fact['target'] ?? null;
        if (! is_string($target) || ! str_starts_with($target, '/') || ! array_key_exists('value', $fact)) {
            $reader->report($at, 'has no `target` that starts with a slash, or no `value` to put there');

            return null;
        }
        if (self::isTooDeep($target, $fact['value'])) {
            throw UnreadableBundleException::tooDeep($at);
        }
        if (($fact['affects'] ?? null) !== OpenApiFact::affects($target)) {
            $reader->report($at.'.affects', 'is not what its `target` is part of');

            return null;
        }

        $flags = [];
        foreach (['isWhole', 'isNote', 'inDescription'] as $flag) {
            $flags[$flag] = $reader->flag($fact, $flag, $at);
            if ($flags[$flag] === null && array_key_exists($flag, $fact)) {
                return null;
            }
        }
        if ($by === null) {
            return null;
        }

        $read = new OpenApiFact(
            $target,
            OpenApiFact::spelled($target, $fact['value'], sent: false),
            $by,
            $flags['isWhole'] === true,
            $flags['isNote'] === true,
            $flags['inDescription'] === true,
        );
        if (! $read->canApply()) {
            $reader->report($at.'.target', 'is no place this writes to, or its value is not one that can go there');

            return null;
        }

        return $read;
    }

    /** Whether a value would nest its operation past what is read, each step of its target counted. */
    public static function isTooDeep(string $target, mixed $value): bool
    {
        $left = UnreadableBundleException::MAX_NESTING - substr_count($target, '/');

        return $left < 1 || TypeReader::nestsPast([$value], $left + 1);
    }
}
