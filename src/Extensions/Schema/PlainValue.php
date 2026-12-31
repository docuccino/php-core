<?php

declare(strict_types=1);

namespace Docuccino\Core\Extensions\Schema;

use JsonSerializable;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;

/**
 * An object that is a plain value on the wire, as its `jsonSerialize(): string` declares: a uuid, a `Stringable`,
 * a decimal.
 *
 * @internal
 */
final class PlainValue
{
    private const TYPES = ['string' => 'string', 'int' => 'integer', 'float' => 'number', 'bool' => 'boolean', 'true' => 'boolean', 'false' => 'boolean', 'null' => 'null'];

    /** By string, since neither package is required. The interface declares no type, but every uuid is its string. */
    private const FORMATS = [
        'Ramsey\\Uuid\\UuidInterface' => 'uuid',
        'Symfony\\Component\\Uid\\Uuid' => 'uuid',
        'Symfony\\Component\\Uid\\Ulid' => 'ulid',
    ];

    /** @return array<string, mixed>|null */
    public static function schema(string $fqcn): ?array
    {
        if (! DeclarationFiles::isA($fqcn, JsonSerializable::class)) {
            return null;
        }

        $method = new ReflectionMethod($fqcn, 'jsonSerialize');
        foreach (self::FORMATS as $class => $format) {
            // One an application writes for its own subclass may be any string.
            $package = substr($class, 0, (int) strrpos($class, '\\') + 1);
            if (is_a($fqcn, $class, true) && ($fqcn === $class || str_starts_with($method->getDeclaringClass()->getName(), $package))) {
                return ['type' => 'string', 'format' => $format];
            }
        }

        $types = self::types($method->getReturnType());

        return $types === null ? null : ['type' => count($types) === 1 ? $types[0] : $types];
    }

    /** @return non-empty-list<string>|null null where it may be anything but a plain value */
    private static function types(?ReflectionType $declared): ?array
    {
        $types = [];
        foreach ($declared instanceof ReflectionUnionType ? $declared->getTypes() : [$declared] as $type) {
            $name = $type instanceof ReflectionNamedType ? self::TYPES[$type->getName()] ?? null : null;
            if ($type === null || $name === null) {
                return null;
            }
            $types[$name] = $name;
            if ($type->allowsNull()) {
                $types['null'] = 'null';
            }
        }

        // `null` alone is nothing anybody sends.
        return $types === [] || array_keys($types) === ['null'] ? null : array_values($types);
    }
}
