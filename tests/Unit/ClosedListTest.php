<?php

declare(strict_types=1);

use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Extensions\Schema\ClosedList;
use Docuccino\Core\TypeGrammar\TypeStringParser;

it('publishes the values where they are, and keeps what says nothing of them', function (array $schema, array $values, array $expected): void {
    $diagnostics = [];

    expect(ClosedList::over($schema, $values, 'none', $diagnostics, null, 'it'))->toEqual($expected)->and($diagnostics)->toBe([]);
})->with([
    'nothing known' => [[], ['a'], ['type' => 'string', 'enum' => ['a']]],
    'another list with its names' => [['type' => 'string', 'enum' => ['b'], 'x-enumNames' => ['B'], 'description' => 'D'], ['a', 1], ['type' => ['string', 'integer'], 'enum' => ['a', 1], 'description' => 'D']],
    'a reference that may be null' => [['anyOf' => [['$ref' => '#/x'], ['type' => 'null']]], ['a'], ['anyOf' => [['type' => 'string', 'enum' => ['a']], ['type' => 'null']]]],
    'a boolean' => [['type' => 'boolean'], [true], ['type' => 'boolean', 'enum' => [true]]],
    'a value and null' => [['type' => 'string'], [null, 'a'], ['anyOf' => [['type' => 'string', 'enum' => ['a']], ['type' => 'null']]]],
    'a list' => [['type' => ['array', 'null'], 'items' => ['type' => 'string']], ['a'], ['type' => ['array', 'null'], 'items' => ['type' => 'string', 'enum' => ['a']]]],
    'a list of anything' => [['type' => 'array', 'items' => new stdClass], [1.5], ['type' => 'array', 'items' => ['type' => 'number', 'enum' => [1.5]]]],
    'a map' => [['type' => 'object', 'additionalProperties' => ['type' => 'string']], ['a'], ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'enum' => ['a']]]],
    'a map of anything' => [['type' => 'object', 'additionalProperties' => true], ['a'], ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'enum' => ['a']]]],
    'a list or a map' => [['type' => ['array', 'object'], 'items' => ['type' => 'string'], 'additionalProperties' => ['type' => 'string']], ['a'], ['type' => ['array', 'object'], 'items' => ['type' => 'string', 'enum' => ['a']], 'additionalProperties' => ['type' => 'string', 'enum' => ['a']]]],
    'a list or null' => [['anyOf' => [['type' => 'array', 'items' => []], ['type' => 'null']]], ['a'], ['anyOf' => [['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['a']]], ['type' => 'null']]]],
]);

it('asks of each part of a declared type whether it is an array', function (string $type, ?array $expected): void {
    $diagnostics = [];
    $schema = schemaConverter()->toSchema((new TypeStringParser)->parseDeclared($type))->schema;
    $list = ['type' => 'string', 'enum' => ['a']];

    expect(ClosedList::over($schema, ['a'], 'none', $diagnostics, $type, 'it'))->toEqual($expected === null ? $schema : json_decode(str_replace('"list"', (string) json_encode($list), (string) json_encode($expected)), true))
        ->and(array_column($diagnostics, 'code'))->toBe($expected === null ? ['attribute.enum-unusable'] : []);
})->with([
    'array' => ['array', null],
    'a nullable array' => ['?array', null],
    'an iterable' => ['iterable', null],
    'a nullable iterable' => ['?iterable', null],
    'a list of anything unsaid' => ['?list', null],
    'an array or null' => ['array|null', null],
    'an array or a string' => ['array|string', null],
    'an array, a number or null' => ['array|int|null', null],
    'an array beside a list' => ['array|list<string>', null],
    'a list of arrays' => ['list<array>', null],
    'arrays' => ['array[]', null],
    'a map of arrays' => ['array<string, array>', null],
    'a nullable string' => ['?string', ['anyOf' => ['list', ['type' => 'null']]]],
    'a string or a number' => ['string|int', ['type' => 'string', 'enum' => ['a']]],
    'anything' => ['mixed', ['type' => 'string', 'enum' => ['a']]],
    'a list' => ['list<string>', ['type' => 'array', 'items' => 'list']],
    'a list of anything' => ['list<mixed>', ['type' => 'array', 'items' => 'list']],
    'a nullable list' => ['?list<string>', ['type' => ['array', 'null'], 'items' => 'list']],
    'strings or null' => ['string[]|null', ['type' => ['array', 'null'], 'items' => 'list']],
    'a list or a string' => ['list<string>|string', ['anyOf' => ['list', ['type' => 'array', 'items' => 'list']]]],
    'a list, a string or null' => ['list<string>|string|null', ['anyOf' => ['list', ['type' => 'array', 'items' => 'list'], ['type' => 'null']]]],
    'a nullable map' => ['array<string, string>|null', ['type' => ['object', 'null'], 'additionalProperties' => 'list']],
]);

it('says each value once, so its name stays its own', function (): void {
    $diagnostics = [];

    expect(ClosedList::over([], ['a', 'a', 'b'], 'x-enumNames', $diagnostics, null, 'it'))->toBe(['type' => 'string', 'enum' => ['a', 'b'], 'x-enumNames' => ['A', 'B']]);
});

it('reports a list it cannot publish and leaves the type', function (array $schema, array $values, string $why): void {
    $diagnostics = [];

    expect(ClosedList::over($schema, $values, 'names', $diagnostics, null, 'it'))->toBe($schema)
        ->and(array_column($diagnostics, 'code'))->toBe(['attribute.enum-unusable'])
        ->and($diagnostics[0]->message)->toContain($why);
})->with([
    'no value' => [['type' => 'string'], [], 'holds something that is no value'],
    'null alone' => [['type' => 'string'], [null], 'holds something that is no value'],
    'an array' => [['type' => 'string'], [['a']], 'holds something that is no value'],
    'no number' => [['type' => 'number'], [NAN], 'holds something that is no value'],
    'a case' => [['type' => 'string'], [Severity::Info], 'holds something that is no value'],
    'an array of who knows what' => [['type' => 'array'], ['a'], 'does not say what it holds'],
    'an array or an object' => [['type' => ['array', 'object']], ['a'], 'does not say what it holds'],
    'an object with members' => [['type' => 'object', 'properties' => ['a' => []]], ['a'], 'does not say what it holds'],
    'a list of those' => [['type' => 'array', 'items' => ['type' => 'object']], ['a'], 'does not say what it holds'],
]);
