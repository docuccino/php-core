<?php

declare(strict_types=1);

use Docuccino\Core\Facts\FactType;
use Docuccino\Core\Facts\TypeReader;
use Docuccino\Core\Facts\ValueReader;

/*
 * A fact's type in a bundle's own words, or whole where they would publish anything else. Whichever it is, the
 * schema that comes out is the one that went in, key for key and in order: what overrules what is recorded so.
 */

$read = static function (array $members): ?array {
    $reader = new ValueReader;
    $schema = isset($members['schema']) ? TypeReader::literal($members['schema'], 'schema', $reader) : FactType::read($members['type'], 'type', $reader);
    foreach ($members['constraints'] ?? [] as $index => $constraint) {
        $schema = $schema === null ? null : FactType::constrained($schema, $constraint, "constraints[{$index}]", $reader);
    }

    // It gives up on the whole of a type, and never without saying so.
    expect($reader->problems() === [])->toBe($schema !== null);

    return $schema;
};

it('says a schema in neutral words', function (array $schema, array $type, array $constraints = []) use ($read): void {
    $said = FactType::toArray($schema);

    expect($said)->toBe(['type' => $type, ...($constraints === [] ? [] : ['constraints' => $constraints])])
        ->and($read($said))->toBe($schema);
})->with(static function (): iterable {
    $scalar = static fn (string $scalar): array => ['kind' => 'scalar', 'scalar' => $scalar];
    $ref = ['$ref' => '#/components/schemas/a~1b'];

    yield 'text' => [['type' => 'string'], $scalar('string')];
    yield 'a whole number' => [['type' => 'integer'], $scalar('int')];
    yield 'a number' => [['type' => 'number'], $scalar('float')];
    yield 'a yes or a no' => [['type' => 'boolean'], $scalar('bool')];
    yield 'a format' => [['type' => 'string', 'format' => 'uuid'], [...$scalar('string'), 'format' => 'uuid']];
    yield 'null' => [['type' => 'null'], ['kind' => 'null']];
    yield 'anything' => [[], ['kind' => 'unknown', 'reason' => 'Nothing is known of its shape.']];
    yield 'one value' => [['type' => 'string', 'const' => 'a'], ['kind' => 'literal', 'value' => 'a']];
    yield 'one number' => [['type' => 'integer', 'const' => 0], ['kind' => 'literal', 'value' => 0]];
    yield 'a type of the bundle' => [$ref, ['kind' => 'ref', 'type' => 'a/b']];
    yield 'a list' => [['type' => 'array', 'items' => $ref], ['kind' => 'list', 'items' => ['kind' => 'ref', 'type' => 'a/b']]];
    yield 'a list of some values' => [
        ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['title', '-title']]],
        ['kind' => 'list', 'items' => $scalar('string'), 'itemConstraints' => [['is' => 'oneOf', 'values' => ['title', '-title'], 'closed' => true]]],
    ];
    yield 'a map' => [['type' => 'object', 'additionalProperties' => ['type' => 'integer']], ['kind' => 'map', 'key' => $scalar('string'), 'value' => $scalar('int')]];
    yield 'one of two' => [['anyOf' => [['type' => 'integer'], $ref]], ['kind' => 'union', 'members' => [$scalar('int'), ['kind' => 'ref', 'type' => 'a/b']]]];
    yield 'a type or null' => [['anyOf' => [$ref, ['type' => 'null']]], ['kind' => 'union', 'members' => [['kind' => 'ref', 'type' => 'a/b'], ['kind' => 'null']]]];
    yield 'text or null' => [['type' => ['string', 'null'], 'format' => 'uuid'], ['kind' => 'union', 'members' => [[...$scalar('string'), 'format' => 'uuid'], ['kind' => 'null']]]];
    yield 'a list or null' => [['type' => ['array', 'null'], 'items' => ['type' => 'integer']], ['kind' => 'union', 'members' => [['kind' => 'list', 'items' => $scalar('int')], ['kind' => 'null']]]];

    yield 'both of two' => [['allOf' => [$ref, ['type' => 'object']]], ['kind' => 'intersection', 'members' => [['kind' => 'ref', 'type' => 'a/b'], ['kind' => 'object', 'fields' => []]]]];
    yield 'an object' => [['type' => 'object'], ['kind' => 'object', 'fields' => []]];
    yield 'an object with fields' => [
        ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'description' => 'One.'], '0' => $ref, 'c' => []], 'required' => ['a', 'c']],
        ['kind' => 'object', 'fields' => [
            ['name' => 'a', 'type' => $scalar('string'), 'presence' => 'required', 'description' => 'One.'],
            ['name' => '0', 'type' => ['kind' => 'ref', 'type' => 'a/b'], 'presence' => 'optional'],
            ['name' => 'c', 'type' => ['kind' => 'unknown', 'reason' => 'Nothing is known of its shape.'], 'presence' => 'required'],
        ]],
    ];

    yield 'fields or null' => [['type' => ['object', 'null'], 'properties' => ['a' => ['type' => 'null']]], ['kind' => 'union', 'members' => [['kind' => 'object', 'fields' => [['name' => 'a', 'type' => ['kind' => 'null'], 'presence' => 'optional']]], ['kind' => 'null']]]];
    yield 'one value or null' => [['anyOf' => [['type' => 'string', 'const' => 'a'], ['type' => 'null']]], ['kind' => 'union', 'members' => [['kind' => 'literal', 'value' => 'a'], ['kind' => 'null']]]];

    foreach (['minLength' => 0, 'maxLength' => 5, 'pattern' => '^[a-z]+$'] as $keyword => $value) {
        yield $keyword => [['type' => 'string', $keyword => $value], $scalar('string'), [['is' => $keyword, 'value' => $value]]];
    }
    foreach (['minimum' => -1, 'maximum' => 0, 'exclusiveMinimum' => 1, 'exclusiveMaximum' => 9, 'multipleOf' => 5] as $keyword => $value) {
        yield $keyword => [['type' => 'integer', $keyword => $value], $scalar('int'), [['is' => $keyword, 'value' => $value]]];
    }
    foreach (['minItems' => 1, 'maxItems' => 2] as $keyword => $value) {
        yield $keyword => [['type' => 'array', 'items' => ['type' => 'string'], $keyword => $value], ['kind' => 'list', 'items' => $scalar('string')], [['is' => $keyword, 'value' => $value]]];
    }
    yield 'a fraction of a number' => [['type' => 'number', 'minimum' => 0.5], $scalar('float'), [['is' => 'minimum', 'value' => 0.5]]];
    yield 'every value there is' => [['type' => 'string', 'enum' => ['b', 'a']], $scalar('string'), [['is' => 'oneOf', 'values' => ['b', 'a'], 'closed' => true]]];
    yield 'names for its values' => [
        ['type' => 'string', 'enum' => ['b', 'a'], 'x-enum-varnames' => ['Bee', 'Ay'], 'x-enumNames' => ['Bee', 'Ay']],
        $scalar('string'),
        [['is' => 'oneOf', 'values' => ['b', 'a'], 'closed' => true, 'names' => ['Bee', 'Ay']]],
    ];
    yield 'what some of the values in a list mean' => [
        ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['b', 'a'], 'x-enum-descriptions' => ['A bee.', '']]],
        ['kind' => 'list', 'items' => $scalar('string'), 'itemConstraints' => [['is' => 'oneOf', 'values' => ['b', 'a'], 'closed' => true, 'descriptions' => ['A bee.', '']]]],
    ];
    yield 'two limits, in order' => [['type' => 'string', 'pattern' => 'a', 'minLength' => 1], $scalar('string'), [['is' => 'pattern', 'value' => 'a'], ['is' => 'minLength', 'value' => 1]]];
});

