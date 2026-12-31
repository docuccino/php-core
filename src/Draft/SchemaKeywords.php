<?php

declare(strict_types=1);

namespace Docuccino\Core\Draft;

use Docuccino\Core\Extensions\Schema\EnumDecoration;

/**
 * What the JSON Schema keywords MEAN, in the one place anything that reads a schema asks. Seven
 * questions live here: the classification {@see SchemaDraft::declareShape()} reasons over — shape,
 * refinement or annotation, and so also whether a keyword is one this model knows at all
 * ({@see knows()}, the set the diff's three decision tables are held against) — the subschema
 * position {@see SUBSCHEMA_POSITIONS} a keyword's
 * value occupies, which is what tells a reader an array there is a JSON object rather than a list,
 * which keywords a semantic DIFF may treat as a non-event ({@see ANNOTATION_ONLY}, a narrower
 * question than the first), which say nothing about the INSTANCE, so a reader deciding whether one
 * value satisfies a schema may pass over them ({@see saysNothingAboutTheInstance()}), which CONSTRAIN
 * one ({@see isRefinement()}, the set a diff owes a direction for), and what `contains`' own bounds
 * default to ({@see containsAsserts()}). Every keyword the document can carry is answered once here,
 * so no producer keeps its own copy.
 *
 * A keyword this does not know is never superseded: we do not retract what we cannot read.
 *
 * @internal
 */
final class SchemaKeywords
{
    /** A single subschema (or, in every one of these positions, a boolean schema). */
    public const string POSITION_SCHEMA = 'schema';

    /** A map of subschemas — the keys are property/pattern/`$defs` names, the values recurse. */
    public const string POSITION_SCHEMA_MAP = 'schemaMap';

    /** A list of subschemas. The only position here whose JSON value is an ARRAY. */
    public const string POSITION_SCHEMA_LIST = 'schemaList';

    /** A map of string lists — `dependentRequired` and nothing else. */
    public const string POSITION_STRING_LIST_MAP = 'stringListMap';

    /**
     * Where a keyword's value sits relative to the schema carrying it — the keyword's own contract, and
     * the only thing that can tell a reader whether an array there is a JSON object or a list. A keyword
     * named here needs no further entry anywhere; what derives from it, and why draft-07's `dependencies`
     * has no row and cannot have one, are in docs/design/uir-and-extensions.md §1 "The empty-object
     * invariant". `dependentSchemas` and `dependentRequired`, 2020-12's split of that keyword, are both here.
     *
     * @var array<string, string>
     */
    private const array SUBSCHEMA_POSITIONS = [
        'additionalItems' => self::POSITION_SCHEMA,
        'additionalProperties' => self::POSITION_SCHEMA,
        'allOf' => self::POSITION_SCHEMA_LIST,
        'anyOf' => self::POSITION_SCHEMA_LIST,
        'contains' => self::POSITION_SCHEMA,
        'contentSchema' => self::POSITION_SCHEMA,
        '$defs' => self::POSITION_SCHEMA_MAP,
        'definitions' => self::POSITION_SCHEMA_MAP,
        'dependentRequired' => self::POSITION_STRING_LIST_MAP,
        'dependentSchemas' => self::POSITION_SCHEMA_MAP,
        'else' => self::POSITION_SCHEMA,
        'if' => self::POSITION_SCHEMA,
        'items' => self::POSITION_SCHEMA,
        'not' => self::POSITION_SCHEMA,
        'oneOf' => self::POSITION_SCHEMA_LIST,
        'patternProperties' => self::POSITION_SCHEMA_MAP,
        'prefixItems' => self::POSITION_SCHEMA_LIST,
        'properties' => self::POSITION_SCHEMA_MAP,
        'propertyNames' => self::POSITION_SCHEMA,
        'then' => self::POSITION_SCHEMA,
        'unevaluatedItems' => self::POSITION_SCHEMA,
        'unevaluatedProperties' => self::POSITION_SCHEMA,
    ];

