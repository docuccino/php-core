<?php

declare(strict_types=1);

use Docuccino\Core\Draft\JoinedBody;
use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Draft\ResponseDraft;
use Docuccino\Core\Extensions\Validation\ResponseDraftApplier;
use Docuccino\Core\Facts\ErrorName;
use Docuccino\Core\Patch\Contribution;

/**
 * The bodies a status is returned with and thrown with ({@see JoinedBody}).
 *
 * @param  array<string, mixed>  $members
 * @return array<string, mixed>
 */
function objectOf(array $members, ?array $required = null): array
{
    return ['type' => 'object', 'properties' => $members, 'required' => $required ?? array_keys($members)];
}

/** @return array{schema: array<string, mixed>, by: Contribution, name: ?ErrorName} */
function thrownAs(array $schema, ?ErrorName $name = null): array
{
    return ['schema' => $schema, 'by' => Contribution::fallback(), 'name' => $name];
}

/** An operation that returns `$returned` as JSON at 409 and throws each of `$thrown` there. */
function refusing(array $returned, array $thrown, string $producer = 'integration:app', bool $isReturnedLast = false): OperationDraft
{
    $operation = new OperationDraft;
    $returns = static fn () => $operation->answer('409', static function (ResponseDraft $response) use ($returned): void {
        foreach ($returned as $mediaType => $schema) {
            $body = $response->content($mediaType);
            foreach ($schema as $keyword => $value) {
                $body->set($keyword, $value, Contribution::inference());
            }
        }
    });

    $isReturnedLast || $returns();
    foreach ($thrown as $mediaType => $schema) {
        $mapped = new ResponseDraft('409');
        $mapped->claimComponentName('Conflict', Contribution::integration('app'));
        foreach ($schema as $keyword => $value) {
            $mapped->content($mediaType)->set($keyword, $value, Contribution::integration('app'));
        }
        (new ResponseDraftApplier)->apply($operation, $mapped, $producer);
    }
    $isReturnedLast && $returns();

    return $operation;
}

/** @return array<string, mixed> */
function refusal(OperationDraft $operation): array
{
    return $operation->freeze()->responses['409']->toArray();
}

$message = objectOf(['message' => ['type' => 'string']]);

it('publishes one body where one takes in the other', function (array $returned, array $thrown, bool $isThrown): void {
    $joined = JoinedBody::of($returned, [thrownAs($thrown, new ErrorName('Conflict'))]);

    // The wider one is true of both. Only where that is the error's own body is the error's name true of it.
    expect($joined->schema)->toBe($isThrown ? $thrown : $returned)
        ->and($joined->isThrown)->toBe($isThrown)
        ->and($joined->name?->name)->toBe($isThrown ? 'Conflict' : null);
})->with([
    'the same' => [$message, $message, true],
    'the error in other words' => [objectOf(['message' => ['type' => 'string', 'const' => 'Gone']]), $message, true],
    'the error with a description' => [objectOf(['message' => ['type' => 'string', 'description' => 'Why.']]), $message, true],
    'words of its own and no error of that text' => [['type' => 'string', 'const' => 'Gone'], ['type' => 'string'], true],
    'a member the error leaves out sometimes' => [$message, objectOf(['message' => ['type' => 'string'], 'code' => ['type' => 'integer']], ['message']), true],
    'a body of any shape' => [[], $message, false],
    'an object of any shape' => [['type' => 'object'], $message, false],
    'an object of any shape, beside one whose members may be left out' => [['type' => 'object'], objectOf(['message' => ['type' => 'string']], []), false],
    'a map of strings' => [['type' => 'object', 'additionalProperties' => ['type' => 'string']], $message, false],
    'a map of anything' => [['type' => 'object', 'additionalProperties' => true], $message, false],
    'an error with members of any name' => [$message, $message + ['additionalProperties' => true], true],
    'an error of any shape' => [$message, [], true],
    'a map in a map' => [['type' => 'object', 'additionalProperties' => ['type' => 'string']], ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'enum' => ['a']]], false],
]);

