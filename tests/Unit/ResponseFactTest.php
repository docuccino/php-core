<?php

declare(strict_types=1);

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Facts\ErrorName;
use Docuccino\Core\Facts\Fact;
use Docuccino\Core\Facts\FactsBundle;
use Docuccino\Core\Facts\ResponseExamplesFact;
use Docuccino\Core\Facts\ResponseFact;
use Docuccino\Core\Facts\SettledStatusFact;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Provenance\Source;
use Opis\JsonSchema\Validator;

/*
 * What an operation answers, out of a bundle. A fact that cannot be read leaves the document less exact and never
 * wrong: no answer it was about disappears, and no body keeps a shape that fact might have contradicted.
 */

/** A bundle of one operation with these facts, and whatever else is set at the top. */
$bundle = static fn (array $facts, array $with = []): string => (string) json_encode([
    'facts' => '0.1',
    'adapter' => ['name' => 'a', 'version' => '1', 'language' => 'go', 'framework' => 'b'],
    'packages' => new stdClass,
    'types' => new stdClass,
    'operations' => [['method' => 'GET', 'path' => '/links', 'handler' => 'links.Show', 'security' => [], 'authorization' => [], 'facts' => $facts]],
    ...$with,
], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);

/** What one status is published as, by status, with the marks of who said so left out. */
$published = static function (FactsBundle $read): array {
    $operation = new OperationDraft;
    foreach ($read->facts('GET', '/links') ?? throw new LogicException('The operation was left out.') as $fact) {
        $operation->state($fact);
    }

    $plain = static function (array $node) use (&$plain): array {
        unset($node['x-docuccino']);

        return array_map(static fn (mixed $value): mixed => is_array($value) ? $plain($value) : $value, $node);
    };

    return array_map($plain, $operation->freeze()->toArray()['responses'] ?? []);
};

/** @return array<string, mixed> */
$fact = static fn (string $status, array $members = []): array => [
    'fact' => preg_match('/^[45]/', $status) === 1 ? 'error' : 'response',
    'affects' => 'response:'.$status,
    'producer' => 'inference',
    'layer' => 'inference',
    'status' => ctype_digit($status) ? (int) $status : $status,
    ...$members,
];

$text = ['mediaType' => 'application/json', 'type' => ['kind' => 'scalar', 'scalar' => 'string']];

it('reads back every member of a fact', function (Fact $fact) use ($bundle): void {
    $types = ['Post' => ['name' => 'Post', 'schema' => ['type' => 'object']]];
    $json = $bundle([$fact->toArray()], ['types' => $types, 'responses' => ['Gone' => ['description' => 'Gone.']]]);
    $read = FactsBundle::read($json);
    $schema = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/docs/design/multi-language/facts.schema.json'));

    expect($read->problems())->toBe([])
        ->and($read->facts('GET', '/links'))->toEqual([$fact])
        ->and((new Validator)->validate(json_decode($json), $schema)->isValid())->toBeTrue();
})->with([
    'a status' => [fn () => new ResponseFact('204', Contribution::fallback())],
    'a range' => [fn () => new ResponseFact('3XX', Contribution::inference(), description: 'Elsewhere.')],
    'a status nobody read' => [fn () => new ResponseFact('default', Contribution::inference(), statusRead: false)],
    'everything about a body' => [fn () => new ResponseFact(
        '200',
        Contribution::integration('links', new Source('app/Links.php', 3, 'App\Links::show'), 0.5, 2),
        description: 'The link.',
        statusRead: true,
        mediaType: 'application/json',
        schema: ['$ref' => '#/components/schemas/Post'],
        isWhole: true,
        namesMediaType: true,
        typeDescription: 'A post.',
    )],
    'examples' => [fn () => new ResponseExamplesFact('200', 'application/json', Contribution::attribute(), ['example' => ['a' => 1.0, 'b' => null]], ['a'], ['Empty' => ['value' => []]])],
    'an example that is null' => [fn () => new ResponseExamplesFact('200', 'application/json', Contribution::fallback(), ['example' => null])],
    'a status somebody named' => [fn () => new SettledStatusFact('3XX', '302', Contribution::attribute())],
    'one that has gone again' => [fn () => new SettledStatusFact('default', null, Contribution::attribute())],
    'an error with a name' => [fn () => new ResponseFact('404', Contribution::attribute(), component: new ErrorName('NotFound', true, true, 'It is gone.'))],
    'the body of an error' => [fn () => new ResponseFact('404', Contribution::integration('acme'), component: new ErrorName('Gone'), mediaType: 'application/json', schema: ['type' => 'string'], isThrown: true)],
    'a shared error' => [fn () => new ResponseFact('410', Contribution::integration('acme'), reference: '#/components/responses/Gone')],
    'headers' => [fn () => new ResponseFact('429', Contribution::integration('limits'), headers: [
        'Retry-After' => ['description' => 'Seconds.', 'required' => true, 'schema' => ['type' => 'integer'], 'example' => 30],
        'X-Maybe' => ['schema' => ['type' => 'string', 'maxLength' => 5]],
        'X-Styled' => ['schema' => ['not' => ['type' => 'null']], 'style' => 'simple'],
    ])],
    'a body no neutral type says' => [fn () => new ResponseFact('200', Contribution::inference(), mediaType: 'application/json', schema: ['type' => 'object', 'properties' => [], 'minProperties' => 1])],
    'a body with a limit' => [fn () => new ResponseFact('200', Contribution::inference(), mediaType: 'application/json', schema: ['type' => 'string', 'enum' => ['a', 'b']])],
    'a body of any shape' => [fn () => new ResponseFact('200', Contribution::inference(), mediaType: 'image/png', schema: [])],
]);

