<?php

declare(strict_types=1);

namespace Docuccino\Core\Extensions\Schema;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Extensions\Contracts\SchemaContext;
use Docuccino\Core\Inference\ClassMetadata;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\EnumT;

/**
 * What the code that writes schemas may ask about a type the application named. Each question is answered when
 * it is asked: a declaration that cannot be read fails, or is reported, only where its answer is wanted, so
 * never gather them ahead of that.
 *
 * @phpstan-import-type MockHint from MockHints
 *
 * @internal
 */
interface NamedTypes
{
    public function isEnum(string $name): bool;

    /** Whether the enum's cases are backed by integers; false for anything that is not an enum. */
    public function isIntBacked(string $name): bool;

    /**
     * The value each case is sent as, in declaration order; empty for anything that is not an enum.
     *
     * @return list<string|int>
     */
    public function enumValues(string $name): array;

    /**
     * The case names, parallel to {@see enumValues()}.
     *
     * @return list<string>
     */
    public function enumNames(string $name): array;

    /**
     * The prose of the cases that have some, keyed by value, beside a report for each that cannot be read.
     *
     * @return array{0: array<string, string>, 1: list<Diagnostic>}
     */
    public function enumDescriptions(string $name): array;

    /**
     * The one file the enum itself is written in, which holds its cases; null for anything that is not an enum or
     * has no file. A trait it uses is not here: {@see declarationFiles()} has those.
     */
    public function enumFile(string $name): ?string;

    /**
     * Every file the type's declaration spans: its own first, then its parents' and those of every trait any of
     * them uses. Empty for a type that cannot be read.
     *
     * @return list<string>
     */
    public function declarationFiles(string $name): array;

    /**
     * The sentence the type states about itself, beside a report for each declaration a schema cannot hold.
     *
     * @return array{0: ?string, 1: list<Diagnostic>}
     */
    public function description(string $name): array;

    /** The name its component is published under. Throws where the declared one cannot be read. */
    public function componentName(string $name): string;

    /**
     * The identity its component is compared by: `id`, or `id#facet` where `$facet` names a shape that is not
     * the type's plain one, such as `request` or `simplePage`. The core splits it at the `#` again. Throws where
     * the declared one cannot be read.
     */
    public function publishedId(string $name, string $facet = ''): string;

    /**
     * A report for a declared component name or identity that cannot be read, for a caller minting no component.
     *
     * @return list<Diagnostic>
     */
    public function unreadableIdentity(string $name): array;

    /** The name as a diagnostic may print it: no path of the build machine's, which an anonymous class carries. */
    public function publishableName(string $name): string;

    /**
     * The schema of the plain value the type is sent as, null for one sent as an object or that does not say.
     *
     * @return array<string, mixed>|null
     */
    public function plainValue(string $name): ?array;

    /**
     * The types a value of this one is limited to, in the order declared, beside what the declaration names that is
     * not one. Null for a type that limits nothing, or is one of its own values.
     *
     * @return array{0: list<ClassT|EnumT>, 1: list<string>}|null
     */
    public function sealed(string $name): ?array;

    /**
     * The properties in the order they are published, hidden ones included, and the files they were read from.
     * Answered by the analyser of the build `$context` belongs to.
     */
    public function properties(string $name, SchemaContext $context): ClassMetadata;

    /**
     * The properties the type itself says to leave out. Throws where that cannot be read, since what it was written
     * to keep out would otherwise be published.
     *
     * @return list<string>
     */
    public function hiddenProperties(string $name): array;

    /** Whether the property says so of itself. */
    public function hidesProperty(string $name, string $property): bool;

    /**
     * A report for each of {@see hiddenProperties()} that none of `$considered` is, for a caller whose list is the
     * type's own declaration ({@see SchemaIdentity::unmatchedHidden()} says why no other may ask).
     *
     * @param  list<string>  $considered  every property weighed, the hidden ones included
     * @return list<Diagnostic>
     */
    public function unmatchedHidden(string $name, array $considered): array;

    /**
     * Whether a response always has the key, null where nothing says. `$initialised` is what the analyser proved
     * of the property.
     */
    public function writesProperty(string $name, string $property, ?bool $initialised): ?bool;

    /** Whether a default supplies the value when a client leaves the key out. */
    public function defaultsProperty(string $name, string $property): bool;

    /**
     * The `description` and `example` each published property is given by attribute, beside a report for each that
     * cannot be read or that a property schema cannot hold. No property but `$published` is read.
     *
     * @param  list<string>  $published
     * @return array{0: array<string, array{description?: string, example?: mixed, enum?: array{array<array-key, mixed>, string, string}}>, 1: list<Diagnostic>}
     */
    public function propertyProse(string $name, array $published): array;

    /**
     * The mock hint of each property that has one, beside a report for each that says nothing or names none of
     * `$published`. Throws where one cannot be read.
     *
     * @param  list<string>  $published
     * @return array{0: array<string, MockHint>, 1: list<Diagnostic>}
     */
    public function mockHints(string $name, array $published): array;
}