/** In which keyword a document says the names is a setting of that document. */
it('says the names of values alike, however they were spelled', function (string $keyword): void {
    expect(FactType::toArray(['type' => 'string', 'enum' => ['a'], $keyword => ['Ay']])['constraints'] ?? null)
        ->toBe([['is' => 'oneOf', 'values' => ['a'], 'closed' => true, 'names' => ['Ay']]]);
})->with(['x-enum-varnames', 'x-enumNames']);

it('sends whole what the words would publish differently', function (array $schema) use ($read): void {
    $said = json_decode((string) json_encode(FactType::toArray($schema), JSON_PRESERVE_ZERO_FRACTION), true);

    expect($said)->toHaveKey('schema')->not->toHaveKey('type')
        ->and($read($said))->toBe($schema);
})->with([
    'names for some of its values' => [['type' => 'string', 'enum' => ['a', 'b'], 'x-enum-varnames' => ['A']]],
    'values and no type' => [['enum' => ['a', 'b']]],
    'a value of null among others' => [['type' => 'string', 'enum' => ['a', null]]],
    'a value and no type' => [['const' => 'a']],
    'a limit before the type' => [['minLength' => 1, 'type' => 'string']],
    'a format after a limit' => [['type' => 'string', 'minLength' => 1, 'format' => 'uuid']],
    'a description' => [['type' => 'string', 'description' => 'A.']],
    'a member beside a reference' => [['$ref' => '#/components/schemas/a', 'description' => 'A.']],
    'one or the other, not both' => [['oneOf' => [['type' => 'string'], ['type' => 'null']]]],
    'a limit inside a map' => [['type' => 'object', 'additionalProperties' => ['type' => 'string', 'enum' => ['a']]]],
    'an object that needs a field it does not describe' => [['type' => 'object', 'properties' => ['a' => []], 'required' => ['b']]],
    'fields needed in another order' => [['type' => 'object', 'properties' => ['a' => [], 'b' => []], 'required' => ['b', 'a']]],
    'a limit on a field' => [['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'enum' => ['a']]]]],
    'a closed object' => [['type' => 'object', 'additionalProperties' => false]],
    'fields and any others' => [['type' => 'object', 'properties' => ['a' => []], 'additionalProperties' => ['type' => 'string']]],
    'a list of nothing said' => [['type' => 'array']],
    'null first' => [['type' => ['null', 'string']]],
    'a type or null, spelled the long way' => [['anyOf' => [['type' => 'string'], ['type' => 'null']]]],
    'nothing accepted' => [['type' => 'string', 'enum' => []]],
]);

/** A list that is not all there is would make a value the server accepts look wrong. */
it('leaves out what it cannot read of the values in a list, and says so', function (mixed $constraints): void {
    $reader = new ValueReader;
    $type = ['kind' => 'list', 'items' => ['kind' => 'scalar', 'scalar' => 'string'], 'itemConstraints' => $constraints];

    expect(FactType::read($type, 'type', $reader))->toBe(['type' => 'array', 'items' => ['type' => 'string']])
        ->and($reader->problems())->toHaveCount(1);
})->with([
    'not all of the values' => [[['is' => 'oneOf', 'values' => ['a'], 'closed' => false]]],
    'a constraint nobody knows' => [[['is' => 'even']]],
    'one that is no object' => [['a']],
    'no list of them' => ['a'],
]);

/** Half of a type would refuse what the server accepts. */
it('reads no part of a type it cannot read whole', function (array $type) use ($read): void {
    expect($read(['type' => $type]))->toBeNull();
})->with([
    'a union with a member of no known kind' => [['kind' => 'union', 'members' => [['kind' => 'null'], ['kind' => 'tuple']]]],
    'an intersection of nothing' => [['kind' => 'intersection', 'members' => []]],
    'an object that does not say its fields' => [['kind' => 'object']],
    'a field with a member nobody reads' => [['kind' => 'object', 'fields' => [['name' => 'a', 'type' => ['kind' => 'null'], 'presence' => 'required', 'aliases' => ['b']]]]],
    'a field that may be null, or not' => [['kind' => 'object', 'fields' => [['name' => 'a', 'type' => ['kind' => 'null'], 'presence' => 'required', 'nullable' => 1]]]],
    'a field that does not say whether it is there' => [['kind' => 'object', 'fields' => [['name' => 'a', 'type' => ['kind' => 'null']]]]],
    'one field twice' => [['kind' => 'object', 'fields' => [['name' => 'a', 'type' => ['kind' => 'null'], 'presence' => 'required'], ['name' => 'a', 'type' => ['kind' => 'null'], 'presence' => 'required']]]],
    'a union of nothing' => [['kind' => 'union', 'members' => []]],
    'a list that does not say of what' => [['kind' => 'list']],
    'a map by number' => [['kind' => 'map', 'key' => ['kind' => 'scalar', 'scalar' => 'int'], 'value' => ['kind' => 'null']]],
    'a value that is no value' => [['kind' => 'literal', 'value' => ['a']]],
    'a reference to nothing' => [['kind' => 'ref']],
    'one nested past the limit' => [array_reduce(range(1, TypeReader::MAX_NESTING), static fn (array $type): array => ['kind' => 'list', 'items' => $type], ['kind' => 'null'])],
]);

it('renames the types a fact names, and nothing that only looks like one', function (array $members, array $renamed): void {
    $fact = ['fact' => 'parameter', 'name' => 'a', ...$members];

    expect(FactType::renamedIn($fact, ['a' => 'b', 'x~1y' => 'z']))->toBe([...$fact, ...$renamed])
        ->and(FactType::renamedIn($fact, []))->toBe($fact);
})->with(static function (): iterable {
    $ref = static fn (string $key): array => ['kind' => 'ref', 'type' => $key];

    yield 'a reference' => [['type' => $ref('a')], ['type' => $ref('b')]];
    yield 'a key that is escaped where it is pointed at' => [['type' => $ref('x/y')], ['type' => $ref('z')]];
    yield 'a key nobody renamed' => [['type' => $ref('c')], []];
    yield 'one in a list, a map and a union' => [
        ['type' => ['kind' => 'union', 'members' => [['kind' => 'list', 'items' => $ref('a')], ['kind' => 'map', 'key' => ['kind' => 'scalar', 'scalar' => 'string'], 'value' => $ref('a')]]]],
        ['type' => ['kind' => 'union', 'members' => [['kind' => 'list', 'items' => $ref('b')], ['kind' => 'map', 'key' => ['kind' => 'scalar', 'scalar' => 'string'], 'value' => $ref('b')]]]],
    ];
    yield 'one in a field, and in both of two' => [
        ['type' => ['kind' => 'object', 'fields' => [['name' => 'a', 'type' => ['kind' => 'intersection', 'members' => [$ref('a'), $ref('x/y')]], 'presence' => 'required']]]],
        ['type' => ['kind' => 'object', 'fields' => [['name' => 'a', 'type' => ['kind' => 'intersection', 'members' => [$ref('b'), $ref('z')]], 'presence' => 'required']]]],
    ];
    yield 'a value' => [['type' => ['kind' => 'literal', 'value' => 'a']], []];
    yield 'a literal' => [['schema' => ['items' => ['$ref' => '#/components/schemas/a'], 'example' => ['$ref' => '#/components/schemas/a']]], ['schema' => ['items' => ['$ref' => '#/components/schemas/b'], 'example' => ['$ref' => '#/components/schemas/a']]]];
    yield 'no type at all' => [['description' => '#/components/schemas/a'], []];
});
