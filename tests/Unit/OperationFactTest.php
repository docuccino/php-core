<?php

declare(strict_types=1);

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Facts\FactReader;
use Docuccino\Core\Facts\OperationFact;
use Docuccino\Core\Facts\ValueReader;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Provenance\Source;
use Docuccino\Core\Support\JsonValue;

/* What an adapter says of an operation as a whole, in any number of facts, each saying any part of it. */

$by = Contribution::attribute(new Source('app/Links.php', 3, 'App\Links::show'));
$read = static function (array $fact) use (&$problems): ?OperationFact {
    $reader = new ValueReader;
    $read = FactReader::read(JsonValue::decode((string) json_encode($fact)), 'fact', $reader);
    $problems = $reader->problems();
    assert($read === null || $read instanceof OperationFact);

    return $read;
};

it('publishes each part, and reads it back', function (array $parts, array $published) use ($by, $read, &$problems): void {
    $fact = new OperationFact($by, ...$parts);
    $operation = new OperationDraft;
    $operation->set('requestBody', ['content' => ['application/json' => ['schema' => ['type' => 'object']]]], Contribution::inference());
    $operation->state($fact);
    $out = $operation->freeze()->toArray();
    $facts = $out['x-docuccino']['facts'] ?? [];
    unset($out['x-docuccino'], $out['responses'], $out['parameters'], $out['requestBody']['content']);

    expect(array_filter([...$out, 'facts' => $facts], static fn (mixed $value): bool => $value !== []))->toBe($published)
        ->and($read($fact->toArray()))->toEqual($fact)
        ->and($problems)->toBe([])
        ->and($fact->saysNothing())->toBe($parts === []);
})->with([
    'nothing' => [[], []],
    'an id' => [['operationId' => 'links.show'], ['operationId' => 'links.show']],
    'a summary' => [['summary' => 'Shows one.'], ['summary' => 'Shows one.']],
    'an empty summary, which is not an absent one' => [['summary' => ''], ['summary' => '']],
    'a description' => [['description' => "Two\nlines – ünïcode."], ['description' => "Two\nlines – ünïcode."]],
    'tags, in order' => [['tags' => ['b', 'a']], ['tags' => ['b', 'a']]],
    'a deprecation' => [['deprecated' => true], ['deprecated' => true]],
    'a deprecation denied, which is not an absent one' => [['deprecated' => false], ['deprecated' => false]],
    'an internal one' => [['internal' => true], ['x-internal' => true]],
    'one that is not internal' => [['internal' => false], ['x-internal' => false]],
    'where it is served from' => [['servers' => [['url' => 'https://{a}.example.com', 'description' => 'A.', 'variables' => ['a' => ['enum' => ['b'], 'default' => 'b', 'description' => 'B.']]]]], ['servers' => [['url' => 'https://{a}.example.com', 'description' => 'A.', 'variables' => ['a' => ['enum' => ['b'], 'default' => 'b', 'description' => 'B.']]]]]],
    'the id its route shares' => [['operationId' => 'links.update.patch', 'routeOperationId' => 'links.update'], ['operationId' => 'links.update.patch', 'facts' => ['routeOperationId' => 'links.update']]],
    'how to fill in the body' => [['requestDescription' => 'Send it whole.'], ['requestBody' => ['description' => 'Send it whole.']]],
]);

it('lets each part go to the highest rank, then to the first stated', function () use ($by): void {
    $operation = new OperationDraft;
    $operation->state(new OperationFact(Contribution::docblock(), summary: 'Docblock.', description: 'Docblock.'));
    $operation->state(new OperationFact($by, summary: 'First.'));
    $operation->state(new OperationFact($by, summary: 'Second.', deprecated: true));
    $out = $operation->freeze()->toArray();

    expect([$out['summary'], $out['description'], $out['deprecated']])->toBe(['First.', 'Docblock.', true])
        ->and(array_column($out['x-docuccino']['provenance'][0]['overrode'], 'value'))->toBe(['Docblock.', 'Second.']);
});

it('leaves out only the part it cannot read', function (string $part, mixed $sent, string $problem) use ($by, $read, &$problems): void {
    $fact = [...(new OperationFact($by, summary: 'Kept.', deprecated: true))->toArray(), $part => $sent];
    $expected = new OperationFact($by, summary: $part === 'summary' ? null : 'Kept.', deprecated: $part === 'deprecated' ? null : true);

    expect($read($fact))->toEqual($expected)
        ->and($problems)->toBe(['fact'.$problem]);
})->with([
    'an id that ends a line' => ['operationId', "a\n", '.operationId is not text without control characters.'],
    'an id that is a number' => ['operationId', 1, '.operationId is not text without control characters.'],
    'a shared id that is a number' => ['routeOperationId', 1, '.routeOperationId is not text without control characters.'],
    'a summary that is a list' => ['summary', ['a'], '.summary is not text.'],
    'a description of null' => ['description', null, '.description is not text.'],
    'one tag' => ['tags', 'a', '.tags is not a list.'],
    'a tag that is not text' => ['tags', ['a', 1], '.tags[1] is not text without control characters.'],
    'a deprecation in words' => ['deprecated', 'yes', '.deprecated is not true or false.'],
    'a body described by a number' => ['requestDescription', 1, '.requestDescription is not text.'],
    'servers that are none' => ['servers', [], '.servers is empty.'],
    'a server that is a url' => ['servers', ['https://a.example.com'], '.servers[0] is not an object.'],
    'a server with no url' => ['servers', [['description' => 'A.']], '.servers[0].url is not text without control characters.'],
    'a server variable with no default' => ['servers', [['url' => 'https://{a}', 'variables' => ['a' => ['enum' => ['b']]]]], '.servers[0].variables.a is not a variable with a `default`, and an `enum` only where it is one of a few.'],
    'a server variable that is one of none' => ['servers', [['url' => 'https://{a}', 'variables' => ['a' => ['enum' => [], 'default' => 'b']]]], '.servers[0].variables.a is not a variable with a `default`, and an `enum` only where it is one of a few.'],
    'a member nobody defined' => ['summery', 'a', ' has a `summery`, which is not read.'],
]);

it('refuses one it cannot place', function (array $change) use ($by, $read, &$problems): void {
    expect($read([...(new OperationFact($by, summary: 'A.'))->toArray(), ...$change]))->toBeNull()
        ->and($problems)->toHaveCount(1);
})->with([
    'about something else' => [['affects' => 'query']],
    'in the core\'s own layer' => [['layer' => 'config']],
    'internal in words' => [['internal' => 'yes']],
    'internal by null' => [['internal' => null]],
]);