    /**
     * The keywords that say what kind of value this is, and what is inside it. A declaration states
     * its shape whole, so the ones it leaves out no longer hold — an `additionalProperties` from a
     * map inference does not describe the closed shape that replaced it.
     *
     * @var list<string>
     */
    private const array SHAPE = [
        '$ref',
        'type',
        'nullable',
        'items',
        'prefixItems',
        'additionalItems',
        'contains',
        'unevaluatedItems',
        'properties',
        'required',
        'additionalProperties',
        'patternProperties',
        'propertyNames',
        'unevaluatedProperties',
        'dependentRequired',
        'dependentSchemas',
        'allOf',
        'anyOf',
        'oneOf',
        'not',
        'if',
        'then',
        'else',
        'discriminator',
    ];

    /** The keywords whose value is one instance, and the ones whose value lists instances ({@see survivor()}). */
    private const array VALUES = ['const', 'example', 'default'];

    private const array VALUE_LISTS = ['enum', 'examples'];

    /**
     * The keywords that constrain values of a given instance type, mapped to the types they constrain
     * — a `minLength` speaks about strings and about nothing else. They survive a declaration that
     * restates their type (an inferred `format: date-time` is still true of a declared string) and go
     * when the declared shape is no longer a type they apply to. `[]` is every type, so nothing a
     * declaration can say makes them stale.
     *
     * @var array<string, list<string>>
     */
    private const array REFINEMENTS = [
        'format' => ['string', 'integer', 'number'],
        'enum' => [],
        'const' => [],
        'maxLength' => ['string'],
        'minLength' => ['string'],
        'pattern' => ['string'],
        'contentEncoding' => ['string'],
        'contentMediaType' => ['string'],
        // A subschema, but one describing the string's DECODED content rather than the string — so it
        // is type-bound like its two siblings above, not a shape claim about the value carrying it.
        'contentSchema' => ['string'],
        'multipleOf' => ['integer', 'number'],
        'maximum' => ['integer', 'number'],
        'exclusiveMaximum' => ['integer', 'number'],
        'minimum' => ['integer', 'number'],
        'exclusiveMinimum' => ['integer', 'number'],
        'maxItems' => ['array'],
        'minItems' => ['array'],
        'uniqueItems' => ['array'],
        // Bounds on how many items `contains` has to match. `contains` is a shape keyword and goes with
        // the shape; these two are array refinements in their own right, so they go the same way a
        // `minItems` does rather than surviving onto whatever replaced the array.
        'maxContains' => ['array'],
        'minContains' => ['array'],
        'maxProperties' => ['object'],
        'minProperties' => ['object'],
    ];

    /**
     * The shape keywords that speak about one instance type and are ignored beside any other — an `items`
     * says nothing about an object. Every shape keyword not named here applies whatever the type.
     *
     * @var array<string, list<string>>
     */
    private const array TYPED_SHAPE = [
        'items' => ['array'],
        'prefixItems' => ['array'],
        'additionalItems' => ['array'],
        'contains' => ['array'],
        'unevaluatedItems' => ['array'],
        'properties' => ['object'],
        'required' => ['object'],
        'additionalProperties' => ['object'],
        'patternProperties' => ['object'],
        'propertyNames' => ['object'],
        'unevaluatedProperties' => ['object'],
        'dependentRequired' => ['object'],
        'dependentSchemas' => ['object'],
    ];

    /**
     * Documentation and identity, true of the value whatever shape it turns out to have. A declared
     * body never retracts these: the description a docblock wrote, or an example an author pinned,
     * is about the field rather than about the shape that field used to have.
     *
     * @var list<string>
     */
    private const array ANNOTATIONS = [
        'x-docuccino',
        '$id',
        '$anchor',
        // The dialect the schema is written in, and a note for the schema's own readers. Neither says
        // anything about the instance, so a declared shape leaves both where it found them.
        '$schema',
        '$comment',
        '$defs',
        // Draft-07's spelling of `$defs`. A store of subschemas says nothing about the value that
        // carries it, so neither is retracted by a declared shape.
        'definitions',
        'title',
        'description',
        'default',
        'externalDocs',
        'example',
        'examples',
        'readOnly',
        'writeOnly',
        'deprecated',
    ];

