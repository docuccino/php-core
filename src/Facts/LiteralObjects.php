<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Contract\SchemaMembers;
use Docuccino\Core\Draft\SchemaKeywords;
use stdClass;

/**
 * Spells the objects of a literal that a PHP array writes as a list: an empty one, and a map keyed `0`, `1`, ….
 * JSON tells the two apart, so a bundle sends an object. A component holds them as arrays, bar `not: {}`, and an
 * id is hashed from how it is held, so reading restores that. A value that is data is left as it is.
 *
 * @internal
 */
final class LiteralObjects
{
    /** A Header Object or a Media Type Object, which holds a schema. */
    public const string HOLDER = 'holder';

    /** A Response Object, which holds the two of those. */
    public const string RESPONSE = 'response';

    /**
     * As a bundle sends it.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $node
     * @param  string  $in  what it is: a schema, or one of the constants here
     * @return array<TKey, mixed>
     */
    public static function sent(array $node, string $in = SchemaMembers::SCHEMA): array
    {
        return self::spelled($node, true, $in);
    }

    /**
     * As a component holds it.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $node
     * @param  string  $in  as {@see sent()} takes it
     * @return array<TKey, mixed>
     */
    public static function held(array $node, string $in = SchemaMembers::SCHEMA): array
    {
        return self::spelled($node, false, $in);
    }

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $node
     * @return array<TKey, mixed>
     */
    private static function spelled(array $node, bool $sent, string $in): array
    {
        foreach ($node as $key => $value) {
            if (! is_array($value) && ! $value instanceof stdClass) {
                continue;
            }

            if ($in === self::HOLDER || $in === self::RESPONSE) {
                $spelled = match (true) {
                    $in === self::HOLDER && $key === 'schema' => self::spelled((array) $value, $sent, SchemaMembers::SCHEMA),
                    $in === self::RESPONSE && ($key === 'content' || $key === 'headers') => array_map(
                        static fn (mixed $holder): mixed => is_array($holder) || $holder instanceof stdClass ? self::object(self::spelled((array) $holder, $sent, self::HOLDER), $sent) : $holder,
                        (array) $value,
                    ),
                    default => null,
                };
                $node[$key] = $spelled === null ? $value : self::object($spelled, $sent);

                continue;
            }

            $name = $in === SchemaMembers::LIST ? null : (string) $key;
            $holds = $name === null ? SchemaMembers::item($in) : SchemaMembers::member($name, $in);
            $members = $holds === SchemaMembers::DATA ? (array) $value : self::spelled((array) $value, $sent, $holds);

            $object = $members === []
                ? SchemaMembers::emptyIsObject($name, $in) || self::opensMap($name, $in)
                : self::opensMap($name, $in);
            if ($object) {
                $node[$key] = self::object($members, $sent || ($members === [] && $name === 'not' && $in === SchemaMembers::SCHEMA));
            } else {
                $node[$key] = is_array($value) ? $members : (object) $members;
            }
        }

        return $node;
    }

    /**
     * @param  array<array-key, mixed>  $members
     * @return array<array-key, mixed>|stdClass
     */
    private static function object(array $members, bool $sent): array|stdClass
    {
        return $sent ? (object) $members : $members;
    }

    /** Whether a member's value is a map of names, whatever the names are. `mapping` is a discriminator's. */
    private static function opensMap(?string $name, string $in): bool
    {
        return $name !== null && $in === SchemaMembers::SCHEMA && ($name === 'mapping'
            || in_array(SchemaKeywords::positionOf($name), [SchemaKeywords::POSITION_SCHEMA_MAP, SchemaKeywords::POSITION_STRING_LIST_MAP], true));
    }
}
