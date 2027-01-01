<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Draft\SchemaKeywords;
use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Extensions\Schema\EnumDecoration;
use Docuccino\Core\Support\Arr;
use stdClass;

/**
 * Reads the types of a bundle. One that cannot be read whole is left out, and every type that leads to it has
 * to accept anything ({@see widened()}), so nothing published dangles or refuses too much.
 *
 * @internal
 */
final class TypeReader
{
    /** How deep the objects and lists of a literal may nest, itself counted. */
    public const int MAX_NESTING = 64;

    /** How many segments a namespace may have. */
    public const int MAX_SEGMENTS = 32;

    /** How many characters the segments of one namespace may have between them. */
    public const int MAX_NAMESPACE = 512;

    /** How many types a bundle may declare. */
    public const int MAX_TYPES = 20_000;

    /** The members that say what a type is, of which it has one. */
    private const array FORMS = ['fields', 'cases', 'type', 'schema'];

    /**
     * The types that could be read, as they were sent, by the key references name them by. They come in key
     * order, so which of two claiming one id is kept does not turn on the order they were sent in.
     *
     * @param  string  $enumNaming  as {@see type()} takes it
     * @return array<array-key, TypeDeclaration>
     */
    public static function read(mixed $value, ValueReader $reader, string $enumNaming = RepresentationPolicy::DEFAULT_ENUM_NAMING): array
    {
        $types = [];
        $members = $reader->object($value, 'types') ?? [];
        if (count($members) > self::MAX_TYPES) {
            $reader->report('types', 'has more than '.self::MAX_TYPES.' of them, so none is read');

            return [];
        }
        ksort($members, SORT_STRING);

        foreach ($members as $key => $declaration) {
            if (! ValueReader::isSpelling((string) $key)) {
                $reader->report('types', 'has a key that is '.ValueReader::NOT_A_SPELLING);

                continue;
            }

            $type = self::type($declaration, "types.{$key}", $reader, $enumNaming);
            if ($type !== null) {
                $types[$key] = $type;
            }
        }

        return TypeArguments::resolved($types, $reader);
    }

    /**
     * The types with each that leads to one that was not read accepting anything instead.
     *
     * @param  array<array-key, TypeDeclaration>  $types  as {@see read()} gives them
     * @param  array<string, string>  $lost  what {@see TypeReferences::lost()} says of their schemas
     * @return array<array-key, TypeDeclaration>
     */
    public static function widened(array $types, array $lost, ValueReader $reader): array
    {
        foreach ($types as $key => $type) {
            $at = $lost[TypeReferences::to((string) $key)] ?? null;
            if ($at !== null) {
                $reader->report("types.{$key}", "leads to `{$at}`, which is no type that was read, so the type accepts anything");
                $types[$key] = $type->widened();
            }
        }

        return $types;
    }