it('keeps everything it says when it is given other schemas', function (): void {
    $header = ['schema' => ['type' => 'string'], 'required' => true];
    $fact = new ResponseFact('404', Contribution::integration('links'), 'Gone.', true, new ErrorName('NotFound'), '#/components/responses/Gone', ['X-A' => $header], 'text/csv', ['type' => 'string'], true, true, 'A post.', true);
    foreach ((new ReflectionMethod(ResponseFact::class, '__construct'))->getParameters() as $parameter) {
        // One left at its default here would be lost without this noticing.
        expect($fact->{$parameter->getName()})->not->toBe($parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null, $parameter->getName());
    }

    $integer = ['type' => 'integer'];
    expect(get_object_vars($fact->withSchemas(['' => $integer, 'header:X-A' => $integer])))
        ->toBe([...get_object_vars($fact), 'headers' => ['X-A' => ['schema' => $integer, 'required' => true]], 'schema' => $integer]);
});

/** A body of `null` is one the server sends, and no example is not that. */
it('publishes an example of null, whoever says it', function (string $layer) use ($bundle, $fact, $published): void {
    $body = $fact('200', ['mediaType' => 'application/json', 'type' => ['kind' => 'null']]);
    $example = ['fact' => 'response.examples', 'layer' => $layer, 'mediaType' => 'application/json'];
    $read = FactsBundle::read($bundle([$body, $fact('200', [...$example, 'example' => null])]));
    $without = FactsBundle::read($bundle([$body, $fact('200', [...$example, 'examples' => ['One' => ['value' => null]]])]));

    expect($read->problems())->toBe([])
        ->and($published($read)[200]['content']['application/json'])->toBe(['schema' => ['type' => 'null'], 'example' => null])
        ->and($published($without)[200]['content']['application/json'])->toBe(['schema' => ['type' => 'null'], 'examples' => ['One' => ['value' => null]]]);
})->with(['fallback', 'attribute']);

/** The draft takes a null keyword for none, so what is lost by that is named. */
it('names a keyword it leaves out because it is null', function () use ($bundle, $fact, $published): void {
    $read = FactsBundle::read($bundle([$fact('200', ['mediaType' => 'application/json', 'schema' => ['default' => null, 'title' => 'Post']])]));

    expect($read->problems())->toBe(['operations[0].facts[0].schema.default is null, which cannot be published here.'])
        ->and($published($read)[200]['content']['application/json']['schema'])->toBe(['title' => 'Post']);
});

/** How the names are spelled is a setting of the document, and an adapter cannot know it. */
it('spells the names of a closed list as the document says', function (string $naming, array $spellings) use ($bundle, $fact): void {
    $type = ['type' => ['kind' => 'scalar', 'scalar' => 'string'], 'constraints' => [['is' => 'oneOf', 'values' => ['a', 'b'], 'closed' => true, 'names' => ['First', 'Second']]]];
    $read = FactsBundle::read($bundle([$fact('200', ['mediaType' => 'application/json', ...$type, 'headers' => [['name' => 'X-Kind', ...$type]]])]));
    $operation = new OperationDraft(new RepresentationPolicy(enumNaming: $naming));
    foreach ($read->facts('GET', '/links') as $stated) {
        $operation->state($stated);
    }
    $answer = $operation->freeze()->toArray()['responses'][200];

    $names = static fn (array $schema): array => array_values(array_filter(array_keys($schema), static fn (string $key): bool => in_array($key, ['x-enum-varnames', 'x-enumNames'], true)));
    expect($read->problems())->toBe([])
        ->and($names($answer['content']['application/json']['schema']))->toBe($spellings)
        ->and($names($answer['headers']['X-Kind']['schema']))->toBe($spellings);
})->with([
    'both' => ['names', ['x-enum-varnames', 'x-enumNames']],
    'one' => ['x-enumNames', ['x-enumNames']],
    'none' => ['none', []],
]);

