<?php

declare(strict_types=1);

use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Facts\FactsBundle;
use Docuccino\Core\Facts\ParameterFact;
use Docuccino\Core\Facts\ParameterFactReader;
use Docuccino\Core\Facts\TypeReader;
use Docuccino\Core\Facts\ValueReader;

/*
 * What a field says beside its type. A part that cannot be read leaves the field taking more than it does, and never
 * less, and the type it is in stands.
 */

/** The published field, whether it has to be sent, and what could not be read of it. */
$field = static function (array $said): array {
    $bundle = FactsBundle::read((string) json_encode(['facts' => '0.1',  'adapter' => [], 'packages' => [], 'operations' => [], 'types' => ['a' => [
        'name' => 'A', 'fields' => [['name' => 'f', 'type' => ['kind' => 'scalar', 'scalar' => 'string'], 'presence' => 'required', ...$said]],
    ]]], JSON_PRESERVE_ZERO_FRACTION));
    $components = new ComponentRegistry;
    $slot = $bundle->fileTypes($components)['a'] ?? null;

    return [$slot === null ? null : $components->schemas()[$slot]['properties']['f'], $bundle->problems()];
};

dataset('limits', static function (): iterable {
    $text = ['kind' => 'scalar', 'scalar' => 'string'];
    $number = ['kind' => 'scalar', 'scalar' => 'float'];
    $list = ['kind' => 'list', 'items' => $text];

    yield 'lengths and a pattern' => [$text, [['is' => 'minLength', 'value' => 1], ['is' => 'maxLength', 'value' => 9], ['is' => 'pattern', 'value' => '^a']], ['type' => 'string', 'minLength' => 1, 'maxLength' => 9, 'pattern' => '^a']];
    yield 'bounds' => [$number, [['is' => 'minimum', 'value' => 1], ['is' => 'maximum', 'value' => 9.5], ['is' => 'multipleOf', 'value' => 0.5]], ['type' => 'number', 'minimum' => 1, 'maximum' => 9.5, 'multipleOf' => 0.5]];
    yield 'bounds that are not taken themselves' => [$number, [['is' => 'exclusiveMinimum', 'value' => 0], ['is' => 'exclusiveMaximum', 'value' => 1]], ['type' => 'number', 'exclusiveMinimum' => 0, 'exclusiveMaximum' => 1]];
    yield 'how many' => [$list, [['is' => 'minItems', 'value' => 1], ['is' => 'maxItems', 'value' => 3]], ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1, 'maxItems' => 3]];
    yield 'every value there is' => [$text, [['is' => 'oneOf', 'values' => ['a', 'b'], 'closed' => true]], ['type' => 'string', 'enum' => ['a', 'b']]];
    yield 'a format' => [$text, [['is' => 'format', 'value' => 'email']], ['type' => 'string', 'format' => 'email']];
    yield 'a format its type has already' => [[...$text, 'format' => 'uuid'], [['is' => 'format', 'value' => 'email']], ['type' => 'string', 'format' => 'uuid']];
    yield 'not a constraint anybody knows' => [$text, [['is' => 'even']], ['type' => 'string'], 1];
    yield 'one of the wrong type' => [$text, [['is' => 'minimum', 'value' => 1], ['is' => 'minLength', 'value' => 1]], ['type' => 'string', 'minLength' => 1], 1];
    yield 'a value that is no limit' => [$text, [['is' => 'minLength', 'value' => 'a']], ['type' => 'string'], 1];
    yield 'only some of the values' => [$text, [['is' => 'oneOf', 'values' => ['a'], 'closed' => false]], ['type' => 'string'], 1];
    yield 'one that is no object' => [$text, ['a'], ['type' => 'string'], 1];
    yield 'no list of them' => [$text, 'a', ['type' => 'string'], 1];
});

