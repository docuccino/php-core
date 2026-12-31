<?php

declare(strict_types=1);

namespace Docuccino\Core\Extensions\Schema;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Draft\SchemaKeywords;
use Docuccino\Core\Provenance\Source;
use Docuccino\Core\Support\Arr;
use stdClass;

/**
 * Every value a parameter or a field takes, as an author states it. In a list they are the values of an item, and in
 * a map those of its keys; a container that says nothing of what it holds keeps its type, and the author is told.
 */
final class ClosedList
{
    /**
     * `$schema` with only the stated values, and null where it took that. What says nothing of the values stays.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<array-key, mixed>  $stated
     * @param  string  $naming  the `enums.naming` policy keyword
     * @param  list<Diagnostic>  $diagnostics
     * @param  string|null  $type  the type as PHP says it, since an `array` alone publishes as anything
     * @param  string  $where  what the list is written on, for the report
     * @return array<string, mixed>
     */
    public static function over(array $schema, array $stated, string $naming, array &$diagnostics, ?string $type, string $where, ?Source $source = null, ?string $routeSignature = null): array
    {
        $values = self::values($stated);
        $closed = $values === [] ? null : self::closed($schema, $values, $naming, $type ?? '');
        if ($closed !== null) {
            return $closed;
        }

        $diagnostics[] = new Diagnostic(
            severity: Severity::Warning,
            code: 'attribute.enum-unusable',
            message: sprintf('The list of values on %s %s, so it was not documented.', $where, $values === []
                ? 'is empty or holds something that is no value'
                : 'is for an array or an object that does not say what it holds'),
            source: $source,
            routeSignature: $routeSignature,
            help: $values === []
                ? 'List strings, numbers or booleans, and null beside them where it is taken. Of a backed enum write `Status::Sent->value`, or name its class in the type.'
                : 'State what it holds, such as `list<string>` or `array<string, string>`: the values are then those of each item.',
        );

        return $schema;
    }

    /**
     * The values as they are sent, each once. Empty where one of them cannot be, or where there is none but null.
     *
     * @param  array<array-key, mixed>  $stated
     * @return list<string|int|float|bool|null>
     */
    public static function values(array $stated): array
    {
        $values = [];
        foreach (Arr::distinctValues(array_values($stated))['values'] as $value) {
            if (($value !== null && ! is_scalar($value)) || (is_float($value) && ! is_finite($value))) {
                return [];
            }
            $values[] = $value;
        }

        return $values === [null] ? [] : $values;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  non-empty-list<string|int|float|bool|null>  $values
     * @return array<string, mixed>|null null where a container does not say what it holds
     */
    private static function closed(array $schema, array $values, string $naming, string $type): ?array
    {
        if (self::isBare($schema, $type)) {
            return null;
        }

        $types = array_diff(self::types($schema), ['null']);
        if (self::isContainer($schema)) {
            if (isset($schema['properties']) || isset($schema['prefixItems'])) {
                return null;
            }
            $inside = preg_match('/<(.*)>|^(.*)\[]/s', $type, $found) === 1 ? end($found) : '';
            foreach ($types as $container) {
                $key = ['array' => 'items', 'object' => 'additionalProperties'][$container] ?? null;
                $held = $key === null ? null : $schema[$key] ?? null;
                $held = $held === true ? [] : ($held instanceof stdClass ? (array) $held : $held);
                $closed = is_array($held) ? self::closed(Arr::stringKeyed($held), $values, $naming, $inside) : null;
                if ($closed === null) {
                    return null;
                }
                $schema[$key] = $closed;
            }

            return $schema;
        }

        $takesNull = in_array(null, $values, true) || in_array('null', self::types($schema), true);
        $containers = [];
        $isScalar = false;
        foreach (['anyOf', 'oneOf'] as $key) {
            foreach (is_array($schema[$key] ?? null) ? array_filter($schema[$key], is_array(...)) : [] as $branch) {
                $branch = Arr::stringKeyed($branch);
                $takesNull = $takesNull || $branch === ['type' => 'null'];
                if (! self::isContainer($branch) && ! self::isBare($branch, $type)) {
                    $isScalar = $isScalar || $branch !== ['type' => 'null'];

                    continue;
                }
                $closed = self::closed($branch, $values, $naming, $type);
                if ($closed === null) {
                    return null;
                }
                $containers[] = $closed;
            }
        }

        $sent = array_values(array_filter($values, static fn (mixed $value): bool => $value !== null));
        $types = array_values(array_unique(array_map(static fn (string|int|float|bool $value): string => match (true) {
            is_string($value) => 'string',
            is_int($value) => 'integer',
            is_float($value) => 'number',
            default => 'boolean',
        }, $sent)));
        $list = EnumDecoration::named(['type' => count($types) === 1 ? $types[0] : $types, 'enum' => $sent], $naming, derive: true);
        $rest = array_diff_key($schema, SchemaKeywords::shapeOf($schema), array_flip(['const', 'enum', ...EnumDecoration::KEYS]));

        // Beside the values and not among them, as every nullable enum is published.
        $branches = [...($containers === [] || $isScalar ? [$list] : []), ...$containers, ...($takesNull ? [['type' => 'null']] : [])];

        return count($branches) === 1 ? $list + $rest : ['anyOf' => $branches] + $rest;
    }

    /**
     * Whether it is an array that publishes as anything, which only the type as PHP says it can tell.
     *
     * @param  array<string, mixed>  $schema
     */
    private static function isBare(array $schema, string $type): bool
    {
        return ! SchemaKeywords::statesShape($schema) && preg_match('/\b(array|iterable|list)\b/', $type) === 1;
    }

    /** @param  array<array-key, mixed>  $schema */
    private static function isContainer(array $schema): bool
    {
        return array_intersect(self::types($schema), ['array', 'object']) !== [];
    }

    /**
     * @param  array<array-key, mixed>  $schema
     * @return list<string>
     */
    private static function types(array $schema): array
    {
        return array_values(array_filter((array) ($schema['type'] ?? []), is_string(...)));
    }
}
