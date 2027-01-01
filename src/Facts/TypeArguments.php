<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Draft\SchemaKeywords;
use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Identity\IdentityGenerator;
use Docuccino\Core\Support\Arr;
use Docuccino\Core\Support\Json;
use Docuccino\Core\Support\JsonValue;

/**
 * Tells the instances of a generic type apart by their arguments: what each counts as in an id, and how it reads in a
 * name. An instance waits for the ones its arguments name, so nothing here turns on the order types were sent in.
 *
 * @internal
 */
final class TypeArguments
{
    /** How many segments of a namespace an argument may gain before a name falls back to its hash. */
    private const int MAX_GAINED = 8;

    private const array WORDS = ['string' => 'String', 'integer' => 'Integer', 'number' => 'Number', 'boolean' => 'Boolean', 'null' => 'Null'];

    /** What a schema says that changes neither the JSON nor what is accepted, as anything under `x-` does not. */
    private const array SAID_BESIDE = ['description', 'example', 'default', 'deprecated'];

    /** @var array<string, string> the id each type counts as, by key */
    private array $idOf = [];

    /** @var array<string, string> the key of the type each id stands for: the first, where several have it */
    private array $keyOf = [];

    /** @param  array<array-key, TypeDeclaration>  $types */
    private function __construct(private array $types, private readonly IdentityGenerator $ids) {}

    /**
     * The types with the arguments of each instance worked out, and without any whose arguments are not known. Each id
     * has one type: another that says the same of the JSON is taken for the first by key, and any other is left out.
     *
     * @param  array<array-key, TypeDeclaration>  $types  in key order
     * @return array<array-key, TypeDeclaration>
     */
    public static function resolved(array $types, ValueReader $reader): array
    {
        $waitsFor = $waiting = $ready = [];
        foreach ($types as $key => $type) {
            if ($type->arguments === []) {
                continue;
            }
            $waitsFor[$key] = 0;
            foreach (array_unique(array_map(TypeReferences::keyOf(...), ComponentNames::references(['allOf' => $type->arguments]))) as $argument) {
                if (isset($types[$argument]) && $types[$argument]->arguments !== []) {
                    $waitsFor[$key]++;
                    $waiting[$argument][] = $key;
                }
            }
            if ($waitsFor[$key] === 0) {
                $ready[] = $key;
            }
        }

        $known = new self($types, new IdentityGenerator);
        foreach (array_diff_key($types, $waitsFor) as $key => $type) {
            $known->stands((string) $key, $type);
        }
        $problems = array_fill_keys(array_keys($waitsFor), 'has `arguments` that never end, so the type is left out');
        for ($i = 0; $i < count($ready); $i++) {
            $key = $ready[$i];
            $problems[$key] = $known->resolve($key);
            foreach ($waiting[$key] ?? [] as $next) {
                if (--$waitsFor[$next] === 0) {
                    $ready[] = $next;
                }
            }
        }

        foreach (array_filter($problems, is_string(...)) as $key => $problem) {
            $reader->report("types.{$key}", $problem);
            unset($known->types[$key]);
        }

        return $known->oneEach($reader);
    }

    /** @return array<array-key, TypeDeclaration> */
    private function oneEach(ValueReader $reader): array
    {
        $first = $counted = [];
        foreach ($this->types as $key => $type) {
            $id = $type->id();
            if ($id === null) {
                continue;
            }

            $first[$id] ??= $key;
            if ($first[$id] === $key) {
                continue;
            }

            $kept = $this->types[$first[$id]];
            $counted[$id] ??= $this->counted($kept->schema);
            if (! JsonValue::same($this->counted($type->schema), $counted[$id])) {
                $reader->report("types.{$key}", 'has the identity'.($type->arguments === [] ? '' : ', arguments')." and view of types.{$first[$id]}, which stands");
                unset($this->types[$key]);

                continue;
            }
            if ($type->component !== $kept->component) {
                $reader->report("types.{$key}", "asks for the name `{$type->component}`, and is one type with types.{$first[$id]}, which has the name `{$kept->component}`");
            }
            $this->types[$key] = $kept;
        }

        return $this->types;
    }

    /** Works out one instance, or answers why it cannot be. */
    private function resolve(int|string $key): ?string
    {
        $type = $this->types[$key];
        $counted = [];
        foreach ($type->arguments as $index => $argument) {
            $isKnown = true;
            $counted[] = $this->counted($argument, $isKnown);
            // Past that depth two that differ may be written alike.
            if (! $isKnown || TypeReader::nestsPast($counted[$index], TypeReader::MAX_NESTING)) {
                unset($this->types[$key]);

                return "has `arguments[{$index}]`, which is not known all the way down or nests too deep, so the type is left out";
            }
        }

        $names = [];
        for ($gained = 0; $gained <= self::MAX_GAINED; $gained++) {
            $name = implode('', array_map(fn (array $argument): string => $this->word($argument, $gained), $counted)).$type->name;
            if (strlen($name) > ValueReader::MAX_SPELLING || $name === end($names)) {
                break;
            }
            $names[] = $name;
        }
        $this->types[$key] = $type->instance(array_map(Json::stable(...), $counted), $names);
        $this->stands((string) $key, $this->types[$key]);

        return null;
    }

    /** Has the id of a type stand for it. No name is made of the id before every type that has it was here. */
    private function stands(string $key, TypeDeclaration $type): void
    {
        if ($type->identity === null) {
            return;
        }

        $id = $this->idOf[$key] = $this->ids->namedSchemaId($type->of(), $type->counted);
        if (strcmp($key, $this->keyOf[$id] ?? $key) <= 0) {
            $this->keyOf[$id] = $key;
        }
    }

