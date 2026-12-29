<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

/**
 * Reads a `parameter` fact. A part that says who sends what has to be readable or the fact is left out; one
 * that only describes the parameter is left out alone.
 *
 * @internal
 */
final class ParameterFactReader
{
    /** @param  array<array-key, mixed>  $fact */
    public static function read(array $fact, string $at, ValueReader $reader): ?ParameterFact
    {
        $reader->reportUnread($fact, [...FactReader::MEMBERS, 'name', 'type', 'presence', 'description', 'default', 'constraints'], $at);

        $in = $reader->oneOf($fact, 'affects', ['query'], $at);
        $name = $reader->text($fact, 'name', $at);
        $scalar = self::scalar($fact['type'] ?? null, $at.'.type', $reader);
        $presence = $reader->oneOf($fact, 'presence', ['required', 'optional'], $at);
        $by = $reader->contribution($fact, $at);

        if ($in === null || $name === null || $scalar === null || $presence === null || $by === null) {
            return null;
        }

        $description = $fact['description'] ?? null;
        if (array_key_exists('description', $fact) && ! is_string($description)) {
            $reader->report($at.'.description', 'is not text');
        }

        $default = $fact['default'] ?? null;
        if (array_key_exists('default', $fact) && ($scalar !== 'int' || ! is_int($default))) {
            $reader->report($at.'.default', 'is not one this reads, which is a whole number for an int');
            $default = null;
        }

        [$notes, $bounds] = array_key_exists('constraints', $fact)
            ? self::constraints($fact['constraints'], $scalar, $at.'.constraints', $reader)
            : [[], []];

        return new ParameterFact(
            in: $in,
            name: $name,
            scalar: $scalar,
            required: $presence === 'required',
            by: $by,
            description: is_string($description) ? $description : null,
            notes: $notes,
            default: is_int($default) ? $default : null,
            minimum: $bounds['minimum'] ?? null,
            maximum: $bounds['maximum'] ?? null,
        );
    }

    /** @return 'string'|'int'|null */
    private static function scalar(mixed $value, string $at, ValueReader $reader): ?string
    {
        $type = $reader->object($value, $at);
        if ($type === null || $reader->oneOf($type, 'kind', ['scalar'], $at) === null) {
            return null;
        }

        $reader->reportUnread($type, ['kind', 'scalar'], $at);

        return $reader->oneOf($type, 'scalar', ['string', 'int'], $at);
    }

    /**
     * The notes among a parameter's constraints, and an int's bounds. Any other constraint is left out,
     * which widens what the document says is accepted and so stays true.
     *
     * @param  'string'|'int'  $scalar
     * @return array{list<string>, array{minimum?: int, maximum?: int}}
     */
    private static function constraints(mixed $value, string $scalar, string $at, ValueReader $reader): array
    {
        $notes = [];
        $bounds = [];
        foreach ($reader->list($value, $at) as $index => $item) {
            $constraint = $reader->object($item, "{$at}[{$index}]");
            if ($constraint === null) {
                continue;
            }

            $is = $constraint['is'] ?? null;
            $note = $constraint['note'] ?? null;
            $bound = $constraint['value'] ?? null;
            if ($is === 'note' && is_string($note) && preg_match('/\S/u', $note) === 1) {
                $reader->reportUnread($constraint, ['is', 'note'], "{$at}[{$index}]");
                $notes[] = $note;
            } elseif (($is === 'minimum' || $is === 'maximum') && $scalar === 'int' && is_int($bound)) {
                $reader->reportUnread($constraint, ['is', 'value'], "{$at}[{$index}]");
                if (isset($bounds[$is])) {
                    $reader->report("{$at}[{$index}]", "states a second `{$is}`, so the first stands");
                } else {
                    $bounds[$is] = $bound;
                }
            } else {
                $reader->report("{$at}[{$index}]", 'is not a constraint this reads');
            }
        }

        return [$notes, $bounds];
    }
}