/** One vocabulary: a limit an adapter knows how to say of a parameter it knows how to say of a field. */
it('publishes a constraint as a parameter does', function (array $type, mixed $constraints, array $schema, int $problems = 0) use ($field): void {
    $reader = new ValueReader;
    $parameter = ParameterFactReader::read(['fact' => 'parameter', 'affects' => 'query', 'producer' => 'inference', 'layer' => 'inference', 'name' => 'f', 'type' => $type, 'constraints' => $constraints], '', $reader);
    [$published, $unread] = $field(['type' => $type, 'constraints' => $constraints]);

    expect($published)->toBe($schema)
        ->and($unread)->toHaveCount($problems)
        ->and($parameter)->toBeInstanceOf(ParameterFact::class)
        ->and($parameter->schema + ($parameter->format === null ? [] : ['format' => $parameter->format]))->toBe($schema)
        ->and($reader->problems())->toHaveCount($problems);
})->with('limits');

/** What a type names is not known where either is read, so there both let any value through but null. */
it('takes a default where a parameter does', function (array $type, mixed $default, bool $fits) use ($field): void {
    $reader = new ValueReader;
    $parameter = ParameterFactReader::read(['fact' => 'parameter', 'affects' => 'query', 'producer' => 'inference', 'layer' => 'inference', 'name' => 'f', 'type' => $type, 'default' => $default], '', $reader);
    [$published, $problems] = $field(['type' => $type, 'default' => $default]);

    expect(array_key_exists('default', $published))->toBe($fits)
        ->and($problems)->toHaveCount($fits ? 0 : 1)
        ->and($parameter->default)->toEqual($fits ? $default : null)
        ->and($reader->problems())->toHaveCount($fits ? 0 : 1);
})->with(static function (): iterable {
    $int = ['kind' => 'scalar', 'scalar' => 'int'];
    $ref = ['kind' => 'ref', 'type' => 'a'];
    $object = ['kind' => 'object', 'fields' => [['name' => 'x', 'type' => $int, 'presence' => 'required']]];
    $listed = ['kind' => 'list', 'items' => $int, 'itemConstraints' => [['is' => 'maximum', 'value' => 5]]];

    foreach ([
        'a scalar' => [$int, 1, 'a'],
        'one value' => [['kind' => 'literal', 'value' => 'a'], 'a', 'b'],
        'a list' => [$listed, [1], ['a']],
        'a list with a limit' => [$listed, [5], [6]],
        'a map' => [['kind' => 'map', 'key' => ['kind' => 'scalar', 'scalar' => 'string'], 'value' => $int], ['a' => 1], ['a' => 'x']],
        'a map from numbers' => [['kind' => 'map', 'key' => ['kind' => 'scalar', 'scalar' => 'string'], 'value' => $int], ['7' => 1], ['7' => 'x']],
        'an object' => [$object, ['x' => 1], ['x' => 'str']],
        'an object with a field it needs' => [$object, ['x' => 1, 'y' => 2], ['y' => 2]],
        'an object with a field named by a number' => [['kind' => 'object', 'fields' => [['name' => '0', 'type' => $int, 'presence' => 'optional']]], (object) [1], (object) ['a']],
        'one of two' => [['kind' => 'union', 'members' => [$int, $object]], ['x' => 1], 'a'],
        'both of two' => [['kind' => 'intersection', 'members' => [$object, ['kind' => 'object', 'fields' => []]]], ['x' => 1], ['x' => 'a']],
        'a type or null' => [['kind' => 'union', 'members' => [$int, ['kind' => 'null']]], 1, 'a'],
        'a list of another type' => [['kind' => 'list', 'items' => $ref], ['a'], 'a'],
    ] as $case => [$type, $good, $bad]) {
        yield $case => [$type, $good, true];
        yield $case.', and one that is not' => [$type, $bad, false];
    }
    yield 'another type' => [$ref, 'a', true];
    yield 'another type or a number' => [['kind' => 'union', 'members' => [$ref, $int]], 'a', true];
    yield 'anything' => [['kind' => 'unknown', 'reason' => 'It is written by hand.'], 'a', true];
});