it('publishes both where each may send what the other never does', function (array $returned, array $thrown): void {
    expect(JoinedBody::of($returned, [thrownAs($thrown)])->schema)->toBe(['anyOf' => [$returned, $thrown]]);
})->with([
    'other members' => [objectOf(['gone' => ['type' => 'boolean']]), $message],
    'one member more' => [objectOf(['message' => ['type' => 'string'], 'code' => ['type' => 'integer']]), $message],
    'one member fewer' => [$message, objectOf(['message' => ['type' => 'string'], 'code' => ['type' => 'integer']])],
    'a member of another type' => [objectOf(['message' => ['type' => 'integer']]), $message],
    'a member not always sent' => [objectOf(['message' => ['type' => 'string']], []), objectOf(['message' => ['type' => 'string', 'minLength' => 1], 'code' => ['type' => 'integer']])],
    'a member only the error always sends' => [objectOf(['message' => ['type' => 'string', 'const' => 'a']], []), $message],
    'other words' => [['type' => 'string', 'const' => 'a'], ['type' => 'string', 'const' => 'b']],
    'a map of numbers' => [['type' => 'object', 'additionalProperties' => ['type' => 'integer']], $message],
    'a map that takes in no list' => [['type' => 'object', 'additionalProperties' => true], ['type' => 'array', 'items' => ['type' => 'string']]],
    'members of any name beside those known' => [objectOf(['message' => ['type' => 'string'], 'code' => ['type' => 'string']]), $message + ['additionalProperties' => ['type' => 'integer']]],
    'shapes that are only referred to' => [['$ref' => '#/components/schemas/A'], ['$ref' => '#/components/schemas/B']],
]);

it('says the same whatever order the errors are in', function () use ($message): void {
    $thrown = [
        thrownAs($message, new ErrorName('Conflict', isStatusDefault: true)),
        thrownAs(objectOf(['code' => ['type' => 'integer']]), new ErrorName('Coded')),
        thrownAs(objectOf(['message' => ['type' => 'string', 'const' => 'No.']]), new ErrorName('Refused')),
        thrownAs($message, new ErrorName('Stale')),
    ];
    $orders = [[0, 1, 2, 3], [3, 2, 1, 0], [2, 0, 3, 1], [1, 3, 0, 2]];
    $joined = array_map(static fn (array $order): array => JoinedBody::of(objectOf(['message' => ['type' => 'string', 'const' => 'Mine.']]), array_map(static fn (int $at): array => $thrown[$at], $order))->schema, $orders);

    // The name somebody chose for the message, and each error once.
    expect(array_unique($joined, SORT_REGULAR))->toHaveCount(1)
        ->and(array_map(static fn (array $body): string => $body['x-docuccino']['facts']['component'], $joined[0]['anyOf']))->toEqualCanonicalizing(['Coded', 'Stale']);
});

it('publishes the body of each error where only errors are sent', function (string $first, string $second): void {
    $operation = new OperationDraft;
    foreach ([$first, $second] as $member) {
        $mapped = new ResponseDraft('409');
        $mapped->claimComponentName('Conflict', Contribution::integration('app'), isStatusDefault: true);
        $mapped->content('application/json')->set('type', 'object', Contribution::integration('app'));
        $mapped->content('application/json')->set('properties', [$member => ['type' => 'string']], Contribution::integration('app'));
        $mapped->content('application/json')->set('required', [$member], Contribution::integration('app'));
        (new ResponseDraftApplier)->apply($operation, $mapped, 'integration:app');
    }
    $response = refusal($operation);
    $schema = $response['content']['application/json']['schema'];

    // One body with the members of the last would call the answer of the other invalid.
    expect(array_map(static fn (array $body): array => $body['required'], $schema['anyOf']))->toEqualCanonicalizing([['code'], ['message']])
        ->and($schema)->not->toHaveKeys(['type', 'properties', 'required'])
        // Both go by the name of the status, so it is the name of what the status answers with and of neither.
        ->and($response['x-docuccino']['facts']['component'])->toBe('Conflict')
        ->and(json_encode($schema['anyOf']))->not->toContain('Conflict');
})->with(['one way' => ['message', 'code'], 'the other' => ['code', 'message']]);

