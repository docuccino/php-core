<?php

declare(strict_types=1);

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Facts\AuthorizationFact;
use Docuccino\Core\Facts\AuthorizationFactReader;
use Docuccino\Core\Facts\Fact;
use Docuccino\Core\Facts\FactReader;
use Docuccino\Core\Facts\SecurityFact;
use Docuccino\Core\Facts\ValueReader;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Provenance\Source;
use Docuccino\Core\Support\JsonValue;

/* Who may call an operation: what gets a caller in, and what they must have been granted beyond that. */

$by = Contribution::integration('links', new Source('app/Links.php', 3, 'App\Links::show'), 0.5, 1);
$read = static function (array $fact) use (&$problems): ?Fact {
    $reader = new ValueReader;
    $read = FactReader::read(JsonValue::decode((string) json_encode($fact)), 'fact', $reader);
    $problems = $reader->problems();

    return $read;
};
$published = static function (Fact $fact): array {
    $operation = new OperationDraft;
    $operation->setDescription('Shows one.', Contribution::attribute());
    $operation->state($fact);

    return array_intersect_key($operation->freeze()->toArray(), ['description' => true, 'security' => true, 'x-permissions' => true, 'x-abilities' => true]);
};

it('publishes what gets a caller in, and reads it back', function (array $anyOf, array $schemes) use ($by, $read, $published, &$problems): void {
    $fact = new SecurityFact($anyOf, $by);

    expect($published($fact))->toEqual(['description' => 'Shows one.', 'security' => $anyOf])
        ->and($fact->schemes())->toBe($schemes)
        ->and($read($fact->toArray()))->toEqual($fact)
        ->and($problems)->toBe([]);
})->with([
    'nothing, which lets anybody in' => [[], []],
    'one scheme' => [[['key' => []]], ['key']],
    'scopes, in order' => [[['oauth' => ['write', 'read']]], ['oauth']],
    'either of two' => [[['key' => []], ['oauth' => ['read']]], ['key', 'oauth']],
    'two together' => [[['key' => [], 'oauth' => ['read']]], ['key', 'oauth']],
    'one scheme twice over' => [[['oauth' => ['a']], ['oauth' => ['b']]], ['oauth']],
    'nobody at all, or a scheme' => [[[], ['key' => []]], ['key']],
    'a scheme named by a number' => [[['0' => []], ['7' => ['a']]], ['0', '7']],
]);

it('publishes what a caller must have been granted, and reads it back', function (array $requirement, array $member) use ($by, $read, $published, &$problems): void {
    $requirement += ['match' => 'any', 'values' => ['a', 'b'], 'realm' => null];
    $fact = new AuthorizationFact([$requirement], $by, 'Requires a or b.');

    expect($published($fact))->toEqual(['description' => "Shows one.\n\nRequires a or b.", ...$member])
        ->and($read($fact->toArray()))->toEqual($fact)
        ->and($read((new AuthorizationFact([$requirement], $by))->toArray())?->note)->toBeNull()
        ->and($problems)->toBe([]);
})->with([
    'a permission' => [['grant' => 'permission'], ['x-permissions' => [['type' => 'permission', 'values' => ['a', 'b']]]]],
    'a role' => [['grant' => 'role'], ['x-permissions' => [['type' => 'role', 'values' => ['a', 'b']]]]],
    'either' => [['grant' => 'roleOrPermission'], ['x-permissions' => [['type' => 'role_or_permission', 'values' => ['a', 'b']]]]],
    'a permission in one realm' => [['grant' => 'permission', 'realm' => 'staff'], ['x-permissions' => [['type' => 'permission', 'values' => ['a', 'b'], 'guard' => 'staff']]]],
    'any ability' => [['grant' => 'tokenAbility'], ['x-abilities' => [['match' => 'any', 'abilities' => ['a', 'b']]]]],
    'every ability' => [['grant' => 'tokenAbility', 'match' => 'all'], ['x-abilities' => [['match' => 'all', 'abilities' => ['a', 'b']]]]],
]);

/** An extension of the application's can write these fields too, and a bundle may not say less than it did. */
it('refuses what an operation asks for in words the facts do not have', function (string $field, mixed $value) use ($by): void {
    $operation = new OperationDraft;
    $operation->set($field, $value, $by);
    $reader = new ValueReader;

    expect(AuthorizationFactReader::requirements(AuthorizationFact::requirementsOf($operation->guard()->resolved()), 'said', $reader))->toBeNull()
        ->and($reader->problems())->not->toBe([]);
})->with([
    'a permission of a type nobody defined' => ['x-permissions', [['type' => 'team', 'values' => ['a']]]],
    'a permission that says more' => ['x-permissions', [['type' => 'role', 'values' => ['a'], 'team' => 'b']]],
    'all of several permissions' => ['x-permissions', [['type' => 'role', 'values' => ['a', 'b'], 'match' => 'all']]],
    'a permission that is only a name' => ['x-permissions', ['edit']],
    'text' => ['x-permissions', 'edit'],
    'an ability that is only a name' => ['x-abilities', ['read']],
    'abilities of no list' => ['x-abilities', [['match' => 'any']]],
]);

