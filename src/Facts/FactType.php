<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Contract\Pointer;
use Docuccino\Core\Draft\SchemaKeywords;
use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Extensions\Schema\EnumDecoration;
use Docuccino\Core\Extensions\Validation\FieldExample;
use Docuccino\Core\Support\Arr;
use stdClass;

/**
 * The type a fact states: a schema as the draft holds one, and in a bundle the kinds and constraints any language
 * can say. A schema they do not say exactly, keyword for keyword and in order, is sent whole as `schema` instead.
 *
 * @internal
 */
final class FactType
{
    private const array SCALARS = ['string' => 'string', 'int' => 'integer', 'float' => 'number', 'bool' => 'boolean'];

    /** What a schema that accepts anything says of itself. */
    private const array ANY = ['kind' => 'unknown', 'reason' => 'Nothing is known of its shape.'];

    /** The constraints whose value counts something. */
    private const array COUNTS = ['minLength', 'maxLength', 'minItems', 'maxItems'];

    /** The constraints whose value is a number the parameter is compared with. */
    private const array NUMBERS = ['minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf'];

    /**
     * A schema as the members of a fact: a `type` and any `constraints`, or a `schema`.
     *
     * @param  array<string, mixed>  $schema
     * @return array{type?: array<string, mixed>, constraints?: list<array<string, mixed>>, schema?: array<string, mixed>|stdClass}
     */
    public static function toArray(array $schema): array
    {
        [$type, $constraints] = self::split($schema);
        $kind = self::kind($type);
        if ($kind !== null) {
            // What reads it back decides whether it says the same.
            $reader = new ValueReader;
            $read = self::read($kind, '', $reader);
            foreach ($constraints as $constraint) {
                $read = $read === null ? null : self::constrained($read, $constraint, '', $reader);
            }
            if ($read !== null && $reader->problems() === [] && self::same($read, $schema)) {
                return $constraints === [] ? ['type' => $kind] : ['type' => $kind, 'constraints' => $constraints];
            }
        }

        $sent = LiteralObjects::sent($schema);

        return ['schema' => $sent === [] ? new stdClass : $sent];
    }

    /**
     * The schema that the members of a fact state, or null where they state none or it cannot be read.
     *
     * @param  array<array-key, mixed>  $fact
     * @return array<string, mixed>|null
     */
    public static function stated(array $fact, string $at, ValueReader $reader): ?array
    {
        if (! array_key_exists('type', $fact)) {
            return array_key_exists('schema', $fact) ? TypeReader::literal($fact['schema'], $at.'.schema', $reader) : null;
        }
        if (array_key_exists('schema', $fact)) {
            $reader->report($at, 'has a `type` and a `schema`, which may say two things');

            return null;
        }

        $schema = self::whole($fact['type'], $at.'.type', $reader);
        if ($schema === null) {
            return null;
        }

        // One left out only means the document says less.
        foreach (array_key_exists('constraints', $fact) ? $reader->list($fact['constraints'], $at.'.constraints') : [] as $index => $sent) {
            $where = "{$at}.constraints[{$index}]";
            $constraint = $reader->object($sent, $where);
            $schema = $constraint === null ? $schema : self::constrained($schema, $constraint, $where, $reader);
        }

        return $schema;
    }

    /**
     * The schema a type publishes, or null where any of it was not read: that may be that it takes more, such as null.
     *
     * @return array<string, mixed>|null
     */
    public static function whole(mixed $type, string $at, ValueReader $reader): ?array
    {
        $problems = count($reader->problems());
        $schema = self::read($type, $at, $reader);

        return count($reader->problems()) > $problems ? null : $schema;
    }

