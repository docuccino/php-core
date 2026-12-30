<?php

declare(strict_types=1);

namespace Docuccino\Core\Inference\DType;

/**
 * Owns the `array<K, V>` list-vs-map rule for every path that recovers one — the docblock grammar and the
 * PHPStan translator both arrive here with the key already a {@see DType}, so there is one implementation.
 * Only a string key makes a PHP array serialize to a JSON object, so an int-capable key (`int`, an int
 * literal, `array-key`, `int|string`) documents a JSON array and every other key stays a {@see MapT}; the
 * tradeoff that makes for an ambiguous key is in docs/design/uir-and-extensions.md §8. An array of `mixed`
 * whose keys may be either says nothing at all, so it is a map that {@see MapT::mayBeList()}.
 */
final class ArrayKey
{
    /** The `array<K, V>` decision: a list for an int-capable key, else a keyed map. */
    public static function arrayOf(DType $key, DType $value): DType
    {
        if (self::isMixed($value)) {
            // `array`, `mixed[]`, `array<mixed, mixed>`: every spelling of anything under any key is one type.
            $key = self::isMixed($key) ? UnionT::of([ScalarT::int(), ScalarT::string()]) : $key;

            if (self::mayBeInt($key) && self::mayBeOther($key)) {
                return new MapT($key, new UnknownT('mixed'));
            }
        }

        return self::mayBeInt($key) ? new ListT($value) : new MapT($key, $value);
    }

    /** Whether a type is `mixed`, which a union with anything still is: `?mixed`, `mixed|null`. */
    private static function isMixed(DType $type): bool
    {
        return $type instanceof UnionT
            ? array_filter($type->members, self::isMixed(...)) !== []
            : $type instanceof UnknownT && $type->reason === 'mixed';
    }

    /** Whether an int-capable key may be something else too, which no int-only union (`1|2`) may. */
    private static function mayBeOther(DType $key): bool
    {
        return $key instanceof UnionT
            && array_filter($key->members, static fn (DType $member): bool => ! self::mayBeInt($member) || self::mayBeOther($member)) !== [];
    }

    /** Whether an array with this key can carry an int key — a union counts if any member can. */
    public static function mayBeInt(DType $key): bool
    {
        return MapT::mayBeInt($key);
    }
}
