<?php

declare(strict_types=1);

namespace Docuccino\Core\Extensions\Schema;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Support\Arr;

/**
 * Writes what a type's properties say about themselves onto the members an object schema publishes for them. A member
 * that is not published, or is published as a boolean schema, has nowhere to hold it and is left alone.
 *
 * @internal
 */
final class PropertyMembers
{
    /**
     * `$object` with each `description`, `example` and closed list in place of whatever its member carried.
     *
     * @param  array<string, mixed>  $object
     * @param  array<string, array{description?: string, example?: mixed, enum?: array{array<array-key, mixed>, string, string}}>  $stated  by published key
     * @param  string  $enumNaming  how the document spells the names of an enum
     * @param  list<Diagnostic>  $diagnostics
     * @return array<string, mixed>
     */
    public static function state(array $object, array $stated, string $enumNaming, array &$diagnostics): array
    {
        $published = is_array($object['properties'] ?? null) ? $object['properties'] : [];
        foreach ($stated as $key => $said) {
            if (isset($said['enum']) && is_array($published[$key] ?? null)) {
                [$values, $type, $where] = $said['enum'];
                $published[$key] = ClosedList::over(Arr::stringKeyed($published[$key]), $values, $enumNaming, $diagnostics, $type, $where);
                $object['properties'] = $published;
            }
            unset($stated[$key]['enum']);
        }

        return self::write($object, $stated, static fn (array $schema, array $said): array => array_replace($schema, $said));
    }

    /**
     * `$object` with each mock hint under its member's `x-docuccino`.
     *
     * @param  array<string, mixed>  $object
     * @param  array<string, array{faker?: string, seedGroup?: string}>  $hints  by published key
     * @return array<string, mixed>
     */
    public static function hint(array $object, array $hints): array
    {
        return self::write($object, $hints, static function (array $schema, array $hint): array {
            $docuccino = is_array($schema['x-docuccino'] ?? null) ? $schema['x-docuccino'] : [];
            $docuccino['mock'] = $hint;
            $schema['x-docuccino'] = $docuccino;

            return $schema;
        });
    }

    /**
     * @param  array<string, mixed>  $object
     * @param  array<string, array<string, mixed>>  $facts
     * @param  callable(array<array-key, mixed>, array<string, mixed>): array<array-key, mixed>  $onto
     * @return array<string, mixed>
     */
    private static function write(array $object, array $facts, callable $onto): array
    {
        $published = is_array($object['properties'] ?? null) ? $object['properties'] : [];
        foreach ($facts as $key => $fact) {
            if (is_array($published[$key] ?? null)) {
                $published[$key] = $onto($published[$key], $fact);
            }
        }

        if ($published !== []) {
            $object['properties'] = $published;
        }

        return $object;
    }
}
