<?php

declare(strict_types=1);

namespace Docuccino\Core\Extensions\Schema;

use Docuccino\Core\Extensions\Contracts\SchemaContext;
use Docuccino\Core\Inference\ClassMetadata;
use Docuccino\Core\Inference\ClassRef;
use Docuccino\Core\Provenance\ClassNames;
use Docuccino\Core\Support\Fqcn;
use ReflectionEnum;

/**
 * {@see NamedTypes} for PHP classes, read by reflection, and by the engine where properties are asked for. Every
 * answer belongs to the reader it calls.
 *
 * @internal
 */
final class ReflectedTypes implements NamedTypes
{
    public function isEnum(string $name): bool
    {
        return enum_exists($name);
    }

    public function isIntBacked(string $name): bool
    {
        return enum_exists($name) && (string) (new ReflectionEnum($name))->getBackingType() === 'int';
    }

    public function enumValues(string $name): array
    {
        return EnumReflection::values($name);
    }

    public function enumNames(string $name): array
    {
        return EnumReflection::names($name);
    }

    public function enumDescriptions(string $name): array
    {
        return EnumReflection::descriptions($name);
    }

    public function enumFile(string $name): ?string
    {
        return EnumReflection::file($name);
    }

    public function declarationFiles(string $name): array
    {
        return DeclarationFiles::of($name);
    }

    public function description(string $name): array
    {
        [$schema, $diagnostics] = ClassAnnotations::describe([], $name);
        $description = $schema['description'] ?? null;

        return [is_string($description) ? $description : null, $diagnostics];
    }

    public function componentName(string $name): string
    {
        return SchemaIdentity::name($name) ?? Fqcn::short($name);
    }

    public function publishedId(string $name, string $facet = ''): string
    {
        return SchemaIdentity::publishedId($name, $facet);
    }

    public function unreadableIdentity(string $name): array
    {
        return SchemaIdentity::unreadable($name);
    }

    public function publishableName(string $name): string
    {
        return ClassNames::publishable($name);
    }

    public function plainValue(string $name): ?array
    {
        return PlainValue::schema($name);
    }

    public function sealed(string $name): ?array
    {
        $sealed = SealedHierarchy::of($name);

        return $sealed === null ? null : [$sealed->members, $sealed->unreadable];
    }

    public function properties(string $name, SchemaContext $context): ClassMetadata
    {
        return $context->engine()->classMetadata(new ClassRef($name));
    }

    public function hiddenProperties(string $name): array
    {
        return SchemaIdentity::hidden($name);
    }

    public function hidesProperty(string $name, string $property): bool
    {
        return SchemaIdentity::hidesProperty($name, $property);
    }

    public function unmatchedHidden(string $name, array $considered): array
    {
        return SchemaIdentity::unmatchedHidden($name, $considered);
    }

    public function writesProperty(string $name, string $property, ?bool $initialised): ?bool
    {
        return PropertyPresence::written($name, $property, $initialised);
    }

    public function defaultsProperty(string $name, string $property): bool
    {
        return PropertyPresence::defaulted($name, $property);
    }

    public function propertyProse(string $name, array $published): array
    {
        return PropertyAnnotations::read($name, $published);
    }

    public function mockHints(string $name, array $published): array
    {
        return MockHints::read($name, $published);
    }
}