    /**
     * Whether two schemas have the same keywords in the same order. A list may have been named in one spelling, which
     * is a setting of the document and not part of the fact.
     *
     * @param  array<string, mixed>  $read
     * @param  array<string, mixed>  $schema
     */
    private static function same(array $read, array $schema): bool
    {
        $items = $schema['items'] ?? null;
        $naming = EnumDecoration::namingOf(is_array($items) ? $items : $schema);
        $spelled = static fn (array $schema): string|false => json_encode($schema, JSON_PRESERVE_ZERO_FRACTION | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return $spelled(EnumDecoration::named($read, $naming, derive: false)) === $spelled($schema);
    }

    /**
     * A schema without what limits it, and those limits as constraints.
     *
     * @param  array<array-key, mixed>  $schema
     * @return array{array<array-key, mixed>, list<array<string, mixed>>}
     */
    private static function split(array $schema): array
    {
        $constraints = [];
        foreach ($schema as $keyword => $value) {
            if (is_string($keyword) && self::isConstraint($keyword)) {
                $constraints[] = $keyword === 'enum' ? self::closedList($value, $schema) : ['is' => $keyword, 'value' => $value];
                unset($schema[$keyword]);
            }
        }

        // What names or describes the values went with them.
        return [array_diff_key($schema, array_flip(EnumDecoration::KEYS)), $constraints];
    }

    /**
     * The values of an `enum`, with the names and the descriptions they came with.
     *
     * @param  array<array-key, mixed>  $schema
     * @return array<string, mixed>
     */
    private static function closedList(mixed $values, array $schema): array
    {
        $names = $schema['x-enum-varnames'] ?? $schema['x-enumNames'] ?? null;
        $descriptions = $schema['x-enum-descriptions'] ?? null;

        return [
            'is' => 'oneOf',
            'values' => $values,
            'closed' => true,
            ...($names === null ? [] : ['names' => $names]),
            ...($descriptions === null ? [] : ['descriptions' => $descriptions]),
        ];
    }

    /** Whether a keyword is sent as a constraint beside the type. A scalar's `format` is part of its type. */
    public static function isConstraint(string $keyword): bool
    {
        return in_array($keyword, [...self::COUNTS, ...self::NUMBERS, 'pattern', 'enum'], true);
    }

    /**
     * @param  array<array-key, mixed>  $schema
     * @return array<string, mixed>|null
     */
    private static function kind(array $schema): ?array
    {
        if ($schema === []) {
            return self::ANY;
        }

        $type = $schema['type'] ?? null;
        $scalar = array_search($type, self::SCALARS, true);

        if (is_array($type) && count($type) === 2 && ($type[1] ?? null) === 'null') {
            return self::among('union', [[...$schema, 'type' => $type[0]], ['type' => 'null']]);
        }

        return match (true) {
            is_string($schema['$ref'] ?? null) => ['kind' => 'ref', 'type' => Pointer::unescape(substr($schema['$ref'], strlen(TypeReferences::to(''))))],
            is_array($schema['anyOf'] ?? null) => self::among('union', $schema['anyOf']),
            is_array($schema['allOf'] ?? null) => self::among('intersection', $schema['allOf']),
            $type === 'null' => ['kind' => 'null'],
            array_key_exists('const', $schema) => ['kind' => 'literal', 'value' => $schema['const']],
            $scalar !== false => ['kind' => 'scalar', 'scalar' => $scalar, ...(isset($schema['format']) ? ['format' => $schema['format']] : [])],
            $type === 'array' => self::listOf($schema['items'] ?? null),
            $type === 'object' && isset($schema['additionalProperties']) => self::mapOf($schema['additionalProperties']),
            $type === 'object' => self::object($schema),
            default => null,
        };
    }

    /**
     * @param  array<array-key, mixed>  $schemas
     * @return array<string, mixed>|null
     */
    private static function among(string $kind, array $schemas): ?array
    {
        $members = array_map(self::nested(...), array_values($schemas));

        return in_array(null, $members, true) ? null : ['kind' => $kind, 'members' => $members];
    }

    /**
     * @param  array<array-key, mixed>  $schema
     * @return array<string, mixed>|null
     */
    private static function object(array $schema): ?array
    {
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        $fields = [];
        foreach (is_array($schema['properties'] ?? null) ? $schema['properties'] : [] as $name => $property) {
            $type = is_array($property) ? self::kind(array_diff_key($property, ['description' => true])) : null;
            if (! is_array($property) || $type === null) {
                return null;
            }

            $fields[] = [
                'name' => (string) $name,
                'type' => $type,
                'presence' => in_array((string) $name, $required, true) ? 'required' : 'optional',
                ...(isset($property['description']) ? ['description' => $property['description']] : []),
            ];
        }

        return ['kind' => 'object', 'fields' => $fields];
    }

    /** @return array<string, mixed>|null */
    private static function listOf(mixed $schema): ?array
    {
        [$items, $constraints] = is_array($schema) ? self::split($schema) : [null, []];
        $type = self::nested($items);

        return $type === null ? null : ['kind' => 'list', 'items' => $type, ...($constraints === [] ? [] : ['itemConstraints' => $constraints])];
    }

    /** @return array<string, mixed>|null */
    private static function mapOf(mixed $schema): ?array
    {
        $type = self::nested($schema);

        return $type === null ? null : ['kind' => 'map', 'key' => ['kind' => 'scalar', 'scalar' => 'string'], 'value' => $type];
    }

    /**
     * A schema inside another, where a constraint can go with it only in a list.
     *
     * @return array<string, mixed>|null
     */
    private static function nested(mixed $schema): ?array
    {
        return is_array($schema) ? self::kind($schema) : null;
    }

    /**
     * The schema a type publishes, or null where any part cannot be read: half a union would refuse too much.
     *
     * @return array<string, mixed>|null
     */
    public static function read(mixed $value, string $at, ValueReader $reader, int $levels = TypeReader::MAX_NESTING): ?array
    {
        $type = $reader->object($value, $at);
        $kind = $type === null ? null : $reader->oneOf($type, 'kind', ['scalar', 'literal', 'null', 'list', 'map', 'union', 'intersection', 'object', 'ref', 'unknown'], $at);
        if ($type === null || $kind === null) {
            return null;
        }

        if ($levels === 0) {
            $reader->report($at, 'nests more than '.TypeReader::MAX_NESTING.' deep');

            return null;
        }

        $reader->reportUnread($type, ['kind', ...match ($kind) {
            'scalar' => ['scalar', 'format'],
            'literal' => ['value'],
            'null' => [],
            'list' => ['items', 'itemConstraints'],
            'map' => ['key', 'value'],
            'union', 'intersection' => ['members'],
            'object' => ['fields'],
            'ref' => ['type'],
            'unknown' => ['reason'],
        }], $at);
        $inner = static fn (mixed $value, string $at): ?array => self::read($value, $at, $reader, $levels - 1);

        return match ($kind) {
            'scalar' => self::scalar($type, $at, $reader),
            'literal' => self::literal($type['value'] ?? null, $at.'.value', $reader),
            'null' => ['type' => 'null'],
            'list' => self::holding(self::limited($inner($type['items'] ?? null, $at.'.items'), $type, $at, $reader), 'array', 'items'),
            'map' => self::keyed($inner($type['key'] ?? null, $at.'.key'), $at.'.key', $reader)
                ? self::holding($inner($type['value'] ?? null, $at.'.value'), 'object', 'additionalProperties')
                : null,
            'union', 'intersection' => self::combined($kind, $reader->items($type['members'] ?? null, $at.'.members', $inner), $at.'.members', $reader),
            'object' => self::fields($type['fields'] ?? null, $at.'.fields', $reader, $inner),
            'ref' => self::reference($type, $at, $reader),
            'unknown' => [],
        };
    }

    /**
     * @param  array<array-key, mixed>  $type
     * @return array<string, mixed>|null
     */
    private static function scalar(array $type, string $at, ValueReader $reader): ?array
    {
        $scalar = $reader->oneOf($type, 'scalar', array_keys(self::SCALARS), $at);
        if ($scalar === null) {
            return null;
        }

        $format = $reader->optionalText($type, 'format', $at);

        return ['type' => self::SCALARS[$scalar], ...($format === null ? [] : ['format' => $format])];
    }

    /** @return array<string, mixed>|null */
    private static function literal(mixed $value, string $at, ValueReader $reader): ?array
    {
        $type = match (true) {
            is_string($value) => 'string',
            is_int($value) => 'integer',
            is_float($value) => 'number',
            is_bool($value) => 'boolean',
            default => null,
        };
        if ($type === null) {
            $reader->report($at, 'is not text, a number, true or false');

            return null;
        }

        return ['type' => $type, 'const' => $value];
    }

    /**
     * What a list holds, with the constraints on each of them.
     *
     * @param  array<string, mixed>|null  $items
     * @param  array<array-key, mixed>  $type
     * @return array<string, mixed>|null
     */
    private static function limited(?array $items, array $type, string $at, ValueReader $reader): ?array
    {
        $constraints = array_key_exists('itemConstraints', $type) ? $reader->list($type['itemConstraints'], $at.'.itemConstraints') : [];
        foreach ($constraints as $index => $item) {
            $where = "{$at}.itemConstraints[{$index}]";
            $constraint = $reader->object($item, $where);
            $items = $items === null || $constraint === null ? $items : self::constrained($items, $constraint, $where, $reader);
        }

        return $items;
    }

    /** @param  array<string, mixed>|null  $key */
    private static function keyed(?array $key, string $at, ValueReader $reader): bool
    {
        if ($key !== null && $key !== ['type' => 'string']) {
            $reader->report($at, 'is not a string, which is all that is read');
        }

        return $key === ['type' => 'string'];
    }

    /**
     * @param  array<string, mixed>|null  $inner
     * @return array<string, mixed>|null
     */
    private static function holding(?array $inner, string $type, string $keyword): ?array
    {
        return $inner === null ? null : ['type' => $type, $keyword => $inner];
    }

    /**
     * @param  list<array<string, mixed>>|null  $members
     * @return array<string, mixed>|null
     */
    private static function combined(string $kind, ?array $members, string $at, ValueReader $reader): ?array
    {
        if ($members === []) {
            $reader->report($at, 'is empty, so it says nothing of what is accepted');
        }
        if ($members === null || $members === []) {
            return null;
        }

        if ($kind === 'intersection') {
            return ['allOf' => $members];
        }

        // One type that may also be null is spelled in its own `type`. A `const` there would still refuse null.
        $first = $members[0];
        if (count($members) === 2 && $members[1] === ['type' => 'null'] && is_string($first['type'] ?? null) && $first['type'] !== 'null'
            && ! array_key_exists('const', $first)) {
            return [...$first, 'type' => [$first['type'], 'null']];
        }

        return ['anyOf' => $members];
    }

    /**
     * @param  callable(mixed, string): (array<string, mixed>|null)  $inner
     * @return array<string, mixed>|null
     */
    private static function fields(mixed $value, string $at, ValueReader $reader, callable $inner): ?array
    {
        $required = [];
        $properties = [];
        $read = $reader->items($value, $at, static function (mixed $sent, string $at) use ($reader, $inner, &$required, &$properties): ?true {
            $field = $reader->object($sent, $at);
            // A member that is not read may say the field takes more, as `nullable` would.
            if ($field === null || ! $reader->reportUnread($field, ['name', 'type', 'presence', 'description', 'source'], $at)) {
                return null;
            }

            $name = $reader->text($field, 'name', $at);
            $type = $inner($field['type'] ?? null, $at.'.type');
            $presence = $reader->oneOf($field, 'presence', ['required', 'optional', 'unknown'], $at);
            if ($name === null || $type === null || $presence === null) {
                return null;
            }
            if (isset($properties[$name])) {
                $reader->report($at.'.name', 'is the name of a second field');

                return null;
            }

            $description = $reader->optionalProse($field, 'description', $at);
            $properties[$name] = [...$type, ...($description === null ? [] : ['description' => $description])];
            if ($presence === 'required') {
                $required[] = $name;
            }

            return true;
        });

        return $read === null ? null : [
            'type' => 'object',
            ...($properties === [] ? [] : ['properties' => $properties]),
            ...($required === [] ? [] : ['required' => $required]),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $type
     * @return array<string, mixed>|null
     */
    private static function reference(array $type, string $at, ValueReader $reader): ?array
    {
        $key = $reader->spelling($type['type'] ?? null, $at.'.type');

        return $key === null ? null : ['$ref' => TypeReferences::to($key)];
    }

    /**
     * A schema with one more constraint on it, or as it was where the constraint cannot be read.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<array-key, mixed>  $constraint
     * @return array<string, mixed>
     */
    public static function constrained(array $schema, array $constraint, string $at, ValueReader $reader): array
    {
        $is = $constraint['is'] ?? null;
        $keyword = $is === 'oneOf' ? 'enum' : $is;
        if (! is_string($keyword) || $is === 'enum' || ! self::isConstraint($keyword)) {
            $reader->report($at, 'is not a constraint this reads');

            return $schema;
        }

        $value = $constraint[$is === 'oneOf' ? 'values' : 'value'] ?? null;
        $types = array_filter((array) ($schema['type'] ?? []), is_string(...));
        $about = SchemaKeywords::typesOf($keyword);
        if ($types === [] || ($about !== null && array_intersect($about, $types) === []) || ! self::holds($keyword, $value, $types, $schema)) {
            $reader->report($at, 'is not a constraint this reads');

            return $schema;
        }

        $reader->reportUnread($constraint, $is === 'oneOf' ? ['is', 'values', 'closed', 'names', 'descriptions'] : ['is', 'value'], $at);
        if ($is === 'oneOf' && ($constraint['closed'] ?? null) !== true) {
            $reader->report($at, 'does not say its values are all there are, so any is accepted');

            return $schema;
        }
        if (array_key_exists($keyword, $schema)) {
            $reader->report($at, 'states a second `'.($is === 'oneOf' ? 'oneOf' : $keyword).'`, so the first stands');

            return $schema;
        }

        return $is === 'oneOf' && is_array($value)
            ? self::listed($schema, $value, $constraint, $at, $reader)
            : [...$schema, $keyword => $value];
    }

    /**
     * Whether a value is one the type and its limits accept. A `format` says no more than what the text is for.
     *
     * @param  array<array-key, mixed>  $schema
     */
    public static function accepts(array $schema, mixed $value): bool
    {
        return FieldExample::rejection(self::limits($schema), $value) === null;
    }

    /**
     * @param  array<array-key, mixed>  $schema
     * @return array<string, mixed>
     */
    private static function limits(array $schema): array
    {
        $limits = array_filter(Arr::stringKeyed($schema), static fn (string $keyword): bool => $keyword === 'type' || self::isConstraint($keyword), ARRAY_FILTER_USE_KEY);

        return is_array($schema['items'] ?? null) ? [...$limits, 'items' => (object) self::limits($schema['items'])] : $limits;
    }

    /**
     * A closed list with a name and a description for each value, where they were sent.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<mixed>  $values
     * @param  array<array-key, mixed>  $constraint
     * @return array<string, mixed>
     */
    private static function listed(array $schema, array $values, array $constraint, string $at, ValueReader $reader): array
    {
        $beside = [
            'names' => array_key_exists('names', $constraint) ? $reader->names($constraint['names'], $at.'.names') : null,
            'descriptions' => array_key_exists('descriptions', $constraint)
                ? $reader->proses($constraint['descriptions'], $at.'.descriptions')
                : null,
        ];
        foreach ($beside as $member => $texts) {
            if ($texts !== null && count($texts) !== count($values)) {
                $reader->report("{$at}.{$member}", 'does not have one for each value');
                $beside[$member] = null;
            }
        }

        $keys = array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $values);

        return EnumDecoration::apply(
            [...$schema, 'enum' => $values],
            'names',
            $beside['names'] ?? [],
            $beside['descriptions'] === null ? [] : array_combine($keys, $beside['descriptions']),
        );
    }

    /**
     * @param  array<array-key, string>  $types
     * @param  array<string, mixed>  $schema
     */
    private static function holds(string $keyword, mixed $value, array $types, array $schema): bool
    {
        return match (true) {
            in_array($keyword, self::COUNTS, true) => is_int($value) && $value >= 0,
            // Not a whole number is no bound of one, and a multiple of nothing is nothing.
            in_array($keyword, self::NUMBERS, true) => (is_int($value) || (is_float($value) && ! in_array('integer', $types, true)))
                && ($keyword !== 'multipleOf' || $value > 0),
            $keyword === 'pattern' => is_string($value) && $value !== '',
            // One value the type cannot hold means the list was not understood, and one short refuses too much.
            default => is_array($value) && array_is_list($value) && $value !== []
                && array_filter($value, is_scalar(...)) === $value
                && SchemaKeywords::survivor($schema, 'enum', $value) === [$value],
        };
    }

    /**
     * A fact as data with the types it names renamed, whatever kind of fact it is.
     *
     * @param  array<string, mixed>  $fact
     * @param  array<string, string>  $renames  as {@see ComponentNames::rename()} takes them
     * @return array<string, mixed>
     */
    public static function renamedIn(array $fact, array $renames): array
    {
        if ($renames !== [] && is_array($fact['type'] ?? null)) {
            $fact['type'] = self::renamed($fact['type'], $renames);
        }
        if ($renames !== [] && is_array($fact['schema'] ?? null)) {
            $fact['schema'] = ComponentNames::rename($fact['schema'], $renames);
        }

        return $fact;
    }

    /**
     * @param  array<array-key, mixed>  $type
     * @param  array<string, string>  $renames
     * @return array<array-key, mixed>
     */
    private static function renamed(array $type, array $renames): array
    {
        $kind = $type['kind'] ?? null;
        if ($kind === 'ref' && is_string($type['type'] ?? null)) {
            $key = $renames[Pointer::escape($type['type'])] ?? null;

            return $key === null ? $type : [...$type, 'type' => Pointer::unescape($key)];
        }
        // `value` is data in a literal and a type in a map.
        $each = static fn (mixed $inner): mixed => is_array($inner) ? self::renamed($inner, $renames) : $inner;
        $inField = static fn (mixed $field): mixed => is_array($field) && isset($field['type']) ? [...$field, 'type' => $each($field['type'])] : $field;
        [$member, $rename] = match ($kind) {
            'list' => ['items', $each],
            'map' => ['value', $each],
            'union', 'intersection' => ['members', static fn (mixed $members): mixed => is_array($members) ? array_map($each, $members) : $members],
            'object' => ['fields', static fn (mixed $fields): mixed => is_array($fields) ? array_map($inField, $fields) : $fields],
            default => [null, $each],
        };
        if ($member !== null && isset($type[$member])) {
            $type[$member] = $rename($type[$member]);
        }

        return $type;
    }
}
