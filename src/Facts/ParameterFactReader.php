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
    private const array MEMBERS = ['name', 'memberOf', 'keyOptional', 'group', 'type', 'schema', 'presence', 'description', 'default', 'defaultUnchecked', 'examples', 'keys', 'delimiter', 'binding', 'constraints'];

    /** What is said of a parameter that a request sends a value for, which a group is not. */
    private const array OF_ONE = ['memberOf', 'type', 'schema', 'default', 'defaultUnchecked', 'examples', 'keys', 'delimiter'];

    /** @param  array<array-key, mixed>  $fact */
    public static function read(array $fact, string $at, ValueReader $reader): ?ParameterFact
    {
        $reader->reportUnread($fact, [...FactReader::MEMBERS, ...self::MEMBERS], $at);

        $in = $reader->oneOf($fact, 'affects', ['path', 'query', 'header', 'cookie'], $at);
        $name = $reader->text($fact, 'name', $at);
        $memberOf = array_key_exists('memberOf', $fact) ? $reader->text($fact, 'memberOf', $at) : null;
        $literal = array_key_exists('schema', $fact);
        $typed = $literal || array_key_exists('type', $fact);
        $schema = match (true) {
            $literal => TypeReader::literal($fact['schema'], $at.'.schema', $reader),
            $typed => FactType::read($fact['type'], $at.'.type', $reader),
            default => null,
        };
        $schema = $schema === null ? null : TypeReader::forDraft($schema, $at.'.schema', $reader);
        $presence = array_key_exists('presence', $fact) ? $reader->oneOf($fact, 'presence', ['required', 'optional'], $at) : null;
        $by = $reader->contribution($fact, $at);

        if ($in === null || $name === null || $by === null || ($typed && $schema === null)
            || ($presence === null && array_key_exists('presence', $fact)) || ($memberOf === null && array_key_exists('memberOf', $fact))) {
            return null;
        }
        if ($literal && array_key_exists('type', $fact)) {
            $reader->report($at, 'has a `type` and a `schema`, which may say two things');

            return null;
        }
        $group = $reader->flag($fact, 'group', $at) === true;
        foreach (['memberOf' => $memberOf !== null, 'group' => $group] as $member => $said) {
            if ($said && $in !== 'query') {
                $reader->report("{$at}.{$member}", 'is read of a query parameter alone');

                return null;
            }
        }
        if ($group && array_intersect_key($fact, array_flip(self::OF_ONE)) !== []) {
            $reader->report($at.'.group', 'is said of what has a value of its own, and only its members have one');

            return null;
        }
        if (! ParameterFact::canBeNamed($in, $name)) {
            $reader->report($at.'.name', 'is not a name a header can have');

            return null;
        }
        if ($in === 'path' && $presence === 'optional') {
            $reader->report($at.'.presence', 'is `optional`, and a path always has all its parameters');

            return null;
        }

        $unchecked = $reader->flag($fact, 'defaultUnchecked', $at) === true;
        // Nothing holds a member's default to its limits later on, so it is held to them here.
        $held = $unchecked && $memberOf !== null;
        if ($held) {
            $reader->report($at.'.defaultUnchecked', 'is read of a whole parameter alone');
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
                // Empty is one an author can declare, and it is published over what was found.
                $format = ($constraint['value'] ?? null) === '' ? '' : $reader->text($constraint, 'value', $where);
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
            default: self::default($fact, $schema ?? [], $by->layer === Layer::Attribute, $held, $at, $reader),
            format: $format,
            example: self::example($fact, $at, $reader),
            paraphrased: $paraphrased,
            bracketed: self::sent($fact, 'keys', 'brackets', $in, $at, $reader),
            binding: self::binding($fact, $in, $at, $reader),
            defaultUnchecked: $unchecked && ! $held,
            commaSeparated: self::sent($fact, 'delimiter', ',', $in, $at, $reader),
            memberOf: $memberOf,
            keyOptional: self::keyOptional($fact, $at, $reader),
            group: $group,
        );
    }

    /**
     * What an author declared is published as they said it, so it is held to no type here.
     *
     * @param  array<array-key, mixed>  $fact
     * @param  array<string, mixed>  $schema
     */
    private static function default(array $fact, array $schema, bool $declared, bool $held, string $at, ValueReader $reader): mixed
    {
        if (! array_key_exists('default', $fact)) {
            return null;
        }

        if ($fact['default'] === null || (! $declared && SchemaKeywords::survivor($schema, 'default', $fact['default']) === null)) {
            $reader->report($at.'.default', 'is no value of the type');

            return null;
        }
        if ($held && ! FactType::accepts($schema, $fact['default'])) {
            $reader->report($at.'.default', 'is past the limits of the type');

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

        if ($examples !== [] && $examples[0] === null) {
            $reader->report($at.'.examples[0]', 'is null, which cannot be published here');
        }

        return $examples[0] ?? null;
    }

    /**
     * Whether a member that says how the parts of a parameter are sent says the one way that is read.
     *
     * @param  array<array-key, mixed>  $fact
     */
    private static function sent(array $fact, string $member, string $way, string $in, string $at, ValueReader $reader): bool
    {
        if (! array_key_exists($member, $fact)) {
            return false;
        }
        if ($in !== 'query' || ($member === 'keys' && array_key_exists('memberOf', $fact))) {
            $reader->report("{$at}.{$member}", $in === 'query' ? 'is read of a whole parameter alone' : 'is read of a query parameter alone');

            return false;
        }

        return $reader->oneOf($fact, $member, [$way], $at) !== null;
    }

    /** @param  array<array-key, mixed>  $fact */
    private static function keyOptional(array $fact, string $at, ValueReader $reader): bool
    {
        $optional = $reader->flag($fact, 'keyOptional', $at) === true;
        if ($optional && ! array_key_exists('memberOf', $fact)) {
            $reader->report($at.'.keyOptional', 'is read of one key of a parameter alone');
        }

        return $optional && array_key_exists('memberOf', $fact);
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
