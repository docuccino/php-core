<?php

declare(strict_types=1);

use Docuccino\Core\Draft\OperationDraft;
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
    'limits on a body that is one value, which have no place beside its type' => [['type' => 'string', 'enum' => ['a', 'b'], 'maxLength' => 9], true, ['schema' => ['type' => 'string', 'enum' => ['a', 'b'], 'maxLength' => 9]]],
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

    expect(json_decode((string) json_encode($fact->toArray()), true)['schema']['properties'])->toBe([
        'end' => ['type' => 'string', 'description' => "The last day.\n\nMust be after `start`."],
        'card' => ['type' => 'string', 'description' => 'Required when `type` is `card`.'],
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