it('takes null where the field may be null', function (array $said, array $schema) use ($field): void {
    expect($field([...$said, 'nullable' => true]))->toBe([$schema, []]);
})->with(static function (): iterable {
    $null = ['type' => 'null'];
    $literal = static fn (string $value): array => ['kind' => 'literal', 'value' => $value];

    yield 'text' => [[], ['type' => ['string', 'null']]];
    yield 'text with a limit' => [['constraints' => [['is' => 'minLength', 'value' => 1], ['is' => 'format', 'value' => 'email']]], ['type' => ['string', 'null'], 'minLength' => 1, 'format' => 'email']];
    yield 'one of a few values' => [['constraints' => [['is' => 'oneOf', 'values' => ['a'], 'closed' => true]]], ['anyOf' => [['type' => 'string', 'enum' => ['a']], $null]]];
    yield 'one value' => [['type' => $literal('a')], ['anyOf' => [['type' => 'string', 'const' => 'a'], $null]]];
    yield 'another type' => [['type' => ['kind' => 'ref', 'type' => 'a']], ['anyOf' => [['$ref' => '#/components/schemas/a'], $null]]];
    yield 'one of two' => [['type' => ['kind' => 'union', 'members' => [$literal('a'), $literal('b')]]], ['anyOf' => [['type' => 'string', 'const' => 'a'], ['type' => 'string', 'const' => 'b'], $null]]];
    yield 'both of two' => [['type' => ['kind' => 'intersection', 'members' => [$literal('a')]]], ['anyOf' => [['allOf' => [['type' => 'string', 'const' => 'a']]], $null]]];
    yield 'what is null already' => [['type' => ['kind' => 'null']], $null];
    yield 'what takes null already' => [['type' => ['kind' => 'union', 'members' => [['kind' => 'scalar', 'scalar' => 'int'], ['kind' => 'null']]]], ['type' => ['integer', 'null']]];
    yield 'a list of values its null is not in' => [
        ['type' => ['kind' => 'union', 'members' => [['kind' => 'scalar', 'scalar' => 'string'], ['kind' => 'null']]], 'constraints' => [['is' => 'oneOf', 'values' => ['a'], 'closed' => true]]],
        ['anyOf' => [['type' => ['string', 'null'], 'enum' => ['a']], $null]],
    ];
    // An `anyOf` of anything and null would only look like it said something.
    yield 'anything' => [['type' => ['kind' => 'unknown', 'reason' => 'It is written by hand.']], []];
    yield 'anything of a format' => [['type' => ['kind' => 'unknown', 'reason' => 'It is written by hand.'], 'constraints' => [['is' => 'format', 'value' => 'email']]], ['format' => 'email']];
});

it('says what a field is for, what it is without a value and what one looks like', function (array $said, array $schema) use ($field): void {
    expect($field($said))->toEqual([['type' => 'string', ...$schema], []]);
})->with(static function (): iterable {
    $note = ['is' => 'note', 'note' => 'Has to be in stock.'];
    $int = ['kind' => 'scalar', 'scalar' => 'int'];

    yield 'a note' => [['constraints' => [$note]], ['description' => 'Has to be in stock.']];
    yield 'a note under a description' => [['description' => 'What is sold.', 'constraints' => [$note]], ['description' => "What is sold.\n\nHas to be in stock."]];
    yield 'a note the description says already' => [['description' => 'Sold if we have it.', 'constraints' => [[...$note, 'inDescription' => true]]], ['description' => 'Sold if we have it.']];
    yield 'one no description says after all' => [['constraints' => [[...$note, 'inDescription' => true]]], ['description' => 'Has to be in stock.']];
    yield 'a note and a format of each in a list' => [
        ['type' => ['kind' => 'list', 'items' => ['kind' => 'scalar', 'scalar' => 'string'], 'itemConstraints' => [$note, ['is' => 'format', 'value' => 'email'], ['is' => 'minLength', 'value' => 1]]]],
        ['type' => 'array', 'items' => ['type' => 'string', 'minLength' => 1, 'format' => 'email', 'description' => 'Has to be in stock.']],
    ];
    yield 'a default' => [['default' => 'a'], ['default' => 'a']];
    yield 'a default that is nothing' => [['default' => ''], ['default' => '']];
    yield 'a default of null' => [['nullable' => true, 'default' => null], ['type' => ['string', 'null'], 'default' => null]];
    yield 'a default no less than its limit' => [['type' => $int, 'constraints' => [['is' => 'minimum', 'value' => 1]], 'default' => 1], ['type' => 'integer', 'minimum' => 1, 'default' => 1]];
    yield 'a default list' => [['type' => ['kind' => 'list', 'items' => $int], 'default' => [1]], ['type' => 'array', 'items' => ['type' => 'integer'], 'default' => [1]]];
    yield 'a default object' => [['type' => ['kind' => 'object', 'fields' => []], 'default' => ['a' => 1]], ['type' => 'object', 'default' => ['a' => 1]]];
    yield 'an example' => [['examples' => ['a']], ['example' => 'a']];
    yield 'no example' => [['examples' => []], []];
    yield 'deprecated' => [['deprecated' => true], ['deprecated' => true]];
    yield 'not deprecated' => [['deprecated' => false], []];
    yield 'not nullable' => [['nullable' => false], []];
    yield 'a blank that is null' => [['nullable' => true, 'blankAsNull' => true], ['type' => ['string', 'null'], 'x-docuccino' => ['facts' => ['blankAsNull' => '^$']]]];
    // The server refuses the null it makes of a blank, so the type is all there is to say.
    yield 'a blank that is refused' => [['blankAsNull' => true], []];
    yield 'a blank that is a blank' => [['nullable' => true, 'blankAsNull' => false], ['type' => ['string', 'null']]];
});

