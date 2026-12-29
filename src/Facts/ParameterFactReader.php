<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Draft\SchemaKeywords;
use Docuccino\Core\Patch\Layer;

/**
 * Reads a `parameter` fact. A part that says who sends what has to be readable or the fact is left out; one
 * that only describes the parameter is left out alone.
 *
 * @internal
 */
final class ParameterFactReader
{
    private const array MEMBERS = ['name', 'type', 'schema', 'presence', 'description', 'default', 'defaultUnchecked', 'examples', 'keys', 'binding', 'constraints'];

    /** What may be a header's name, which is a token of RFC 9110. */
    private const string TOKEN = '/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/';

    /** @param  array<array-key, mixed>  $fact */
    public static function read(array $fact, string $at, ValueReader $reader): ?ParameterFact
    {
        $reader->reportUnread($fact, [...FactReader::MEMBERS, ...self::MEMBERS], $at);

        $in = $reader->oneOf($fact, 'affects', ['path', 'query', 'header', 'cookie'], $at);
        $name = $reader->text($fact, 'name', $at);
        $literal = array_key_exists('schema', $fact);
        $typed = $literal || array_key_exists('type', $fact);
        $schema = match (true) {
            $literal => TypeReader::literal($fact['schema'], $at.'.schema', $reader),
            $typed => FactType::read($fact['type'], $at.'.type', $reader),
            default => null,
        };
        $presence = array_key_exists('presence', $fact) ? $reader->oneOf($fact, 'presence', ['required', 'optional'], $at) : null;
        $by = $reader->contribution($fact, $at);

        if ($in === null || $name === null || $by === null || ($typed && $schema === null) || ($presence === null && array_key_exists('presence', $fact))) {
            return null;
        }
        if ($literal && array_key_exists('type', $fact)) {
            $reader->report($at, 'has a `type` and a `schema`, which may say two things');

            return null;
        }
        if ($in === 'header' && preg_match(self::TOKEN, $name) !== 1) {
            $reader->report($at.'.name', 'is not a name a header can have');

            return null;
        }
        if ($in === 'path' && $presence === 'optional') {
            $reader->report($at.'.presence', 'is `optional`, and a path always has all its parameters');

            return null;
        }

        $constraints = array_key_exists('constraints', $fact) ? $reader->list($fact['constraints'], $at.'.constraints') : [];
        $notes = [];
        $paraphrased = [];
        $format = null;
        foreach ($constraints as $index => $item) {
            $where = "{$at}.constraints[{$index}]";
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
                $format = $reader->text($constraint, 'value', $where);
            } else {
                $schema = FactType::constrained($schema ?? [], $constraint, $where, $reader);
            }
        }

        return new ParameterFact(
            in: $in,
            name: $name,
            schema: $typed ? $schema : null,
            required: $presence === null ? null : $presence === 'required',
            by: $by,
            description: $reader->optionalProse($fact, 'description', $at),
            notes: $notes,
            default: self::default($fact, $schema ?? [], $by->layer === Layer::Attribute, $at, $reader),
            format: $format,
            example: self::example($fact, $at, $reader),
            paraphrased: $paraphrased,
            bracketed: self::bracketed($fact, $in, $at, $reader),
            binding: self::binding($fact, $in, $at, $reader),
            defaultUnchecked: $reader->flag($fact, 'defaultUnchecked', $at) === true,
        );
    }

    /**
     * What an author declared is published as they said it, so it is held to no type here.
     *
     * @param  array<array-key, mixed>  $fact
     * @param  array<string, mixed>  $schema
     */
    private static function default(array $fact, array $schema, bool $declared, string $at, ValueReader $reader): mixed
    {
        if (! array_key_exists('default', $fact)) {
            return null;
        }

        if ($fact['default'] === null || (! $declared && SchemaKeywords::survivor($schema, 'default', $fact['default']) === null)) {
            $reader->report($at.'.default', 'is no value of the type');

            return null;
        }

        return $fact['default'];
    }

    /** @param  array<array-key, mixed>  $fact */
    private static function example(array $fact, string $at, ValueReader $reader): mixed
    {
        $examples = array_key_exists('examples', $fact) ? $reader->list($fact['examples'], $at.'.examples') : [];
        if (count($examples) > 1) {
            $reader->report($at.'.examples', 'has more than one, and only the first is read');
        }

        return $examples[0] ?? null;
    }

    /** @param  array<array-key, mixed>  $fact */
    private static function bracketed(array $fact, string $in, string $at, ValueReader $reader): bool
    {
        if (! array_key_exists('keys', $fact)) {
            return false;
        }
        if ($in !== 'query') {
            $reader->report($at.'.keys', 'is read of a query parameter alone');

            return false;
        }

        return $reader->oneOf($fact, 'keys', ['brackets'], $at) !== null;
    }

    /**
     * @param  array<array-key, mixed>  $fact
     * @return array{key?: string, scopedTo?: string, withTrashed?: true}|null
     */
    private static function binding(array $fact, string $in, string $at, ValueReader $reader): ?array
    {
        if (! array_key_exists('binding', $fact)) {
            return null;
        }
        if ($in !== 'path') {
            $reader->report($at.'.binding', 'is read of a path parameter alone');

            return null;
        }

        $binding = $reader->object($fact['binding'], $at.'.binding');
        if ($binding === null) {
            return null;
        }

        $reader->reportUnread($binding, ['key', 'scopedTo', 'withTrashed'], $at.'.binding');
        $key = $reader->optionalText($binding, 'key', $at.'.binding');
        $scopedTo = $reader->optionalText($binding, 'scopedTo', $at.'.binding');
        $read = [];
        if ($key !== null) {
            $read['key'] = $key;
        }
        if ($scopedTo !== null) {
            $read['scopedTo'] = $scopedTo;
        }
        if ($reader->flag($binding, 'withTrashed', $at.'.binding') === true) {
            $read['withTrashed'] = true;
        }

        return $read === [] ? null : $read;
    }
}
