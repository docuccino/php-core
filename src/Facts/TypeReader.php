<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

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

    /** The shapes a type may take that nothing reads yet, and the arguments that tell two instances apart. */
    private const array UNREAD_SHAPES = ['fields', 'cases', 'type', 'arguments'];

    /**
     * The types that could be read, as they were sent, by the key references name them by. They come in key
     * order, so which of two claiming one id is kept does not turn on the order they were sent in.
     *
     * @return array<array-key, TypeDeclaration>
     */
    public static function read(mixed $value, ValueReader $reader): array
    {
        $types = [];
        $ids = [];
        $members = $reader->object($value, 'types') ?? [];
        if (count($members) > self::MAX_TYPES) {
            $reader->report('types', 'has more than '.self::MAX_TYPES.' of them, so none is read');

            return [];
        }
        ksort($members, SORT_STRING);

        foreach ($members as $key => $declaration) {
            if (! $reader->isSpelling((string) $key)) {
                $reader->report('types', 'has a key that is '.ValueReader::NOT_A_SPELLING);

                continue;
            }

            $type = self::type($declaration, "types.{$key}", $reader);
            $id = $type?->id();
            if ($id !== null && isset($ids[$id])) {
                $reader->report("types.{$key}", "has the identity and view of types.{$ids[$id]}, which stands");
            } elseif ($type !== null) {
                $types[$key] = $type;
                if ($id !== null) {
                    $ids[$id] = $key;
                }
            }
        }

        return $types;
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
                $reader->report("types.{$key}.schema", "leads to `{$at}`, which is no type that was read, so the type accepts anything");
                $types[$key] = $type->widened();
            }
        }

        return $types;
    }

    /** One type, or null where a part that decides what it is cannot be read. */
    public static function type(mixed $value, string $at, ValueReader $reader): ?TypeDeclaration
    {
        $type = $reader->object($value, $at);
        if ($type === null) {
            return null;
        }

        foreach (self::UNREAD_SHAPES as $shape) {
            if (array_key_exists($shape, $type)) {
                $reader->report($at, "has `{$shape}`, which is not read, so the type is left out");

                return null;
            }
        }

        $identified = array_key_exists('identity', $type);
        $reader->reportUnread($type, ['name', 'component', 'schema', ...($identified ? ['identity', 'namespace', 'view'] : [])], $at);

        $texts = ['name' => $reader->spelling($type['name'] ?? null, $at.'.name')];
        foreach (['component', ...($identified ? ['identity', 'view'] : [])] as $member) {
            if (array_key_exists($member, $type)) {
                $texts[$member] = $reader->spelling($type[$member], "{$at}.{$member}");
            }
        }

        $namespace = $identified ? self::namespace($type['namespace'] ?? null, $at.'.namespace', $reader) : [];
        $schema = self::literal($type['schema'] ?? null, $at.'.schema', $reader);
        if ($texts['name'] === null || in_array(null, $texts, true) || $namespace === null || $schema === null) {
            return null;
        }

        $identity = $texts['identity'] ?? null;
        if ($identity !== null && str_contains($identity, '#')) {
            $reader->report($at.'.identity', 'has a `#`, which starts a view');

            return null;
        }

        return new TypeDeclaration($texts['name'], $schema, $identity, $namespace, $texts['view'] ?? null, $texts['component'] ?? null);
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
    private static function nestsPast(array $value, int $levels): bool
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
