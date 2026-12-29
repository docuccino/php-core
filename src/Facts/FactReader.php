<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

/**
 * Hands each fact to the reader of its kind: every kind has a reader class of its own. One with none is
 * reported and left out, because an adapter may be newer than what reads it.
 *
 * @internal
 */
final class FactReader
{
    /** What a fact of any kind may carry. */
    public const array MEMBERS = ['fact', 'affects', 'producer', 'layer', 'specificity', 'confidence', 'source'];

    public static function read(mixed $value, string $at, ValueReader $reader): ?Fact
    {
        $fact = $reader->object($value, $at);
        $kind = $fact === null ? null : $reader->text($fact, 'fact', $at);
        if ($fact === null || $kind === null) {
            return null;
        }

        return match ($kind) {
            ParameterFact::KIND => ParameterFactReader::read($fact, $at, $reader),
            default => self::unread($kind, $at, $reader),
        };
    }

    private static function unread(string $kind, string $at, ValueReader $reader): null
    {
        $reader->report($at, "is a `{$kind}` fact, which is not read");

        return null;
    }
}
