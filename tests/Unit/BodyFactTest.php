<?php

declare(strict_types=1);

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Facts\BodyFact;
use Docuccino\Core\Facts\FactReader;
use Docuccino\Core\Facts\ValueReader;
use Docuccino\Core\Patch\Contribution;

/*
 * The `body` fact of docs/design/multi-language.md §4: what it is written as, what is read back, and what it publishes.
 */
beforeEach(function (): void {
    $this->by = Contribution::integration('form-request');
    $this->sent = static fn (array $over = []): stdClass => (object) [
        'fact' => 'body', 'affects' => 'body', 'producer' => 'integration:form-request', 'layer' => 'integration',
        'type' => (object) ['kind' => 'scalar', 'scalar' => 'string'], 'mediaTypes' => ['text/plain'], ...$over,
    ];
    $this->published = static function (BodyFact $fact): mixed {
        $operation = new OperationDraft;
        $operation->state($fact);

        // A fact that was read may hold an object as one.
        return json_decode((string) json_encode($operation->resolvedField('requestBody')), true);
    };
});

it('reads back what it wrote, and publishes the same', function (array $schema, bool $required, array $sent): void {
    $fact = new BodyFact($schema, ['application/json', 'multipart/form-data'], $required, $this->by);
    $written = $fact->toArray();
    expect($written)->toMatchArray(['fact' => 'body', 'affects' => 'body', 'mediaTypes' => ['application/json', 'multipart/form-data'], ...$sent])
        // Leaving a body out is what has to be said.
        ->and($written['presence'] ?? null)->toBe($required ? null : 'optional');

    $reader = new ValueReader;
    $read = FactReader::read(json_decode((string) json_encode($written)), 'fact', $reader);

    expect($reader->problems())->toBe([])
        ->and(($this->published)($read))->toBe(($this->published)($fact))
        ->toBe([
            ...($required ? ['required' => true] : []),
            'content' => ['application/json' => ['schema' => $schema], 'multipart/form-data' => ['schema' => $schema]],
        ]);
})->with([
    'a type of the application' => [['$ref' => '#/components/schemas/Post'], true, ['type' => ['kind' => 'ref', 'type' => 'Post']]],
    'a body that may be left out' => [['type' => 'string'], false, ['type' => ['kind' => 'scalar', 'scalar' => 'string']]],
    'limits on a body that is one value' => [['type' => 'string', 'enum' => ['a', 'b'], 'maxLength' => 9], true, ['type' => ['kind' => 'scalar', 'scalar' => 'string'], 'constraints' => [['is' => 'oneOf', 'values' => ['a', 'b'], 'closed' => true], ['is' => 'maxLength', 'value' => 9]]]],
    'fields written out' => [
        ['type' => 'object', 'properties' => ['title' => ['type' => 'string', 'maxLength' => 9]], 'required' => ['title']], true,
        ['schema' => ['type' => 'object', 'properties' => (object) ['title' => ['type' => 'string', 'maxLength' => 9]], 'required' => ['title']]],
    ],
]);

it('sends the notes of a field as the description they are published as', function (): void {
    $fact = new BodyFact(['type' => 'object', 'properties' => [
        'end' => ['type' => 'string', 'description' => 'The last day.', 'x-docuccino' => ['notes' => ['Must be after `start`.']]],
        'card' => ['type' => 'string', 'x-docuccino' => ['notes' => ['Required when `type` is `card`.']]],
    ]], ['application/json'], false, $this->by);

    expect(array_column($fact->toArray()['type']['fields'], 'description', 'name'))->toBe([
        'end' => "The last day.\n\nMust be after `start`.",
        'card' => 'Required when `type` is `card`.',
    ]);
});

