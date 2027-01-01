<?php

declare(strict_types=1);

use Docuccino\Core\Packs\PackMiddleware;

/*
 * What an entry makes of one middleware's arguments, for every way an entry can name its values.
 */
it('reads values and a realm from the arguments', function (mixed $values, mixed $realm, array $arguments, ?array $expected): void {
    $entry = ['requires' => ['grant' => 'role', 'match' => 'any', 'values' => $values, ...($realm === null ? [] : ['realm' => $realm])]];

    expect(PackMiddleware::requirement($entry, $arguments))->toBe($expected === null ? null : ['grant' => 'role', 'match' => 'any', 'values' => $expected[0], 'realm' => $expected[1]]);
})->with([
    'an argument too many, which nothing reads' => [['$arg' => 0], ['$arg' => 1], ['a', 'web', 'api'], [['a'], 'web']],
    'every argument' => ['$args', null, ['a', ' b', '', 'a'], [['a', 'b'], null]],
    'no argument' => ['$args', null, [], null],
    'one argument, split' => [['$arg' => 0, 'split' => '|'], ['$arg' => 1], ['a|b', 'web'], [['a', 'b'], 'web']],
    'one argument, whole' => [['$arg' => 1], null, ['x', 'a|b'], [['a|b'], null]],
    'an argument that is not there' => [['$arg' => 2], null, ['a'], null],
    'a realm that is not there' => [['$arg' => 0], ['$arg' => 1], ['a'], [['a'], null]],
    'values and a realm the pack states' => [['admin'], 'staff', [], [['admin'], 'staff']],
]);

it('keeps apart values that only look alike', function (): void {
    $requirement = static fn (string $value): array => ['grant' => 'role', 'match' => 'any', 'values' => [$value], 'realm' => null];

    expect(PackMiddleware::distinct([$requirement('1'), $requirement('01'), $requirement('1')]))->toBe([$requirement('1'), $requirement('01')]);
});

it('says a requirement in words', function (string $grant, string $match, array $values, string $expected): void {
    $requirement = ['grant' => $grant, 'match' => $match, 'values' => $values, 'realm' => null];

    expect(PackMiddleware::note([$requirement]))->toBe($expected);
})->with([
    ['permission', 'any', ['a'], 'Requires permission: a'],
    ['permission', 'any', ['a', 'b'], 'Requires any of these permissions: a, b'],
    ['role', 'any', ['a'], 'Requires role: a'],
    ['role', 'any', ['a', 'b'], 'Requires any of these roles: a, b'],
    ['roleOrPermission', 'any', ['a'], 'Requires role or permission: a'],
    ['roleOrPermission', 'any', ['a', 'b'], 'Requires any of these roles or permissions: a, b'],
    ['tokenAbility', 'all', ['a'], 'Requires token ability: a'],
    ['tokenAbility', 'any', ['a', 'b'], 'Requires any of these token abilities: a, b'],
    ['tokenAbility', 'all', ['a', 'b'], 'Requires token abilities: a, b'],
]);