it('keeps a field without the part it cannot read, and says so', function (array $said, string $problem, array $kept = []) use ($field): void {
    expect($field($said))->toBe([array_filter(['type' => 'string', ...$kept], static fn (mixed $kept): bool => $kept !== null), ['types.a.fields[0].'.$problem.'.']]);
})->with(static function (): iterable {
    $deep = array_reduce(range(1, 64), static fn (mixed $value): array => [$value], 1);

    yield 'prose that is not text' => [['description' => 1], 'description is not text'];
    yield 'a default of another type' => [['default' => 1], 'default is no value the field takes'];
    yield 'a default past its limit' => [['constraints' => [['is' => 'maxLength', 'value' => 1]], 'default' => 'ab'], 'default is no value the field takes', ['maxLength' => 1]];
    yield 'a default of null where null is refused' => [['default' => null], 'default is no value the field takes'];
    yield 'a default nested without end' => [['default' => $deep], 'default nests more than 64 deep'];
    $ofOther = static fn (string $member): string => $member.' is about null, which the type it names may take, so the field has to say `nullable` itself';
    $ref = ['type' => ['kind' => 'ref', 'type' => 'a']];
    yield 'a default of null where another type decides' => [[...$ref, 'default' => null], $ofOther('default'), $other = ['type' => null, '$ref' => '#/components/schemas/a']];
    yield 'a blank that is null where another type decides' => [[...$ref, 'blankAsNull' => true], $ofOther('blankAsNull'), $other];
    yield 'a source outside the project' => [['source' => ['file' => '/abs']], 'source.file is not a path inside the project'];
    yield 'an example nested without end' => [['examples' => [$deep]], 'examples[0] nests more than 64 deep'];
    yield 'an example of null' => [['examples' => [null]], 'examples[0] is null, which cannot be published here'];
    yield 'a second example' => [['examples' => ['a', 'b']], 'examples has more than one, and only the first is read', ['example' => 'a']];
    yield 'examples that are no list' => [['examples' => 'a'], 'examples is not a list'];
    yield 'a list of some values that are not all' => [
        ['type' => ['kind' => 'list', 'items' => ['kind' => 'scalar', 'scalar' => 'string'], 'itemConstraints' => [['is' => 'oneOf', 'values' => ['a'], 'closed' => false]]]],
        'type.itemConstraints[0] does not say its values are all there are, so any is accepted', ['type' => 'array', 'items' => ['type' => 'string']],
    ];
    yield 'deprecated, or not' => [['deprecated' => 1], 'deprecated is not true or false'];
    yield 'a blank that is null, or not' => [['blankAsNull' => 1], 'blankAsNull is not true or false'];
});

/** What is counted may not stop where what is listed does. */
it('leaves out a type it cannot read however much else was wrong', function (): void {
    $reader = new ValueReader;
    foreach (range(1, ValueReader::MAX_PROBLEMS + 1) as $ignored) {
        $reader->report('a', 'is wrong');
    }

    expect(TypeReader::type(['name' => 'A', 'type' => ['kind' => 'null', 'also' => 'text']], 'types.a', $reader))->toBeNull();
});
