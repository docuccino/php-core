<?php

declare(strict_types=1);

use Docuccino\Core\Facts\FactsBundle;
use Docuccino\Core\Links\BindingTake;
use Docuccino\Core\Links\BodyGive;
use Docuccino\Core\Links\DeclaredLink;
use Docuccino\Core\Links\OperationLinks;
use Docuccino\Core\Provenance\Source;

/*
 * A link that is missing costs a reader a shortcut, and a wrong one sends a client to the wrong record. So whatever
 * is not wholly understood makes no link, and never takes the operation with it.
 */

/** @param  list<array<string, mixed>>  $facts */
$read = static fn (mixed $links, array $facts = []): FactsBundle => FactsBundle::read((string) json_encode([
    'facts' => '0.1',

    'adapter' => [],
    'packages' => [],
    'types' => new stdClass,
    'operations' => [['method' => 'GET', 'path' => '/posts/{post}', 'handler' => 'a', 'security' => [], 'authorization' => [], 'links' => $links, 'facts' => $facts]],
]));

$links = static fn (FactsBundle $bundle): ?OperationLinks => $bundle->links('GET', '/posts/{post}');

$take = ['resource' => 'Post', 'key' => 'id', 'scopedTo' => 'user'];
$give = ['status' => '200', 'resource' => 'Post', 'key' => 'id', 'pointer' => '/data/id', 'body' => 'PostResource'];
$declared = ['operation' => 'posts.show', 'parameters' => ['post' => '$response.body#/data/id', 'deep' => ['a' => 1.0]], 'name' => 'Show', 'status' => '200', 'description' => 'Its post.', 'layer' => 'attribute', 'source' => ['file' => 'app/A.go', 'line' => 3]];

it('reads back everything an operation can be linked by', function () use ($read, $links): void {
    $sent = new OperationLinks(
        ['post' => new BindingTake('Post', 'id', 'user'), 'user' => new BindingTake('User', 'slug')],
        [new BodyGive('200', 'Post', 'id', '/data/id', 'PostResource')],
        [new DeclaredLink('posts.show', ['post' => '$response.body#/data/id'], 'Show', '200', 'Its post.', source: new Source('app/A.go', 3)), new DeclaredLink('GET /posts')],
        ['An enum has no value to send.'],
    );
    $bundle = $read(json_decode($sent->toJson()));

    expect($links($bundle))->toEqual($sent)
        ->and($bundle->problems())->toBe([]);
});

it('tells an operation that says nothing of links from one that is not there', function () use ($read, $links): void {
    expect($links($read((object) [])))->toEqual(new OperationLinks)
        ->and($read((object) [])->links('GET', '/posts'))->toBeNull()
        ->and($links(FactsBundle::read('{"facts":"0.1","adapter":{},"packages":{},"types":{},"operations":[]}')))->toBeNull();
});

it('leaves out a part it cannot read whole, and keeps the operation and the part beside it', function (string $member, array $part, array $beside) use ($read, $links): void {
    $bundle = $read([$member => $member === 'takes' ? ['bad' => $part, 'good' => $beside] : [$part, $beside]]);

    expect($links($bundle)?->{$member})->toHaveCount(1)
        ->and($bundle->facts('GET', '/posts/{post}'))->toBe([])
        ->and($bundle->problems())->toContain("operations[0].links.{$member}.".($member === 'takes' ? 'bad' : '0').' is not something a link can be made of, so it is left out.');
})->with([
    'a scope that is no name, without which it would link anywhere' => ['takes', [...$take, 'scopedTo' => 3], $take],
    'a condition nobody defined' => ['takes', [...$take, 'onlyIf' => 'published'], $take],
    'no column' => ['takes', ['resource' => 'Post'], $take],
    'a pointer that is none' => ['gives', [...$give, 'pointer' => 'data.id'], $give],
    'a pointer that ends its line' => ['gives', [...$give, 'pointer' => "/data\n"], $give],
    'a status that is none' => ['gives', [...$give, 'status' => 'abc'], $give],
    'a record whose name ends its line' => ['gives', [...$give, 'resource' => "Post\n"], $give],
    'a name of nothing' => ['declared', [...$declared, 'name' => ''], $declared],
    'a status that is no text' => ['gives', [...$give, 'status' => 200], $give],
    'a link to nothing' => ['declared', array_diff_key($declared, ['operation' => true]), $declared],
    'a layer an adapter may not claim' => ['declared', [...$declared, 'layer' => 'config'], $declared],
    'a source on this machine' => ['declared', [...$declared, 'source' => ['file' => '/srv/app/A.go']], $declared],
    'parameters that have no names' => ['declared', [...$declared, 'parameters' => 'all'], $declared],
]);

it('reports links of another shape, and keeps the operation', function (mixed $sent, string $problem) use ($read): void {
    $bundle = $read($sent);

    expect($bundle->facts('GET', '/posts/{post}'))->toBe([])
        ->and($bundle->problems())->toBe([$problem]);
})->with([
    'no object' => ['none', 'operations[0].links is not an object.'],
    'takes in a list' => [['takes' => [1]], 'operations[0].links.takes is not an object.'],
    'a give that is no object' => [['gives' => [1]], 'operations[0].links.gives.0 is not an object.'],
    'gives in no list' => [['gives' => 'id'], 'operations[0].links.gives is not a list.'],
    'a member nobody defined' => [['wants' => []], 'operations[0].links has a `wants`, which is not read.'],
]);

it('lists so many problems and counts the rest', function () use ($read): void {
    $problems = $read(['gives' => array_fill(0, 200_000, 1)])->problems();

    expect($problems)->toHaveCount(1_001)
        ->and($problems[999])->toBe('operations[0].links.gives.999 is not an object.')
        ->and($problems[1_000])->toBe('bundle has 199000 more problems, which are not listed.');
});

it('does not trust what an operation gives where an answer of it was not read', function () use ($read, $links, $take, $give): void {
    $lost = ['fact' => 'response', 'affects' => 'response:200', 'producer' => 'nobody', 'layer' => 'inference', 'status' => 200];
    $found = $links($read(['takes' => ['post' => $take], 'gives' => [$give]], [$lost]));

    expect($found?->gives)->toBe([])
        ->and($found?->takes)->toEqual(['post' => new BindingTake('Post', 'id', 'user')]);
});
