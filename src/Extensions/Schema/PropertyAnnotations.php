<?php

declare(strict_types=1);

namespace Docuccino\Core\Extensions\Schema;

use Docuccino\Attributes\Description;
use Docuccino\Attributes\Enum;
use Docuccino\Attributes\Example;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Diagnostics\UnreadableAttribute;
use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Extensions\Contracts\SchemaContext;
use Docuccino\Core\Provenance\ClassNames;
use ReflectionClass;
use ReflectionProperty;

/**
 * Reads the attributes a property states about itself — `#[Description]`, `#[Example]` and `#[Enum]` — off a class and
 * writes them to the schema each named member publishes. Every class-hoisting schema mapper goes
 * through here, so a plain DTO carries them exactly as a Data class or a model does.
 *
 * These beat the docblock a property already gets its `description` and `example` from, because an
 * attribute outranks a docblock everywhere else (precedence: docblock 30 < attribute 40) and one
 * docblock serves two readers. An attribute argument is also a real PHP value, so unlike `@example`
 * there is nothing to guess about its type.
 *
 * A schema property is a bare slot: one `description`, one `example` value. Anything a declaration
 * says that has no slot there — a `file:`, a named or targeted example — is reported rather than
 * dropped quietly, since the author is standing at the property that would carry it.
 */
final class PropertyAnnotations
{
    /**
     * {@see apply()} with the diagnostics reported straight to the schema context — what a mapper
     * building a component wants.
     *
     * @param  array<string, mixed>  $object
     * @param  array<string, string>  $keys
     * @return array<string, mixed>
     */
    public static function applyTo(SchemaContext $context, array $object, string $fqcn, array $keys = []): array
    {
        [$object, $diagnostics] = self::apply($object, $fqcn, $keys, $context->representation()->enumNaming);

        foreach ($diagnostics as $diagnostic) {
            $context->diagnostic($diagnostic);
        }

        return $object;
    }

    /**
     * `$object` with each property's declarations written to the member it publishes, plus everything
     * those declarations said that a property schema cannot hold. `$keys` maps a PHP property name to
     * the key it publishes under, for a mapper whose wire names differ from its properties.
     *
     * A property the object doesn't publish is skipped whole: a hidden one legitimately carries prose
     * nobody reads here, and diagnosing that would fire where there is nothing to do.
     *
     * @param  array<string, mixed>  $object
     * @param  array<string, string>  $keys
     * @return array{0: array<string, mixed>, 1: list<Diagnostic>}
     */
    public static function apply(array $object, string $fqcn, array $keys = [], string $enumNaming = RepresentationPolicy::DEFAULT_ENUM_NAMING): array
    {
        $published = is_array($object['properties'] ?? null) ? $object['properties'] : [];
        [$stated, $diagnostics] = self::read($fqcn, array_keys(array_filter($published, is_array(...))), $keys);

        $object = PropertyMembers::state($object, $stated, $enumNaming, $diagnostics);

        return [$object, $diagnostics];
    }

    /**
     * The reading half of {@see apply()}: what each property says, under the key it publishes, and what it said that
     * a property schema cannot hold. `$published` is every key with a schema to write to; no other property is read.
     *
     * @internal
     *
     * @param  list<string>  $published
     * @param  array<string, string>  $keys
     * @return array{0: array<string, array{description?: string, example?: mixed, enum?: array{array<array-key, mixed>, string, string}}>, 1: list<Diagnostic>}
     */
    public static function read(string $fqcn, array $published, array $keys = []): array
    {
        if (! class_exists($fqcn) || $published === []) {
            return [[], []];
        }

        // The name every diagnostic below stands a property against. `$fqcn` is whatever the caller was
        // handed, and `::class` on an ANONYMOUS class is the base name, a NUL byte, the absolute file it
        // was written in and a counter of the anonymous classes the PROCESS declared before it — none of
        // which a published diagnostic may carry ({@see ClassNames}).
        $site = ClassNames::publishable($fqcn);

        $published = array_flip($published);
        $stated = [];
        $diagnostics = [];
        foreach ((new ReflectionClass($fqcn))->getProperties() as $property) {
            $key = $keys[$property->getName()] ?? $property->getName();
            if (! isset($published[$key])) {
                continue;
            }

            // Two properties may publish under one key, where the later one wins what both say.
            $stated[$key] = array_replace($stated[$key] ?? [], self::said($property, $site, $diagnostics));
        }

        return [$stated, $diagnostics];
    }