    /**
     * The annotation keywords a DIFF may treat as a non-event: each says what a value means and none
     * says what it may be, so editing one moves no contract and gates nothing under any versioning
     * policy. `SchemaComparator` is the reader.
     *
     * A different question from {@see ANNOTATIONS}, which is about supersession — which standing
     * keywords a declared shape retracts — and is deliberately wider. Everything it holds and this does
     * not is here for one of three reasons. `default`, `readOnly`, `writeOnly` and `deprecated` say
     * what the server fills in, whether a value may be sent, whether it will come back and whether it
     * is being withdrawn — a generator emits different code for each. `$defs`, `definitions`, `$id` and
     * `$anchor` are the contract under another name, because a `$ref` can point at any of them. And
     * `$schema` names the dialect every keyword beside it is read in, while `x-docuccino` carries the
     * identity the diff pairs nodes BY.
     *
     * Widening this set silences a real change, so both halves of the split are pinned by dataset —
     * every member, and every one of the ten exclusions.
     *
     * @var list<string>
     */
    private const array ANNOTATION_ONLY = [
        '$comment',
        'description',
        'example',
        'examples',
        'externalDocs',
        'title',
    ];

    /** Whether changing `$keyword` alone can change nothing a client may do. {@see ANNOTATION_ONLY} */
    public static function isAnnotationOnly(string $keyword): bool
    {
        return in_array($keyword, self::ANNOTATION_ONLY, true);
    }

    /**
     * Every annotation-only keyword, so a guard reads the set rather than a second copy of it.
     *
     * @return list<string>
     */
    public static function annotationOnly(): array
    {
        return self::ANNOTATION_ONLY;
    }

    /**
     * Every supersession annotation. The exclusions {@see ANNOTATION_ONLY} reasons about are this set
     * minus that one, which is the only way a guard can see them at all — a new annotation landing in
     * neither list is a decision nobody made.
     *
     * @return list<string>
     */
    public static function annotations(): array
    {
        return self::ANNOTATIONS;
    }

    /**
     * Whether the draft model classifies `$keyword` at all — as a shape, a refinement or an annotation.
     * The three diff decision tables owe an answer for exactly the keywords this says yes to; anything
     * else a document carries is data beside the contract rather than a term nobody decided.
     */
    public static function knows(string $keyword): bool
    {
        return in_array($keyword, self::SHAPE, true)
            || array_key_exists($keyword, self::REFINEMENTS)
            || in_array($keyword, self::ANNOTATIONS, true);
    }

    /**
     * What of a schema says what kind of value it is, and what is inside it.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public static function shapeOf(array $schema): array
    {
        return array_intersect_key($schema, array_flip(self::SHAPE));
    }

    /** Whether `$keyword` constrains values of a given instance type rather than shaping or describing them. */
    public static function isRefinement(string $keyword): bool
    {
        return array_key_exists($keyword, self::REFINEMENTS);
    }

    /**
     * The instance types `$keyword` speaks about where it speaks about some types and not others — a
     * refinement's, or a typed shape keyword's. Null for a keyword that applies whatever the type, and for
     * one this does not know.
     *
     * @return non-empty-list<string>|null
     */
    public static function typesOf(string $keyword): ?array
    {
        $types = self::TYPED_SHAPE[$keyword] ?? self::REFINEMENTS[$keyword] ?? [];

        return $types === [] ? null : $types;
    }

    /**
     * Every refinement keyword, so a guard reads the set rather than a second copy of it. This is the
     * set a semantic diff owes a DIRECTION for — one unread is a tightened bound passing a release gate
     * as safe.
     *
     * @return list<string>
     */
    public static function refinements(): array
    {
        return array_keys(self::REFINEMENTS);
    }

    /**
     * Whether `$keyword` says nothing about the INSTANCE — so a reader deciding whether one value
     * satisfies a schema may pass over it rather than answer "cannot tell". `SchemaExampleFactory` is
     * that reader.
     *
     * {@see ANNOTATIONS} backs this today and the two questions are still not the same one: that set
     * answers SUPERSESSION, which standing keywords a declared shape retracts, and a keyword joining it
     * for a supersession reason while still constraining an instance would have to be answered here on
     * its own terms.
     */
    public static function saysNothingAboutTheInstance(string $keyword): bool
    {
        return in_array($keyword, self::ANNOTATIONS, true);
    }