/** The other facts say the 200 is text. What was lost might have said it is something else. */
it('publishes a body of any shape at a status one of whose facts was not read', function (array $lost, string $problem) use ($bundle, $fact, $published, $text): void {
    $read = FactsBundle::read($bundle([
        $fact('200', [...$text, 'description' => 'Fine.', 'component' => 'Fine']),
        $fact('200', ['fact' => 'response.examples', 'mediaType' => 'application/json', 'example' => 'a']),
        [...$fact('200'), ...$lost],
        $fact('404', $text),
    ]));
    $answers = $published($read);

    expect(implode("\n", $read->problems()))->toContain($problem, 'so `200` is published with a body of any shape')
        ->and($answers[200])->toBe(['description' => 'Fine.', 'content' => ['application/json' => ['schema' => []], '*/*' => ['schema' => []]]])
        ->and($answers[404]['content'])->toBe(['application/json' => ['schema' => ['type' => 'string']]]);
})->with([
    'a type of no known kind' => [['mediaType' => 'application/json', 'type' => ['kind' => 'tuple']], 'type.kind'],
    'a field that cannot be read, deep in it' => [['mediaType' => 'application/json', 'type' => ['kind' => 'list', 'items' => ['kind' => 'object', 'fields' => [['name' => 'a', 'type' => ['kind' => 'tuple'], 'presence' => 'required']]]]], 'fields[0].type.kind'],
    'a type with a member nobody knows' => [['mediaType' => 'application/json', 'type' => ['kind' => 'scalar', 'scalar' => 'string', 'minLength' => 1]], 'minLength'],
    'both a type and a schema' => [['mediaType' => 'application/json', 'type' => ['kind' => 'null'], 'schema' => ['type' => 'null']], 'has a `type` and a `schema`'],
    'a schema that points out of the bundle' => [['mediaType' => 'application/json', 'schema' => ['$ref' => 'https://example.com/a.json']], 'schema'],
    'a type that is not in the bundle' => [['mediaType' => 'application/json', 'type' => ['kind' => 'ref', 'type' => 'Gone']], 'Gone'],
    'a type that is not in the bundle, under a not' => [['mediaType' => 'application/json', 'schema' => ['not' => ['$ref' => '#/components/schemas/Gone']]], 'Gone'],
    'a shared answer that is not in the bundle' => [['sharedResponse' => 'Gone'], 'Gone'],
    'a media type that is not text' => [['mediaType' => 1, 'type' => ['kind' => 'null']], 'mediaType'],
    'a body in no media type' => [['type' => ['kind' => 'null']], 'no media type'],
    'a claim to be whole that is no yes or no' => [['mediaType' => 'application/json', 'type' => ['kind' => 'null'], 'isWhole' => 1], 'isWhole'],
    'a status settled for something else' => [['fact' => 'response.settled', 'standIn' => '3XX'], 'stands in for'],
    'a layer nobody knows' => [['layer' => 'gossip'], 'layer'],
    'a kind of fact nobody knows' => [['fact' => 'response.stream'], 'response.stream'],
]);

/** An error a client is not told of is one it does not handle, so what may have been any status is `default`. */
it('publishes that something else may be answered where it cannot tell which status was lost', function (array $lost) use ($bundle, $fact, $published, $text): void {
    $answers = $published(FactsBundle::read($bundle([$fact('200', $text), $lost, $fact('404', $text)])));

    expect(array_keys($answers))->toBe([200, 404, 'default']);
    foreach ($answers as $answer) {
        expect($answer['content'])->toHaveKey('*/*', ['schema' => []])
            ->and(array_filter($answer['content'], static fn (array $media): bool => $media['schema'] !== []))->toBe([]);
    }
})->with([
    'a status that is none' => [['fact' => 'error', 'affects' => 'response', 'producer' => 'inference', 'layer' => 'inference', 'status' => 1000]],
    'no status' => [['fact' => 'error', 'affects' => 'response', 'producer' => 'inference', 'layer' => 'inference']],
    'two statuses' => [['fact' => 'error', 'affects' => 'response:404', 'producer' => 'inference', 'layer' => 'inference', 'status' => 410]],
    'a stand-in' => [['fact' => 'response', 'affects' => 'response:default', 'producer' => 'inference', 'layer' => 'inference', 'status' => 'default', 'type' => 1]],
    'an unknown kind that affects any' => [['fact' => 'response.stream', 'affects' => 'response', 'producer' => 'inference', 'layer' => 'inference']],
]);