it('publishes the body that wins whole', function (): void {
    $operation = new OperationDraft;
    $operation->state(new BodyFact(['type' => 'string'], ['text/plain'], true, $this->by));
    $operation->state(new BodyFact(['type' => 'object'], ['application/json'], true, Contribution::integration('other')));
    expect(array_keys($operation->resolvedField('requestBody')['content']))->toBe(['text/plain']);

    $operation->state(new BodyFact(['type' => 'object'], ['application/json'], false, Contribution::attribute()));
    expect($operation->resolvedField('requestBody'))->toBe(['content' => ['application/json' => ['schema' => ['type' => 'object']]]]);
});

/** A part of a body that cannot be read may be the part a request fails without, so none of it is published. */
it('leaves out a body it cannot read whole', function (array $over, string $problem): void {
    $reader = new ValueReader;

    expect(FactReader::read(($this->sent)($over), 'fact', $reader))->toBeNull()
        ->and($reader->problems())->toHaveCount(1)
        ->and($reader->problems()[0])->toStartWith($problem);
})->with([
    'about something else' => [['affects' => 'query'], 'fact.affects '],
    'of no known type' => [['type' => (object) ['kind' => 'blob']], 'fact.type.kind '],
    'of a type and a schema' => [['schema' => (object) ['type' => 'string']], 'fact has a `type` and a `schema`'],
    'of no type at all' => [['type' => null], 'fact.type '],
    'sent as nothing' => [['mediaTypes' => []], 'fact.mediaTypes names none'],
    'sent as no media type' => [['mediaTypes' => ['text/plain', 'json']], 'fact.mediaTypes[1] is not a media type'],
    'sent as a media type with a line under it' => [['mediaTypes' => ["text/plain\n"]], 'fact.mediaTypes[0] is not a media type'],
    'media types that are not a list' => [['mediaTypes' => 'text/plain'], 'fact.mediaTypes is not a list'],
    'there and not there' => [['presence' => 'unknown'], 'fact.presence '],
    'by nobody' => [['layer' => 'nobody'], 'fact.layer '],
]);

it('reads a body beside a member it does not know, and says so', function (): void {
    $reader = new ValueReader;
    $read = FactReader::read(($this->sent)(['encoding' => 'gzip', 'mediaTypes' => ['text/plain; charset=utf-8']]), 'fact', $reader);

    expect($read)->toBeInstanceOf(BodyFact::class)
        ->and($read->required)->toBeTrue()
        ->and($read->mediaTypes)->toBe(['text/plain; charset=utf-8'])
        ->and($reader->problems())->toHaveCount(1);
});

it('leaves out a body that says nothing of its type', function (): void {
    $sent = ($this->sent)();
    unset($sent->type);
    $reader = new ValueReader;

    expect(FactReader::read($sent, 'fact', $reader))->toBeNull()
        ->and($reader->problems())->toHaveCount(1);
});

/** A client that sends more than one limit allows is refused by the server, but publishing the rest is still true. */
it('keeps the type and the limits it can read', function (): void {
    $reader = new ValueReader;
    $read = FactReader::read(($this->sent)(['constraints' => [(object) ['is' => 'maxLength', 'value' => 9], (object) ['is' => 'shiny']]]), 'fact', $reader);

    expect(($this->published)($read)['content'])->toBe(['text/plain' => ['schema' => ['type' => 'string', 'maxLength' => 9]]])
        ->and($reader->problems())->toHaveCount(1);
});

/** Which keyword holds the names is a setting of the document that publishes them, which a bundle does not know. */
it('spells the names of a closed list as the document does', function (string $naming, string $keyword): void {
    $schema = ['type' => 'string', 'enum' => ['a', 'b'], $keyword => ['Ay', 'Bee']];
    $read = FactReader::read(json_decode((string) json_encode((new BodyFact($schema, ['text/plain'], true, $this->by))->toArray())), 'fact', new ValueReader);
    $operation = new OperationDraft(representation: new RepresentationPolicy(enumNaming: $naming));
    $operation->state($read);

    expect($operation->resolvedField('requestBody')['content']['text/plain']['schema'])->toBe($schema);
})->with([['x-enumNames', 'x-enumNames'], ['x-enum-varnames', 'x-enum-varnames']]);