    /**
     * One type, or null where a part that decides what it is cannot be read.
     *
     * @param  string  $enumNaming  how the document spells the names of an enum. A literal has them as it was sent.
     */
    public static function type(mixed $value, string $at, ValueReader $reader, string $enumNaming = RepresentationPolicy::DEFAULT_ENUM_NAMING): ?TypeDeclaration
    {
        $type = $reader->object($value, $at);
        if ($type === null) {
            return null;
        }

        $forms = array_intersect_key(array_flip(self::FORMS), $type);
        if (count($forms) > 1) {
            $reader->report($at, 'has `'.implode('` and `', array_keys($forms)).'`, which may say different things, so the type is left out');

            return null;
        }

        $identified = array_key_exists('identity', $type);
        $allRead = $reader->reportUnread($type, ['name', 'component', 'description', 'source', ...self::FORMS, ...($identified ? ['identity', 'namespace', 'view', 'arguments'] : [])], $at);
        // It may say the type takes more, as `nullable` would. A literal schema already says all it takes.
        if (! $allRead && ! array_key_exists('schema', $type)) {
            return null;
        }

        if (array_key_exists('source', $type)) {
            $reader->source($type['source'], $at.'.source');
        }

        $texts = ['name' => $reader->spelling($type['name'] ?? null, $at.'.name')];
        foreach (['component', ...($identified ? ['identity', 'view'] : [])] as $member) {
            if (array_key_exists($member, $type)) {
                $texts[$member] = $reader->spelling($type[$member], "{$at}.{$member}");
            }
        }

        $namespace = $identified ? self::namespace($type['namespace'] ?? null, $at.'.namespace', $reader) : [];
        $schema = self::schema($type, $at, $reader, $enumNaming);
        if ($texts['name'] === null || in_array(null, $texts, true) || $namespace === null || $schema === null) {
            return null;
        }

        $identity = $texts['identity'] ?? null;
        if ($identity !== null && str_contains($identity, '#')) {
            $reader->report($at.'.identity', 'has a `#`, which starts a view');

            return null;
        }

        // They tell two instances apart, so without them one would be published for the other.
        $arguments = $identified && array_key_exists('arguments', $type) ? self::arguments($type['arguments'], $at.'.arguments', $reader) : [];
        if ($arguments === null) {
            return null;
        }
        if ($arguments !== [] && isset($texts['component'])) {
            $reader->report($at.'.component', 'is not read beside `arguments`, which make the name');
        }

        return new TypeDeclaration($texts['name'], $schema, $identity, $namespace, $texts['view'] ?? null, $texts['component'] ?? null, $arguments);
    }

    /**
     * The schemas of some type arguments, or null where one takes more or less than is read of it: it would count as
     * another.
     *
     * @return list<array<string, mixed>>|null
     */
    private static function arguments(mixed $value, string $at, ValueReader $reader): ?array
    {
        [$losses, $limits] = [$reader->losses(), $reader->unreadLimits()];
        $arguments = $reader->items($value, $at, static fn (mixed $sent, string $at): ?array => FactType::read($sent, $at, $reader));
        if ($arguments === []) {
            $reader->report($at, 'is empty, so the type is read as one that has none');

            return [];
        }

        return $reader->losses() > $losses || $reader->unreadLimits() > $limits ? null : $arguments;
    }

    /**
     * The schema a type publishes, whichever of {@see FORMS} says it, or null where any of that cannot be read. What is
     * said about it takes nothing from what it accepts, so the type stands without that.
     *
     * @param  array<array-key, mixed>  $type
     * @return array<string, mixed>|null
     */
    private static function schema(array $type, string $at, ValueReader $reader, string $enumNaming): ?array
    {
        $schema = match (true) {
            array_key_exists('fields', $type) => FactType::whole(['kind' => 'object', 'fields' => $type['fields']], $at, $reader),
            array_key_exists('cases', $type) => self::cases($type['cases'], $at.'.cases', $reader, $enumNaming),
            array_key_exists('type', $type) => FactType::whole($type['type'], $at.'.type', $reader),
            default => self::literal($type['schema'] ?? null, $at.'.schema', $reader),
        };
        if ($schema !== null && ! array_key_exists('schema', $type)) {
            $schema = self::named($schema, $enumNaming);
            // An object nests two levels of schema for each of its own.
            if (self::nestsPast($schema, self::MAX_NESTING)) {
                $reader->report($at, 'nests more than '.self::MAX_NESTING.' deep');

                return null;
            }
        }
        $description = $reader->optionalProse($type, 'description', $at);

        return $schema === null || $description === null ? $schema : [...$schema, 'description' => $description];
    }

    /**
     * A schema with every closed list in it, however deep, named as the document spells names.
     *
     * @param  array<string, mixed>  $schema  as {@see FactType::read()} gives one
     * @return array<string, mixed>
     */
    private static function named(array $schema, string $enumNaming): array
    {
        $each = static fn (mixed $inner): mixed => is_array($inner) ? self::named(Arr::stringKeyed($inner), $enumNaming) : $inner;
        foreach ($schema as $keyword => $inner) {
            $schema[$keyword] = match (SchemaKeywords::positionOf((string) $keyword)) {
                SchemaKeywords::POSITION_SCHEMA => $each($inner),
                SchemaKeywords::POSITION_SCHEMA_MAP, SchemaKeywords::POSITION_SCHEMA_LIST => is_array($inner) ? array_map($each, $inner) : $inner,
                default => $inner,
            };
        }

        return EnumDecoration::named($schema, $enumNaming, derive: false);
    }

