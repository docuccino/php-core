<?php

declare(strict_types=1);

use Docuccino\Core\Facts\AuthorizationFact;
use Docuccino\Core\Facts\BodyFact;
use Docuccino\Core\Facts\Fact;
use Docuccino\Core\Facts\FactsBundle;
use Docuccino\Core\Facts\OperationFact;
use Docuccino\Core\Facts\ParameterFact;
use Docuccino\Core\Facts\ResponseFact;
use Docuccino\Core\Facts\SecurityFact;
use Docuccino\Core\Patch\Contribution;

/*
 * A webhook is an operation somebody else answers. It has no path and nobody calls it, so nothing says who may, but
 * whether outsiders may be shown it at all is one of its facts.
 */

$by = Contribution::attribute();
$body = new BodyFact(['type' => 'string'], ['application/json'], true, $by);

/** @param  list<array<string, mixed>>  $webhooks */
$read = static fn (mixed $webhooks, array $types = []): FactsBundle => FactsBundle::read((string) json_encode(['facts' => '0.1',  'adapter' => [], 'packages' => [], 'types' => (object) $types, 'operations' => [], 'webhooks' => $webhooks]));

it('reads each webhook in the order it was sent, by name and method', function () use ($read, $body, $by): void {
    $internal = new OperationFact($by, internal: true);
    $bundle = $read([
        ['name' => 'b', 'method' => 'POST', 'facts' => [$internal->toArray(), $body->toArray()]],
        ['name' => 'a', 'method' => 'PUT', 'facts' => []],
        ['name' => 'a', 'method' => 'POST', 'facts' => []],
    ]);

    expect($bundle->webhooks())->toEqual([
        ['name' => 'b', 'method' => 'POST', 'facts' => [$internal, $body]],
        ['name' => 'a', 'method' => 'PUT', 'facts' => []],
        ['name' => 'a', 'method' => 'POST', 'facts' => []],
    ])->and($bundle->problems())->toBe([]);
});

it('never takes a webhook for an operation, or an operation for a webhook', function () use ($body): void {
    $bundle = FactsBundle::read((string) json_encode([
        'facts' => '0.1',

        'adapter' => [],
        'packages' => [],
        'types' => new stdClass,
        'operations' => [['method' => 'POST', 'path' => '/webhooks.a', 'handler' => 'a', 'security' => [], 'authorization' => [], 'facts' => []]],
        'webhooks' => [['name' => 'a', 'method' => 'POST', 'facts' => [$body->toArray()]]],
    ]));

    expect($bundle->facts('POST', '/webhooks.a'))->toBe([])
        ->and($bundle->webhooks())->toHaveCount(1)
        ->and($bundle->problems())->toBe([]);
});

it('leaves out a webhook it cannot place, or cannot be sure outsiders may see', function (array $change, string $problem) use ($read): void {
    $bundle = $read([[...['name' => 'a', 'method' => 'POST', 'facts' => []], ...$change], ['name' => 'b', 'method' => 'POST', 'facts' => []]]);

    expect(array_column($bundle->webhooks(), 'name'))->toBe(['b'])
        ->and($bundle->problems())->toContain($problem);
})->with([
    'no name' => [['name' => ''], 'webhooks[0].name is not text of 1 to 512 characters, none of them a control character.'],
    'a method nobody defined' => [['method' => 'SEND'], 'webhooks[0].method is not one this reads, which is GET or PUT or POST or DELETE or OPTIONS or HEAD or PATCH or TRACE or QUERY.'],
    'no facts' => [['facts' => null], 'webhooks[0].facts is not a list, so its operation is left out.'],
    'whether it is internal, unread' => [['facts' => [['fact' => 'operation', 'affects' => 'operation', 'producer' => 'attribute', 'layer' => 'attribute', 'internal' => 'yes']]], 'webhooks[0].facts[0] may say who can use the operation, so the operation is left out.'],
]);

it('leaves out both of two webhooks with one name and method', function () use ($read, $by): void {
    $bundle = $read([
        ['name' => 'a', 'method' => 'POST', 'facts' => []],
        ['name' => 'a', 'method' => 'POST', 'facts' => [(new OperationFact($by, internal: true))->toArray()]],
    ]);

    expect($bundle->webhooks())->toBe([])
        ->and($bundle->problems())->toBe(['webhooks[1] is a second entry for one webhook, so the webhook is left out.']);
});

it('leaves out a webhook that an entry written another way may restrict', function (array $twin) use ($read, $by): void {
    $entries = [
        ['name' => 't', 'method' => 'POST', 'facts' => []],
        [...['name' => 't', 'method' => 'POST', 'facts' => [(new OperationFact($by, internal: true))->toArray()]], ...$twin],
    ];

    expect($read($entries)->webhooks())->toBe([])
        ->and($read(array_reverse($entries))->webhooks())->toBe([]);
})->with([
    'a method in lower case' => [['method' => 'post']],
    'a method with a space' => [['method' => ' POST']],
    'a name that ends its line' => [['name' => "t\n"]],
]);

it('takes no word on who calls a webhook or on a path it does not have', function (Fact $fact, array $left) use ($read): void {
    $bundle = $read([['name' => 'a', 'method' => 'POST', 'facts' => [$fact->toArray()]]]);

    expect($bundle->webhooks())->toBe($left)
        ->and($bundle->problems())->toContain('webhooks[0].facts[0] is about who calls it or the path it is at, and a webhook has neither.');
})->with([
    'who may call it' => [new SecurityFact([['key' => []]], $by), []],
    'what a caller was granted' => [new AuthorizationFact([['grant' => 'permission', 'match' => 'any', 'values' => ['posts.edit'], 'realm' => null]], $by), []],
    'a parameter in its path' => [new ParameterFact('path', 'id', ['type' => 'string'], null, $by), [['name' => 'a', 'method' => 'POST', 'facts' => []]]],
]);

it('accepts anything where what a webhook sends is of a type that was not read', function () use ($read, $by): void {
    $sent = new BodyFact(['$ref' => '#/components/schemas/Gone'], ['application/json'], true, $by);
    $facts = $read([['name' => 'a', 'method' => 'POST', 'facts' => [$sent->toArray()]]])->webhooks()[0]['facts'];

    expect($facts)->toEqual([new BodyFact([], ['application/json'], true, $by)]);
});

it('promises no body where an answer to a webhook was not read', function () use ($read): void {
    $lost = ['fact' => 'response', 'affects' => 'response:202', 'producer' => 'nobody', 'layer' => 'attribute', 'status' => 202];
    $facts = $read([['name' => 'a', 'method' => 'POST', 'facts' => [$lost]]])->webhooks()[0]['facts'];

    expect(array_map(static fn (Fact $fact): array => $fact instanceof ResponseFact ? [$fact->status, $fact->schema] : [], $facts))->toBe([['202', []]]);
});