it('publishes errors that are sent the same body as that one', function () use ($message): void {
    $joined = JoinedBody::of(null, [thrownAs($message, new ErrorName('Conflict')), thrownAs($message, new ErrorName('Conflict')), thrownAs(objectOf(['message' => ['type' => 'string', 'const' => 'No.']]))]);

    expect($joined->schema)->toBe($message)->and($joined->name?->name)->toBe('Conflict');
});

it('leaves the name of the status with the body stated with most authority', function (bool $isReversed) use ($message): void {
    $thrown = [
        ['by' => Contribution::integration('framework-errors')] + thrownAs(objectOf(['errors' => ['type' => 'object']]), new ErrorName('UnprocessableEntity', isStatusDefault: true)),
        thrownAs($message, new ErrorName('UnprocessableEntity', isStatusDefault: true)),
    ];
    $joined = JoinedBody::of(null, $isReversed ? array_reverse($thrown) : $thrown);

    // Given to both it would be the name of neither, here and in every operation that sends the first alone.
    expect(array_map(static fn (array $body): array => [array_keys($body['properties']), $body['x-docuccino']['facts']['component'] ?? null], $joined->schema['anyOf']))
        ->toEqualCanonicalizing([[['errors'], 'UnprocessableEntity'], [['message'], null]])
        ->and($joined->isOfStatus)->toBeFalse();
})->with([false, true]);

it('gives a body two errors named differently neither name', function () use ($message): void {
    $of = static fn (ErrorName ...$names): ?ErrorName => JoinedBody::of($message, array_map(static fn (ErrorName $name): array => thrownAs($message, $name), $names))->name;

    expect($of(new ErrorName('A'), new ErrorName('B')))->toBeNull()
        ->and($of(new ErrorName('A', description: 'One.'), new ErrorName('A', description: 'One.'))?->description)->toBe('One.');
});

it('joins each error whichever ranks higher and whichever was stated first', function (string $producer, bool $isReturnedLast): void {
    $response = refusal(refusing(['application/json' => ['type' => 'integer', 'const' => 5]], ['application/json' => ['type' => 'string']], $producer, $isReturnedLast));
    $schema = $response['content']['application/json']['schema'];

    expect($schema['anyOf'])->toBe([['type' => 'integer', 'const' => 5], ['type' => 'string', 'x-docuccino' => ['facts' => ['component' => 'Conflict']]]])
        ->and($schema)->not->toHaveKeys(['type', 'const'])
        ->and(array_merge(...array_column($schema['x-docuccino']['provenance'], 'fields')))->toBe(['anyOf', 'anyOf'])
        ->and($response['x-docuccino']['facts'] ?? [])->not->toHaveKey('component');
})->with(['fallback', 'integration:app'])->with(['returned first' => [false], 'returned last' => [true]]);

it('publishes no const of the action’s own over the words an error may have', function (string $producer): void {
    $schema = refusal(refusing(['application/json' => ['type' => 'string', 'const' => 'Gone']], ['application/json' => ['type' => 'string']], $producer))['content']['application/json']['schema'];

    expect(array_diff_key($schema, ['x-docuccino' => true]))->toBe(['type' => 'string']);
})->with(['fallback', 'integration:app']);

it('keeps a body of any shape true, and the error’s name off it', function (): void {
    $response = refusal(refusing(['application/json' => []], ['application/json' => ['type' => 'string']]));

    expect(array_diff_key($response['content']['application/json']['schema'], ['x-docuccino' => true]))->toBe([])
        ->and($response['x-docuccino']['facts'] ?? [])->not->toHaveKey('component');
});

