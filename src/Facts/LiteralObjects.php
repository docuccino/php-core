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
    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $node
     * @param  bool  $sent  whether to spell them as a bundle does, or as a component holds them
     * @return array<TKey, mixed>
     */
    public static function spelled(array $node, bool $sent, string $in = SchemaMembers::SCHEMA): array
    {
        foreach ($node as $key => $value) {
            if (! is_array($value) && ! $value instanceof stdClass) {
                continue;
            }

            $name = $in === SchemaMembers::LIST ? null : (string) $key;
            $holds = $name === null ? SchemaMembers::item($in) : SchemaMembers::member($name, $in);
            $members = $holds === SchemaMembers::DATA ? (array) $value : self::spelled((array) $value, $sent, $holds);

            $object = $members === []
                ? SchemaMembers::emptyIsObject($name, $in) || self::opensMap($name, $in)
                : self::opensMap($name, $in);
            if ($object) {
                $node[$key] = $sent || ($members === [] && $name === 'not' && $in === SchemaMembers::SCHEMA) ? (object) $members : $members;
            } else {
                $node[$key] = is_array($value) ? $members : (object) $members;
            }
        }

        return $node;
    }

    /** Whether a member's value is a map of names, whatever the names are. `mapping` is a discriminator's. */
    private static function opensMap(?string $name, string $in): bool
    {
        return $name !== null && $in === SchemaMembers::SCHEMA && ($name === 'mapping'
            || in_array(SchemaKeywords::positionOf($name), [SchemaKeywords::POSITION_SCHEMA_MAP, SchemaKeywords::POSITION_STRING_LIST_MAP], true));
    }
}