    /**
     * The closed list the cases of an enum are, or null where any value cannot be read: one short refuses too much.
     *
     * @return array<string, mixed>|null
     */
    private static function cases(mixed $value, string $at, ValueReader $reader, string $enumNaming): ?array
    {
        $names = [];
        $descriptions = [];
        $values = $reader->items($value, $at, static function (mixed $sent, string $at) use ($reader, &$names, &$descriptions): int|string|null {
            $case = $reader->object($sent, $at);
            // A member that is not read may say the case takes more.
            if ($case === null || ! $reader->reportUnread($case, ['name', 'value', 'description'], $at)) {
                return null;
            }

            $value = $case['value'] ?? null;
            if (! is_int($value) && ! is_string($value)) {
                $reader->report($at.'.value', 'is not text or a whole number');

                return null;
            }
            $names[] = $reader->text($case, 'name', $at);
            $descriptions[(string) $value] ??= $reader->optionalProse($case, 'description', $at) ?? '';

            return $value;
        });
        if ($values === null) {
            return null;
        }

        $type = match (true) {
            $values === [] => null,
            array_filter($values, is_string(...)) === $values => 'string',
            array_filter($values, is_int(...)) === $values => 'integer',
            default => null,
        };
        if ($type === null) {
            $reader->report($at, 'are not some text, or some whole numbers, and only that');

            return null;
        }

        // A list of names lines up with the values or is none.
        $names = array_values(array_filter($names, is_string(...)));

        return EnumDecoration::apply(['type' => $type, 'enum' => $values], $enumNaming, $names, $descriptions);
    }

    /** @return list<string>|null */
    private static function namespace(mixed $value, string $at, ValueReader $reader): ?array
    {
        if (is_array($value) && count($value) > self::MAX_SEGMENTS) {
            $reader->report($at, 'has more than '.self::MAX_SEGMENTS.' segments');

            return null;
        }

        $segments = $reader->items($value, $at, $reader->spelling(...));
        if ($segments !== null && preg_match('/\A.{0,'.self::MAX_NAMESPACE.'}\z/su', implode('', $segments)) !== 1) {
            $reader->report($at, 'has more than '.self::MAX_NAMESPACE.' characters');

            return null;
        }

        return $segments;
    }

    /**
     * A literal schema as a component holds one, or null where it cannot be read or resolved.
     *
     * @return array<string, mixed>|null
     */
    public static function literal(mixed $value, string $at, ValueReader $reader): ?array
    {
        $schema = $reader->object($value, $at);
        if ($schema === null) {
            return null;
        }

        if (self::nestsPast($schema, self::MAX_NESTING)) {
            $reader->report($at, 'nests more than '.self::MAX_NESTING.' deep');

            return null;
        }

        /** @var array<string, mixed> $schema */
        $schema = LiteralObjects::held($schema);

        $unresolved = TypeReferences::unresolved($schema);
        if ($unresolved !== null) {
            $reader->report($at, "has `{$unresolved}`, which this cannot resolve: a reference has to be `#/components/schemas/` and the key of a type");

            return null;
        }

        return $schema;
    }

    /**
     * The same for a draft, which takes a keyword that is null for one nobody stated. Without it the schema says less,
     * and nothing that is wrong.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public static function forDraft(array $schema, string $at, ValueReader $reader): array
    {
        foreach (array_keys($schema, null, true) as $keyword) {
            $reader->report("{$at}.{$keyword}", 'is null, which cannot be published here');
            unset($schema[$keyword]);
        }

        return $schema;
    }

    /** @param  array<array-key, mixed>  $value */
    public static function nestsPast(array $value, int $levels): bool
    {
        if ($levels === 0) {
            return true;
        }

        foreach ($value as $member) {
            if (($member instanceof stdClass || is_array($member)) && self::nestsPast((array) $member, $levels - 1)) {
                return true;
            }
        }

        return false;
    }
}
