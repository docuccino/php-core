<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Document\BlankAsNull;
use Docuccino\Core\Draft\DescriptionAppender;
use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Extensions\Schema\SchemaUnion;

/**
 * Reads the fields of an object, and what a field and a parameter both say of a value. A part that decides what a field
 * takes has to be readable or the object is not; without any other part the field only says less.
 *
 * @internal
 */
final class FieldReader
{
    private const array MEMBERS = ['name', 'type', 'presence', 'nullable', 'constraints', 'blankAsNull', 'default', 'examples', 'deprecated', 'description', 'source'];

    /** What says which values a schema takes. One without any of them takes anything. */
    public const array SAYS_WHAT_IT_TAKES = ['type' => true, '$ref' => true, 'anyOf' => true, 'allOf' => true];

    /** A bundle says that a blank is null and not which strings are blank. An empty one is, wherever any is. */
    private const string BLANK = '^$';

    private const string OF_OTHER = 'is about null, which the type it names may take, so the field has to say `nullable` itself';

    /**
     * The schema of an object with these fields, or null where one of them cannot be read.
     *
     * @param  callable(mixed, string): (array<string, mixed>|null)  $type  what reads the type of a field
     * @return array<string, mixed>|null
     */
    public static function object(mixed $fields, string $at, ValueReader $reader, callable $type): ?array
    {
        $required = [];
        $properties = [];
        $read = $reader->items($fields, $at, static function (mixed $sent, string $at) use ($reader, $type, &$required, &$properties): ?true {
            $field = $reader->object($sent, $at);
            // A member that is not read may say the field takes more.
            if ($field === null || ! $reader->reportUnread($field, self::MEMBERS, $at)) {
                return null;
            }

            $name = $reader->text($field, 'name', $at);
            $schema = $type($field['type'] ?? null, $at.'.type');
            $presence = $reader->oneOf($field, 'presence', ['required', 'optional', 'unknown'], $at);
            $nullable = $reader->flag($field, 'nullable', $at);
            if ($name === null || $schema === null || $presence === null || ($nullable === null && array_key_exists('nullable', $field))) {
                return null;
            }
            if (isset($properties[$name])) {
                $reader->report($at.'.name', 'is the name of a second field');

                return null;
            }

            $properties[$name] = $reader->sayingLess(static fn (): array => self::described($schema, $field, $nullable === true, $at, $reader));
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
     * The type of a field with everything else that is said of it.
     *
     * @param  array<string, mixed>  $type
     * @param  array<array-key, mixed>  $field
     * @return array<string, mixed>
     */
    private static function described(array $type, array $field, bool $nullable, string $at, ValueReader $reader): array
    {
        ['schema' => $limited, 'format' => $format, 'notes' => $notes, 'paraphrased' => $paraphrased] = self::limited($type, $field, 'constraints', $at, $reader);
        $limited += $format === null ? [] : ['format' => $format];
        $schema = $nullable ? self::orNull($limited) : $limited;
        $takesNull = self::orNull($schema) === $schema;
        $isOther = ! $takesNull && ComponentNames::references($limited) !== [] && ! isset($limited['type']);

        $description = $reader->optionalProse($field, 'description', $at);
        // One that says a note already, in other words, is not told it twice.
        foreach ($description === null ? [...$notes, ...$paraphrased] : $notes as $note) {
            $description = DescriptionAppender::joined($description, $note);
        }
        if ($description !== null) {
            $schema['description'] = $description;
        }

        if (array_key_exists('default', $field) && self::isShallow($field['default'], $at.'.default', $reader)) {
            $default = $field['default'];
            // It is held to the limits too, as a field is published as it is read here.
            if ($default === null ? $takesNull : FactType::accepts($limited, $default)) {
                $schema['default'] = $default;
            } else {
                $reader->report($at.'.default', $default === null && $isOther ? self::OF_OTHER : 'is no value the field takes');
            }
        }
        $example = self::example($field, $at, $reader);
        if ($example !== null && self::isShallow($example, $at.'.examples[0]', $reader)) {
            $schema['example'] = $example;
        }
        if (array_key_exists('source', $field)) {
            $reader->source($field['source'], $at.'.source');
        }
        if ($reader->flag($field, 'deprecated', $at) === true) {
            $schema['deprecated'] = true;
        }

        if ($reader->flag($field, 'blankAsNull', $at) !== true) {
            return $schema;
        }
        if ($isOther) {
            $reader->report($at.'.blankAsNull', self::OF_OTHER);
        }

        // Where null is refused so is a blank, and the type says all there is to say.
        return $takesNull ? BlankAsNull::onto($schema, self::BLANK) : $schema;
    }

    /** Whether a value nests little enough to go inside a type, which is left out where it nests too deep. */
    private static function isShallow(mixed $value, string $at, ValueReader $reader): bool
    {
        $isShallow = ! TypeReader::nestsPast([$value], TypeReader::MAX_NESTING);
        if (! $isShallow) {
            $reader->report($at, 'nests more than '.TypeReader::MAX_NESTING.' deep');
        }

        return $isShallow;
    }

    /**
     * The same schema, taking null too.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private static function orNull(array $schema): array
    {
        $null = ['type' => 'null'];
        $members = $schema['anyOf'] ?? null;

        return match (true) {
            // Nothing in it says what is taken, so anything is.
            array_intersect_key($schema, self::SAYS_WHAT_IT_TAKES) === [] => $schema,
            is_array($members) => in_array($null, $members, true) ? $schema : [...$schema, 'anyOf' => [...$members, $null]],
            // Its list of values refuses null, whatever its type says.
            SchemaUnion::valuesRefuseNull($schema) => ['anyOf' => [$schema, $null]],
            default => SchemaUnion::nullable($schema),
        };
    }

    /**
     * A schema with the constraints that `$member` states beside its type. A `format` comes back apart, for the caller to set beside
     * the one the type may have, and so do the notes, which go in the description.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<array-key, mixed>  $said  the members of whatever states them
     * @param  'constraints'|'itemConstraints'  $member
     * @return array{schema: array<string, mixed>, format: string|null, notes: list<string>, paraphrased: list<string>}
     */
    public static function limited(array $schema, array $said, string $member, string $at, ValueReader $reader): array
    {
        $constraints = array_key_exists($member, $said) ? $reader->list($said[$member], "{$at}.{$member}") : [];
        $notes = [];
        $paraphrased = [];
        $format = null;
        foreach ($constraints as $index => $item) {
            $where = "{$at}.{$member}[{$index}]";
            $constraint = $reader->object($item, $where);
            if ($constraint === null) {
                continue;
            }

            $is = $constraint['is'] ?? null;
            if ($is === 'note' && is_string($constraint['note'] ?? null) && preg_match('/\S/u', $constraint['note']) === 1) {
                $reader->reportUnread($constraint, ['is', 'note', 'inDescription'], $where);
                if ($reader->flag($constraint, 'inDescription', $where) === true) {
                    $paraphrased[] = $constraint['note'];
                } else {
                    $notes[] = $constraint['note'];
                }
            } elseif ($is === 'format' && $format === null) {
                $reader->reportUnread($constraint, ['is', 'value'], $where);
                // Empty is one an author can declare, and it is published over what was found.
                $format = ($constraint['value'] ?? null) === '' ? '' : $reader->text($constraint, 'value', $where);
            } else {
                $schema = FactType::constrained($schema, $constraint, $where, $reader);
            }
        }

        return ['schema' => $schema, 'format' => $format, 'notes' => $notes, 'paraphrased' => $paraphrased];
    }

    /**
     * The one example that is published of what `examples` lists.
     *
     * @param  array<array-key, mixed>  $said
     */
    public static function example(array $said, string $at, ValueReader $reader): mixed
    {
        $examples = array_key_exists('examples', $said) ? $reader->list($said['examples'], $at.'.examples') : [];
        if (count($examples) > 1) {
            $reader->report($at.'.examples', 'has more than one, and only the first is read');
        }

        if ($examples !== [] && $examples[0] === null) {
            $reader->report($at.'.examples[0]', 'is null, which cannot be published here');
        }

        return $examples[0] ?? null;
    }
}