it('publishes every grant the schema lists', function () use ($by, $read, $published): void {
    $schema = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/docs/design/multi-language/facts.schema.json'), true);
    $grants = $schema['$defs']['grants']['items']['properties']['grant']['enum'];

    expect(count($grants))->toBeGreaterThan(3);
    foreach ($grants as $grant) {
        $fact = $read([...(new AuthorizationFact([], $by))->toArray(), 'requires' => [['grant' => $grant, 'match' => 'any', 'values' => ['a']]]]);
        expect($fact)->not->toBeNull($grant)
            ->and(count($published($fact)))->toBe(2, $grant);
    }
});

it('lets the highest rank say who gets in, then the first stated', function () use ($by): void {
    $operation = new OperationDraft;
    $operation->state(new SecurityFact([['first' => []]], $by));
    $operation->state(new SecurityFact([['second' => []]], $by));
    expect($operation->freeze()->security)->toBe([['first' => []]]);

    $operation->state(new SecurityFact([], Contribution::attribute()));
    expect($operation->freeze()->security)->toBe([]);
});

/** Any of these with its bad part left out would say the operation is easier to call than it is. */
it('refuses the whole of a fact it can read only in part', function (Fact $fact, array $change, string $problem) use ($read, &$problems): void {
    $sent = [...$fact->toArray(), ...$change];

    expect($read($sent))->toBeNull()
        ->and($problems)->toContain('fact'.$problem)
        ->and(FactReader::mayRestrict($sent))->toBeTrue();
})->with(static function () use ($by): iterable {
    $security = new SecurityFact([['key' => []]], $by);
    foreach ([
        'none' => [null, ' is not a list of requirements.'],
        'one, not in a list' => [['key' => []], ' is not a list of requirements.'],
        'one that is a list' => [[['key' => ['a']], []], '[1] is not an object.'],
        'one that is a word' => [['key'], '[0] is not an object.'],
        'a scheme with no name' => [[['' => []]], '[0][0] is not text without control characters.'],
        'a scheme that is on' => [[['key' => true]], '[0].key is not a list.'],
        'a scope that is a number' => [[['key' => ['a', 1]]], '[0].key[1] is not text without control characters.'],
    ] as $name => [$anyOf, $problem]) {
        yield 'requirements: '.$name => [$security, ['anyOf' => $anyOf], '.anyOf'.$problem];
    }

    $asked = ['grant' => 'permission', 'match' => 'any', 'values' => ['a'], 'realm' => null];
    $authorization = new AuthorizationFact([$asked], $by);
    $asked = array_filter($asked);
    foreach ([
        'none' => [null, ' is not a list of requirements.'],
        'an empty list' => [[], ' is not a list of requirements.'],
        'one that is a word' => [['a'], '[0] is not an object.'],
        'a grant nobody defined' => [[[...$asked, 'grant' => 'plan']], '[0].grant is not one this reads, which is permission or role or roleOrPermission or tokenAbility.'],
        'a match nobody defined' => [[[...$asked, 'match' => 'most']], '[0].match is not one this reads, which is any or all.'],
        'one that asks for nothing' => [[[...$asked, 'values' => []]], '[0].values names nothing to ask for.'],
        'a value that is a number' => [[[...$asked, 'values' => ['a', 1]]], '[0].values[1] is not text without control characters.'],
        'a realm that is a number' => [[[...$asked, 'realm' => 1]], '[0].realm is not text without control characters.'],
        'a condition nobody defined' => [[[...$asked, 'unless' => 'owner']], '[0] has a `unless`, which is not read.'],
        'a realm for a token' => [[[...$asked, 'grant' => 'tokenAbility', 'realm' => 'staff']], '[0] asks for what the document has no way to say.'],
        // `x-permissions` always means any of them, so this would publish as less than it asks.
        'every permission in one requirement' => [[[...$asked, 'match' => 'all']], '[0] asks for what the document has no way to say.'],
    ] as $name => [$requires, $problem]) {
        yield 'grants: '.$name => [$authorization, ['requires' => $requires], '.requires'.$problem];
    }

    foreach (['security' => $security, 'authorization' => $authorization] as $kind => $fact) {
        yield $kind.' about something else' => [$fact, ['affects' => 'operation'], '.affects is not one this reads, which is security.'];
        yield $kind.' in the core\'s own layer' => [$fact, ['layer' => 'overlay'], '.layer is not one an adapter may claim.'];
        yield $kind.' with a member nobody defined' => [$fact, ['alsoNeeds' => ['mfa']], ' has a `alsoNeeds`, which is not read.'];
        yield $kind.' of a rank in words' => [$fact, ['specificity' => '1'], '.specificity is not a whole number.'];
    }
});

it('states nothing the document has no way to say', function (array $requirement) use ($by): void {
    expect(fn (): AuthorizationFact => new AuthorizationFact([$requirement], $by))->toThrow(LogicException::class);
})->with([
    'every one of several roles' => [['grant' => 'role', 'match' => 'all', 'values' => ['a', 'b'], 'realm' => null]],
    'a token\'s ability in a realm' => [['grant' => 'tokenAbility', 'match' => 'any', 'values' => ['a'], 'realm' => 'staff']],
]);