    /**
     * What one property's declarations say. `$declaring` is the publishable class name {@see read()} resolved, so
     * the site is composed around it rather than around a raw `class-string`.
     *
     * @param  list<Diagnostic>  $diagnostics
     * @return array{description?: string, example?: mixed, enum?: array{array<array-key, mixed>, string, string}}
     */
    private static function said(ReflectionProperty $property, string $declaring, array &$diagnostics): array
    {
        $said = [];
        $site = $declaring.'::$'.$property->getName();

        $text = self::describedText($property, $site, $diagnostics);
        if ($text !== null) {
            $said['description'] = $text;
        }

        $example = self::exampleValue($property, $site, $diagnostics);
        if ($example !== null) {
            $said['example'] = $example[0];
        }

        $enum = self::all($property, Enum::class, $site, $diagnostics)[0] ?? null;
        if ($enum !== null) {
            $said['enum'] = [$enum->values, (string) $property->getType(), $site];
        }

        return $said;
    }

    /**
     * The prose one property publishes, or null when its declarations describe none — the first
     * declaration that says something a schema can hold, every rejection reported ({@see DescribedText}).
     *
     * @param  list<Diagnostic>  $diagnostics
     */
    private static function describedText(ReflectionProperty $property, string $site, array &$diagnostics): ?string
    {
        $found = null;
        foreach (self::all($property, Description::class, $site, $diagnostics) as $description) {
            $text = DescribedText::of($description, $site, "a property's description", $diagnostics);
            $found ??= $text;
        }

        return $found;
    }

    /**
     * The one example value a property publishes, wrapped so `null` and "none" stay distinguishable, or
     * null when the declarations describe none.
     *
     * A property schema holds a bare value, so only a nameless inline `value:` fits: a name, an
     * external value, a file or a target names an Example Object, which lives on a response, a request
     * body or a parameter. Two usable declarations leave the first standing, as they do on an
     * operation — source order, so nothing depends on discovery order.
     *
     * @param  list<Diagnostic>  $diagnostics
     * @return array{0: mixed}|null
     */
    private static function exampleValue(ReflectionProperty $property, string $site, array &$diagnostics): ?array
    {
        $found = null;
        foreach (self::all($property, Example::class, $site, $diagnostics) as $example) {
            $sources = (int) ($example->value !== null)
                + (int) ($example->file !== null)
                + (int) ($example->externalValue !== null);

            if ($sources !== 1) {
                $diagnostics[] = new Diagnostic(
                    severity: Severity::Warning,
                    code: 'attribute.example-unusable',
                    message: sprintf(
                        'An #[Example] on %s carries %s; it was not documented.',
                        $site,
                        $sources === 0 ? 'no value — give it a `value:`' : 'more than one value — `value:`, `file:` and `externalValue:` are alternatives',
                    ),
                    help: 'One value (`value:`, `file:` or `externalValue:`) and at most one target (`status:`, `request:` or `parameter:`) per declaration.',
                );

                continue;
            }

            $unheld = self::unheldArguments($example);
            if ($unheld !== []) {
                $diagnostics[] = self::unsupported(
                    '#[Example]',
                    $site,
                    sprintf('a property publishes one bare example value, which carries no %s', implode(', no ', $unheld)),
                    'Drop those arguments to pin the property\'s example, or move the declaration to the action, where an Example Object can carry them.',
                );

                continue;
            }

            $found ??= [$example->value];
        }

        return $found;
    }

    /**
     * The arguments a declaration names that only an Example Object has a slot for, as it names them.
     *
     * @return list<string>
     */
    private static function unheldArguments(Example $example): array
    {
        $named = [];

        foreach ([
            'name:' => $example->name !== null,
            'summary:' => $example->summary !== null,
            'description:' => $example->description !== null,
            'externalValue:' => $example->externalValue !== null,
            'file:' => $example->file !== null,
            'status:' => $example->status !== null,
            'mediaType:' => $example->mediaType !== null,
            'parameter:' => $example->parameter !== null,
            'request:' => $example->request,
        ] as $argument => $stated) {
            if ($stated) {
                $named[] = '`'.$argument.'`';
            }
        }

        return $named;
    }

    private static function unsupported(string $what, string $site, string $because, string $help): Diagnostic
    {
        return new Diagnostic(
            severity: Severity::Warning,
            code: 'attribute.property-unsupported',
            message: sprintf('The %s on %s says something a property schema cannot hold — %s; it was ignored.', $what, $site, $because),
            help: $help,
        );
    }

    /**
     * The property's declarations, on the terms {@see ClassDeclarations} states for a class's own.
     *
     * @template T of object
     *
     * @param  class-string<T>  $attribute
     * @param  list<Diagnostic>  $diagnostics
     * @return list<T>
     */
    private static function all(ReflectionProperty $property, string $attribute, string $site, array &$diagnostics): array
    {
        [$instances, $unreadable] = UnreadableAttribute::instantiate($property->getAttributes($attribute), $site);
        array_push($diagnostics, ...$unreadable);

        return $instances;
    }
}