    /**
     * How many items `contains` has to match. Absent is 1 — the keyword's own default, and what makes
     * `minContains: 0` a statement rather than a restatement.
     *
     * @param  array<string, mixed>  $schema
     */
    public static function minContains(array $schema): int
    {
        $bound = $schema['minContains'] ?? null;

        return is_int($bound) ? $bound : 1;
    }

    /**
     * The cap on how many items `contains` may match, or null where nothing caps it — which is a
     * different statement from a cap set high, and the reason this is not defaulted the way the floor is.
     *
     * @param  array<string, mixed>  $schema
     */
    public static function maxContains(array $schema): ?int
    {
        $cap = $schema['maxContains'] ?? null;

        return is_int($cap) ? $cap : null;
    }

    /**
     * Whether a `contains` in `$schema` asserts anything about the arrays it describes. Absent, it says
     * nothing; present, `minContains: 0` is the one spelling that drops the demand for a matching
     * element — but a `maxContains` beside it still bounds how many may match, which is an assertion in
     * its own right.
     *
     * Both readers of the keyword ask here rather than spelling the default out again: the example
     * factory, deciding what array it may publish, and the diff, deciding whether a `contains` arriving
     * narrows anything.
     *
     * @param  array<string, mixed>  $schema
     */
    public static function containsAsserts(array $schema): bool
    {
        return array_key_exists('contains', $schema)
            && (self::minContains($schema) >= 1 || self::maxContains($schema) !== null);
    }