    /**
     * What of a schema changes the JSON or what is accepted, spelled one way whatever order it came in. A type counts as
     * its id, so what an instance is made of stays as short as it was sent.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  bool  $isKnown  made false by a part that accepts anything, or that names a type with no id
     * @return array<string, mixed>
     */
    private function counted(array $schema, bool &$isKnown = true): array
    {
        // One type that may also be null has two spellings, unless a list of its values refuses null.
        $type = $schema['type'] ?? null;
        if (is_array($type) && count($type) === 2 && $type[1] === 'null' && ! isset($schema['enum'])) {
            $schema = ['anyOf' => [[...$schema, 'type' => $type[0]], ['type' => 'null']]];
        }

        $isKnown = $isKnown && array_intersect_key($schema, FieldReader::SAYS_WHAT_IT_TAKES) !== [];
        $counted = [];
        foreach (Arr::stringKeyed($schema) as $keyword => $value) {
            if (in_array($keyword, self::SAID_BESIDE, true) || str_starts_with((string) $keyword, 'x-')) {
                continue;
            }

            $position = SchemaKeywords::positionOf((string) $keyword);
            $counted[$keyword] = match (true) {
                $keyword === '$ref' && is_string($value) => $this->id($value, $isKnown),
                $position === null && in_array($keyword, ['required', 'enum'], true) && is_array($value) => self::sorted($value),
                $position === null || ! is_array($value) => $value,
                $position === SchemaKeywords::POSITION_SCHEMA => $this->counted($value, $isKnown),
                default => $this->each($value, $isKnown),
            };
        }
        if (is_array($counted['allOf'] ?? null)) {
            $counted['allOf'] = self::sorted($counted['allOf']);
        }
        if (is_array($counted['anyOf'] ?? null)) {
            // One of two, or of a third and null, is one of three. One of one is that one.
            $counted['anyOf'] = self::sorted(array_merge(...array_map(static fn (mixed $member): array => is_array($member) && array_keys($member) === ['anyOf'] && is_array($member['anyOf']) ? $member['anyOf'] : [$member], array_values($counted['anyOf']))));
            if (array_keys($counted) === ['anyOf'] && count($counted['anyOf']) === 1 && is_array($counted['anyOf'][0])) {
                return Arr::stringKeyed($counted['anyOf'][0]);
            }
        }
        ksort($counted, SORT_STRING);

        return $counted;
    }

    /**
     * @param  array<array-key, mixed>  $schemas
     * @return array<array-key, mixed>
     */
    private function each(array $schemas, bool &$isKnown): array
    {
        foreach ($schemas as $at => $schema) {
            $schemas[$at] = is_array($schema) ? $this->counted($schema, $isKnown) : $schema;
        }
        if (! array_is_list($schemas)) {
            ksort($schemas, SORT_STRING);
        }

        return $schemas;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<mixed>
     */
    private static function sorted(array $values): array
    {
        $byText = [];
        foreach ($values as $value) {
            $byText[Json::stable([$value])] = $value;
        }
        ksort($byText, SORT_STRING);

        return array_values($byText);
    }

    /** The id of the type a reference names, or the reference where it has none to be known by. */
    private function id(string $reference, bool &$isKnown): string
    {
        $id = $this->idOf[TypeReferences::keyOf($reference)] ?? null;
        $isKnown = $isKnown && $id !== null;

        return $id ?? $reference;
    }

    /**
     * How a type reads in a name. It is read off what the type counts as, so one id never has two names. Each type with
     * a name gains `$gained` segments of namespace.
     *
     * @param  array<array-key, mixed>  $counted
     */
    private function word(array $counted, int $gained): string
    {
        $type = is_array($counted['type'] ?? null) ? $counted['type'][0] ?? null : $counted['type'] ?? null;
        $inner = $counted['items'] ?? $counted['additionalProperties'] ?? null;

        return match (true) {
            is_string($counted['$ref'] ?? null) => $this->nameOf($this->types[$this->keyOf[$counted['$ref']]], $gained),
            is_array($counted['anyOf'] ?? null) => $this->words($counted['anyOf'], 'Or', $gained),
            is_array($counted['allOf'] ?? null) => $this->words($counted['allOf'], 'And', $gained),
            is_string($counted['const'] ?? null) => ucfirst($counted['const']),
            array_key_exists('const', $counted) => ucfirst(Json::stable($counted['const'])),
            is_array($inner) => $this->word($inner, $gained).($type === 'array' ? 'List' : 'Map'),
            default => self::WORDS[is_string($type) ? $type : ''] ?? 'Object',
        };
    }

    /**
     * Several in the order of the alphabet, and null after them.
     *
     * @param  array<array-key, mixed>  $members
     */
    private function words(array $members, string $between, int $gained): string
    {
        $words = array_map(fn (mixed $member): string => $this->word(is_array($member) ? $member : [], $gained), $members);
        usort($words, static fn (string $a, string $b): int => [$a === 'Null', $a] <=> [$b === 'Null', $b]);

        return implode($between, $words);
    }

    /** An instance is told apart by its own arguments first, so they gain what they can before its namespace shows. */
    private function nameOf(TypeDeclaration $type, int $gained): string
    {
        $names = [$type->component, ...$type->longer];
        $own = max(0, $gained - count($type->longer));

        return implode('', $own === 0 ? [] : array_slice($type->namespace, -$own))
            .ComponentNames::stem($names[$gained - $own], $type->id());
    }
}