/** The declared status takes over what the stand-in found, which the lost declaration may have replaced. */
it('does not give a status with a lost fact the body of the stand-in it retires', function (string $standIn, string $status) use ($bundle, $fact, $published, $text): void {
    $answers = $published(FactsBundle::read($bundle([
        $fact($standIn, [...$text, 'statusRead' => false]),
        $fact($status, ['fact' => 'response.settled', 'layer' => 'attribute', 'producer' => 'attribute', 'standIn' => $standIn]),
        $fact($status, ['layer' => 'attribute', 'producer' => 'attribute', 'mediaType' => 'application/json', 'type' => 1]),
    ])));

    expect(array_keys($answers))->toBe([(int) $status])
        ->and($answers[$status]['content'])->toBe(['application/json' => ['schema' => []], '*/*' => ['schema' => []]]);
})->with(['an unread status' => ['default', '200'], 'a redirect range' => ['3XX', '301']]);

it('keeps the status of an error it can read nothing else of', function () use ($bundle, $fact, $published): void {
    $answers = $published(FactsBundle::read($bundle([$fact('418', ['layer' => 1])])));

    expect(array_keys($answers))->toBe([418])->and($answers[418]['content'])->toBe(['*/*' => ['schema' => []]]);
});

it('leaves out only the part of an answer that promises nothing', function (array $sent, array $expected) use ($bundle, $fact, $published, $text): void {
    $read = FactsBundle::read($bundle([$fact('200', [...$text, 'description' => 'Fine.', ...$sent])]));

    expect($read->problems())->not->toBe([])
        ->and($published($read)[200])->toBe([...$expected, 'content' => ['application/json' => ['schema' => ['type' => 'string']]]]);
})->with([
    'a member nobody knows' => [['etag' => 'x'], ['description' => 'Fine.']],
    'a name no component can have' => [['component' => 'a b'], ['description' => 'Fine.']],
    'a limit nobody knows' => [['constraints' => [['is' => 'divisible', 'value' => 1]]], ['description' => 'Fine.']],
    'a header with no name' => [['headers' => [['type' => ['kind' => 'null']]]], ['description' => 'Fine.']],
    'a header of a type nobody can read' => [['headers' => [['name' => 'X-A', 'type' => ['kind' => 'tuple']]]], ['description' => 'Fine.', 'headers' => ['X-A' => ['schema' => []]]]],
    'a header of a type that is not there' => [['headers' => [['name' => 'X-A', 'presence' => 'required', 'type' => ['kind' => 'ref', 'type' => 'Gone']]]], ['description' => 'Fine.', 'headers' => ['X-A' => ['required' => true, 'schema' => []]]]],
]);

/** A body that was sent and not described is still a body, and a client told of none would drop it. */
it('publishes a body of any shape where a fact gives its media type alone', function (array $sent) use ($bundle, $fact, $published): void {
    $read = FactsBundle::read($bundle([$fact('200', ['mediaType' => 'text/csv', ...$sent])]));

    expect(implode("\n", $read->problems()))->toContain('may be anything')
        ->and($published($read)[200]['content'])->toBe(['text/csv' => ['schema' => []]]);
})->with(['nothing else' => [[]], 'its body misspelt' => [['shcema' => ['type' => 'string']]]]);

it('leaves out an example it cannot read, and nothing else', function () use ($bundle, $fact, $published, $text): void {
    $read = FactsBundle::read($bundle([$fact('200', $text), $fact('200', ['fact' => 'response.examples', 'example' => 'a'])]));

    expect($read->problems())->not->toBe([])
        ->and($published($read)[200]['content'])->toBe(['application/json' => ['schema' => ['type' => 'string']]]);
});

/** What an operation points at stands for all its bodies, so it is widened as one of its own would be. */
it('publishes a shared answer with a body of any shape where it leads to a type that is not there', function () use ($bundle, $fact): void {
    $shared = ['Gone' => ['description' => 'Gone.', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Lost']]]]];
    $read = FactsBundle::read($bundle([$fact('410', ['sharedResponse' => 'Gone'])], ['responses' => $shared]));

    expect(implode("\n", $read->problems()))->toContain('responses.Gone', 'schemas/Lost')
        ->and($read->sharedResponse('Gone'))->toBe(['description' => 'Gone.', 'content' => ['*/*' => ['schema' => []]]]);
});

/** A type that leads to a lost one accepts anything itself, and so does whatever refers to it. */
it('loses a body whose type leads to one that is not there, however far', function () use ($bundle, $fact, $published): void {
    $types = [
        'Post' => ['name' => 'Post', 'schema' => ['type' => 'object', 'properties' => ['by' => ['$ref' => '#/components/schemas/Author']]]],
        'Author' => ['name' => 'Author', 'schema' => ['not' => ['$ref' => '#/components/schemas/Gone']]],
    ];
    $read = FactsBundle::read($bundle([$fact('200', ['mediaType' => 'application/json', 'type' => ['kind' => 'ref', 'type' => 'Post']])], ['types' => $types]));

    expect($published($read)[200]['content'])->toBe(['application/json' => ['schema' => []], '*/*' => ['schema' => []]]);
});