    /**
     * Whether a schema states what kind of value it is — a `type`, a `$ref` whose component states it
     * instead, or a composition of alternatives, which is how a declared union (a nullable class among
     * them) is spelled. That is what makes a write a declared SHAPE rather than a patch of one keyword,
     * and so what makes anything it leaves out superseded. A description or an example on its own
     * declares no shape and therefore supersedes nothing.
     *
     * @param  array<array-key, mixed>  $schema
     */
    public static function statesShape(array $schema): bool
    {
        if (array_key_exists('type', $schema) || array_key_exists('$ref', $schema)) {
            return true;
        }

        // A list of subschemas that applies whatever the type is a composition; `prefixItems` is an array's.
        foreach (self::at(self::POSITION_SCHEMA_LIST) as $keyword) {
            if (self::typesOf($keyword) === null && array_key_exists($keyword, $schema)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What of a standing keyword survives a declared shape: `[$value]` as it stands, `[$narrowed]`, or null
     * where it is superseded ({@see isSuperseded()}). An `enum` or a `const` lists values, and a value the
     * declared type cannot hold is one the declaration says cannot be sent — left standing, `type: integer`
     * beside `enum: ["1", "2"]` is a schema no request satisfies. So an `enum` keeps the values the declared
     * type holds and goes only when none is left; a `const` it cannot hold goes. An `example`, `examples` or
     * `default` is a value too, and one the type cannot hold is no example of it. A declaration naming no
     * type its value may be — a `$ref`, or a composition with one in it — cannot be read for this, and leaves the
     * list standing.
     *
     * @param  array<string, mixed>  $declaration
     * @return array{0: mixed}|null
     */
    public static function survivor(array $declaration, string $keyword, mixed $standing): ?array
    {
        if (self::isSuperseded($keyword, $declaration)) {
            return null;
        }

        $types = self::allowedTypes($declaration);
        $list = in_array($keyword, self::VALUE_LISTS, true);
        if (array_key_exists($keyword, $declaration) || $types === [] || (! $list && ! in_array($keyword, self::VALUES, true))) {
            return [$standing];
        }

        $holds = static fn (mixed $value): bool => array_intersect(self::instanceTypes($value), $types) !== [];

        if (! $list) {
            return $holds($standing) ? [$standing] : null;
        }

        if (! is_array($standing) || ! array_is_list($standing)) {
            return [$standing];
        }

        $kept = array_values(array_filter($standing, $holds));
        if ($kept === []) {
            return null;
        }

        return [$kept === $standing ? $standing : $kept];
    }

    /**
     * What of every standing keyword survives a declared shape, keyword => {@see survivor()}'s answer — and
     * the decorations positional over an `enum` ({@see EnumDecoration::KEYS}) narrowed with it, or gone with
     * it, since a name left beside no value, or beside another value, names nothing true.
     *
     * @param  array<string, mixed>  $declaration
     * @param  array<array-key, mixed>  $standing
     * @return array<string, array{0: mixed}|null>
     */
    public static function survivors(array $declaration, array $standing): array
    {
        $out = [];
        foreach ($standing as $keyword => $value) {
            $out[(string) $keyword] = self::survivor($declaration, (string) $keyword, $value);
        }

        // `format` is of whichever type states it, and its name alone does not say which: an `email` is no integer.
        if (isset($out['format']) && ! isset($declaration['format']) && ! self::admitsFormat($declaration, $standing)) {
            $out['format'] = null;
        }

        $enum = $standing['enum'] ?? null;
        if (isset($declaration['enum']) && $declaration['enum'] !== $enum) {
            // Its own names came with it.
            $stale = array_diff_key(array_intersect_key($out, array_flip(EnumDecoration::KEYS)), $declaration);

            return [...$out, ...array_fill_keys(array_keys($stale), null)];
        }
        if (! is_array($enum) || ! array_key_exists('enum', $out) || $out['enum'] === [$enum]) {
            return $out;
        }

        $kept = $out['enum'] === null || ! is_array($out['enum'][0]) ? [] : $out['enum'][0];
        foreach (EnumDecoration::KEYS as $key) {
            if (array_key_exists($key, $out) && ! array_key_exists($key, $declaration)) {
                $out[$key] = self::decorationOf($standing[$key], array_values($enum), $kept);
            }
        }

        return $out;
    }

    /**
     * One enum decoration narrowed to the values kept: a list by position, a description map by value.
     *
     * @param  list<mixed>  $enum
     * @param  array<mixed>  $kept
     * @return array{0: mixed}|null
     */
    private static function decorationOf(mixed $decoration, array $enum, array $kept): ?array
    {
        if (is_array($decoration) && array_is_list($decoration) && count($decoration) === count($enum)) {
            $narrowed = [];
            foreach ($enum as $i => $value) {
                if (in_array($value, $kept, true)) {
                    $narrowed[] = $decoration[$i];
                }
            }

            return $narrowed === [] ? null : [$narrowed];
        }

        if (is_array($decoration) || $decoration instanceof \stdClass) {
            $keys = array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $kept);
            // Keyed by value, so a numeric value's key is an int — and a map of them reads as a list.
            $narrowed = array_filter((array) $decoration, static fn (int|string $key): bool => in_array((string) $key, $keys, true), ARRAY_FILTER_USE_KEY);

            return $narrowed === [] ? null : [array_is_list($narrowed) ? (object) $narrowed : $narrowed];
        }

        return null;
    }

    /**
     * A declared shape written over a standing schema, as arrays — {@see SchemaDraft::declareShape()} for a
     * caller holding no draft: what the declaration states wins, and of the rest only what it does not
     * supersede stays, in the place it stood.
     *
     * @param  array<string, mixed>  $declaration
     * @param  array<string, mixed>  $standing
     * @return array<string, mixed>
     */
    public static function declaredOver(array $declaration, array $standing): array
    {
        $survivors = self::statesShape($declaration) ? self::survivors($declaration, $standing) : null;

        $out = [];
        foreach ($standing as $keyword => $value) {
            $keyword = (string) $keyword;
            $survivor = $survivors === null ? [$value] : $survivors[$keyword];
            if (array_key_exists($keyword, $declaration)) {
                $out[$keyword] = $declaration[$keyword];
            } elseif ($survivor !== null) {
                $out[$keyword] = $survivor[0];
            }
        }

        return $out + $declaration;
    }

    /**
     * The JSON Schema types a value is an instance of — an integral number is both an `integer` and a
     * `number`, and an empty PHP array either container.
     *
     * @return list<string>
     */
    private static function instanceTypes(mixed $value): array
    {
        return match (true) {
            $value === null => ['null'],
            is_bool($value) => ['boolean'],
            is_int($value) => ['integer', 'number'],
            is_float($value) => floor($value) === $value ? ['integer', 'number'] : ['number'],
            is_string($value) => ['string'],
            is_array($value) && $value === [] => ['array', 'object'],
            is_array($value) => array_is_list($value) ? ['array'] : ['object'],
            default => ['object'],
        };
    }

    /**
     * Whether a standing keyword no longer describes the value once `$declaration` states its shape.
     * A keyword the declaration restates is not superseded — it is simply overwritten, on precedence,
     * like any other write.
     *
     * @param  array<string, mixed>  $declaration
     */
    public static function isSuperseded(string $keyword, array $declaration): bool
    {
        if (array_key_exists($keyword, $declaration)) {
            return false;
        }

        if (in_array($keyword, self::SHAPE, true)) {
            return true;
        }

        $constrains = self::REFINEMENTS[$keyword] ?? null;

        if ($constrains === null || $constrains === []) {
            return false;
        }

        return array_intersect($constrains, self::declaredTypes($declaration)) === [];
    }

    /**
     * Every keyword this classifies, keyword => family. The classification is the thing that goes
     * stale, so the guard that reads the canonicalizer's keyword set compares against this rather
     * than against a second copy of the list.
     *
     * @return array<string, string>
     */
    public static function classification(): array
    {
        $out = [];

        foreach (self::SHAPE as $keyword) {
            $out[$keyword] = 'shape';
        }

        foreach (array_keys(self::REFINEMENTS) as $keyword) {
            $out[$keyword] = 'refinement';
        }

        foreach (self::ANNOTATIONS as $keyword) {
            $out[$keyword] = 'annotation';
        }

        return $out;
    }

    /**
     * The subschema position `$keyword` occupies, or null where it carries no subschema at all.
     * One of the `POSITION_*` constants.
     */
    public static function positionOf(string $keyword): ?string
    {
        return self::SUBSCHEMA_POSITIONS[$keyword] ?? null;
    }

    /**
     * Every keyword whose JSON value is an OBJECT — so every keyword at which an empty PHP array is
     * the empty object rather than the empty list. That is all of them bar the list-valued
     * applicators, whose `[]` genuinely is a list.
     *
     * @return list<string>
     */
    public static function objectValued(): array
    {
        return array_keys(array_filter(
            self::SUBSCHEMA_POSITIONS,
            static fn (string $position): bool => $position !== self::POSITION_SCHEMA_LIST,
        ));
    }

    /**
     * Every keyword sitting at `$position`.
     *
     * @return list<string>
     */
    public static function at(string $position): array
    {
        return array_keys(array_filter(
            self::SUBSCHEMA_POSITIONS,
            static fn (string $candidate): bool => $candidate === $position,
        ));
    }

    /**
     * Whether the type `$declaration` states can carry the `format` `$standing` states of its own.
     *
     * @param  array<array-key, mixed>  $declaration
     * @param  array<array-key, mixed>  $standing
     */
    public static function admitsFormat(array $declaration, array $standing): bool
    {
        $types = self::allowedTypes($declaration);
        $of = self::allowedTypes($standing) ?: self::typesOf('format') ?? [];

        return $types === [] ? ! self::statesShape($standing) : array_diff(array_intersect($of, $types), ['null']) !== [];
    }

    /**
     * {@see declaredTypes()}, read off the values or the branches where no `type` says it; none where a branch says none.
     *
     * @param  array<array-key, mixed>  $schema
     * @return list<string>
     */
    private static function allowedTypes(array $schema): array
    {
        $values = isset($schema['const']) ? [$schema['const']] : $schema['enum'] ?? null;
        $branches = $schema['anyOf'] ?? $schema['oneOf'] ?? [];
        $each = is_array($values)
            ? array_map(self::instanceTypes(...), array_values($values))
            : array_map(static fn (mixed $branch): array => is_array($branch) ? self::allowedTypes($branch) : [], is_array($branches) ? array_values($branches) : []);

        return self::declaredTypes($schema) ?: (in_array([], $each, true) ? [] : array_values(array_unique(array_merge(...$each))));
    }

    /**
     * The instance types a declaration says its value may be. A `$ref` names no type of its own here
     * — the component it points at carries the whole shape — so every type-bound refinement beside it
     * is stale, which is the same answer an unreadable `type` gets.
     *
     * @param  array<array-key, mixed>  $declaration
     * @return list<string>
     */
    private static function declaredTypes(array $declaration): array
    {
        $type = $declaration['type'] ?? null;

        if (is_string($type)) {
            return [$type];
        }

        if (is_array($type)) {
            return array_values(array_filter($type, 'is_string'));
        }

        return [];
    }
}