it('publishes a problem beside the JSON an action returns, a file beside an error, and an error beside no body', function (array $returned, string $mediaType): void {
    $response = refusal(refusing($returned, [$mediaType => ['type' => 'string']]));

    expect(array_keys($response['content']))->toEqualCanonicalizing([...array_keys($returned), $mediaType])
        ->and($response['content'][$mediaType]['schema']['type'])->toBe('string')
        ->and($response['x-docuccino']['facts']['component'])->toBe('Conflict');
})->with([
    'a problem' => [['application/json' => ['type' => 'integer']], 'application/problem+json'],
    'a file' => [['application/pdf' => ['type' => 'string', 'format' => 'binary']], 'application/json'],
    'no body' => [[], 'application/json'],
]);

it('names the body after the error that sends it, not after the one that named the response', function (): void {
    $operation = refusing(['application/json' => ['type' => 'string', 'const' => 'Gone']], ['application/json' => ['type' => 'string', 'const' => 'Stale']]);
    $wider = new ResponseDraft('409');
    $wider->claimComponentName('Worded', Contribution::integration('app'));
    $wider->content('application/json')->set('type', 'string', Contribution::integration('app'));
    (new ResponseDraftApplier)->apply($operation, $wider, 'integration:app');
    $response = refusal($operation);

    expect($response['x-docuccino']['facts'] ?? [])->not->toHaveKey('component')
        ->and($response['content']['application/json']['schema']['type'])->toBe('string')
        ->and($response['content']['application/json']['schema']['x-docuccino']['facts']['component'])->toBe('Worded')
        ->and($response['content']['application/json']['schema']['x-docuccino'])->toHaveKey('provenance');
});

it('publishes a body an author says may be anything as that', function (): void {
    $operation = refusing(['application/json' => ['type' => 'integer']], ['application/json' => ['type' => 'string']]);
    $operation->answer('409', static fn (ResponseDraft $response) => $response->content('application/json')->declareShape([], Contribution::attribute()));

    expect(refusal($operation)['content']['application/json']['schema'])->not->toHaveKey('anyOf');
});

it('publishes what somebody who outranks both says is sent', function (Contribution $by, bool $isFirst): void {
    $operation = new OperationDraft;
    $correct = static fn () => $operation->answer('409', static fn (ResponseDraft $response) => $response->content('application/json')->declareShape(['type' => 'boolean'], $by));

    $isFirst && $correct();
    $operation->answer('409', static fn (ResponseDraft $response) => $response->content('application/json')->set('type', 'integer', Contribution::inference()));
    $mapped = new ResponseDraft('409');
    $mapped->content('application/json')->set('type', 'string', Contribution::fallback());
    (new ResponseDraftApplier)->apply($operation, $mapped, 'fallback');
    $isFirst || $correct();

    expect(array_diff_key(refusal($operation)['content']['application/json']['schema'], ['x-docuccino' => true]))->toBe(['type' => 'boolean']);
})->with([
    'an attribute' => [Contribution::attribute()],
    'a docblock' => [Contribution::docblock()],
    'an overlay' => [Contribution::overlay()],
    'the config' => [Contribution::config()],
    'an integration' => [Contribution::integration('acme')],
])->with(['before' => [true], 'after' => [false]]);

it('leaves a status a mapper answers with a shared response to that response', function (): void {
    $operation = refusing(['application/json' => ['type' => 'integer']], []);
    $mapped = new ResponseDraft('409');
    $mapped->setRef('#/components/responses/Problem', Contribution::integration('app'));
    (new ResponseDraftApplier)->apply($operation, $mapped, 'integration:app');

    // A reference states no body to join, so the returned one is not published: OpenAPI has no union of responses.
    expect($operation->freeze()->responses['409']->ref)->toBe('#/components/responses/Problem');
});
