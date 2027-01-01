<?php

declare(strict_types=1);

use Docuccino\Core\Diff\Change;
use Docuccino\Core\Diff\DocumentDiffer;
use Docuccino\Core\Document\UirDocument;

/*
 * Who sends what, where the document does not say it at the place itself. A client sends what it calls a path with
 * and what it answers a webhook or a callback with; the API sends the rest.
 */

/**
 * @param  array<string, mixed>  $document
 */
function callDocument(array $document): UirDocument
{
    return UirDocument::fromArray(['openapi' => '3.2.0', 'info' => ['title' => 'API', 'version' => '1.0.0'], ...$document]);
}

/**
 * @param  array<string, mixed>  $old
 * @param  array<string, mixed>  $new
 * @return list<string> each change as its code, with a `!` where it breaks
 */
function callChanges(array $old, array $new): array
{
    $differ = new DocumentDiffer;
    expect($differ->diff(callDocument($old), callDocument($old))->isEmpty())->toBeTrue()
        ->and($differ->diff(callDocument($new), callDocument($new))->isEmpty())->toBeTrue();

    return array_map(static fn (Change $change): string => $change->code.($change->breaking ? '!' : ''), $differ->diff(callDocument($old), callDocument($new))->changes);
}

/**
 * @param  array<string, mixed>  $schema
 * @return array<string, mixed>
 */
function callContent(array $schema): array
{
    return ['content' => ['application/json' => ['schema' => $schema]]];
}

/** A component as it is: `id` required, or not. */
function callThing(bool $required): array
{
    return ['type' => 'object', 'properties' => ['id' => ['type' => 'string']], ...($required ? ['required' => ['id']] : [])];
}

it('takes the side of a shared component from what refers to it', function (string $section, array $component, callable $refer, bool $sent, bool $read): void {
    $document = static fn (bool $required): array => [
        ...$refer(['$ref' => "#/components/{$section}/Shared"]),
        'components' => ['schemas' => ['Thing' => callThing($required)], $section => ['Shared' => $component]],
    ];

    expect(callChanges($document(true), $document(false)))->toBe(['schema.required-removed'.($read ? '!' : '')])
        ->and(callChanges($document(false), $document(true)))->toBe(['schema.required-added'.($sent ? '!' : '')]);
})->with(function (): array {
    $ref = ['$ref' => '#/components/schemas/Thing'];
    $body = callContent($ref);
    $parameter = ['name' => 'X-Thing', 'in' => 'header', ...callContent($ref)];
    $header = callContent($ref);
    $answers = ['responses' => ['200' => ['description' => 'ok']]];
    $item = ['post' => ['requestBody' => $body, ...$answers]];

    $path = static fn (array $operation): array => ['paths' => ['/things' => ['post' => $operation + $answers]]];
    $webhook = static fn (array $operation): array => ['webhooks' => ['thing' => ['post' => $operation + $answers]]];
    $callback = static fn (array $operation): array => $path(['callbacks' => ['thing' => ['{$url}' => ['post' => $operation + $answers]]]]);

    return [
        'a body a path takes' => ['requestBodies', $body, static fn (array $ref): array => $path(['requestBody' => $ref]), true, false],
        'a body a webhook sends' => ['requestBodies', $body, static fn (array $ref): array => $webhook(['requestBody' => $ref]), false, true],
        'a body a callback sends' => ['requestBodies', $body, static fn (array $ref): array => $callback(['requestBody' => $ref]), false, true],
        'a body a path takes and a webhook sends' => ['requestBodies', $body, static fn (array $ref): array => $path(['requestBody' => $ref]) + $webhook(['requestBody' => $ref]), true, true],
        'a parameter a path takes' => ['parameters', $parameter, static fn (array $ref): array => $path(['parameters' => [$ref]]), true, false],
        'a parameter a webhook sends' => ['parameters', $parameter, static fn (array $ref): array => $webhook(['parameters' => [$ref]]), false, true],
        'a parameter a callback sends' => ['parameters', $parameter, static fn (array $ref): array => $callback(['parameters' => [$ref]]), false, true],
        'a response to a path' => ['responses', ['description' => 'ok'] + $body, static fn (array $ref): array => $path(['responses' => ['200' => $ref]]), false, true],
        'a response to a webhook' => ['responses', ['description' => 'ok'] + $body, static fn (array $ref): array => $webhook(['responses' => ['200' => $ref]]), true, false],
        'a header of a response to a path' => ['headers', $header, static fn (array $ref): array => $path(['responses' => ['200' => ['description' => 'ok', 'headers' => ['X-Thing' => $ref]]]]), false, true],
        'a path item at a path' => ['pathItems', $item, static fn (array $ref): array => ['paths' => ['/things' => $ref]], true, false],
        'a path item at a webhook' => ['pathItems', $item, static fn (array $ref): array => ['webhooks' => ['thing' => $ref]], false, true],
        'a path item at both' => ['pathItems', $item, static fn (array $ref): array => ['paths' => ['/things' => $ref], 'webhooks' => ['thing' => $ref]], true, true],
        'a callback' => ['callbacks', ['{$url}' => $item], static fn (array $ref): array => $path(['callbacks' => ['thing' => $ref]]), false, true],
        'a callback that leads back to itself' => ['callbacks', ['{$url}' => ['post' => ['requestBody' => $body, 'callbacks' => ['again' => ['$ref' => '#/components/callbacks/Shared']], ...$answers]]], static fn (array $ref): array => $path(['callbacks' => ['thing' => $ref]]), false, true],
        // Nobody sends or reads these, so the section is all there is to go by. Nothing breaks.
        'a body nothing refers to' => ['requestBodies', $body, static fn (array $ref): array => $path([]), true, false],
    ];
});

it('judges an inline body in a path item by each place that refers to it', function (array $referrers, array $added, array $removed): void {
    $document = static fn (bool $required): array => [
        ...$referrers,
        'components' => ['pathItems' => ['Shared' => ['post' => ['requestBody' => callContent(callThing($required)), 'responses' => ['200' => ['description' => 'ok']]]]]],
    ];

    expect(callChanges($document(false), $document(true)))->toBe($added)
        ->and(callChanges($document(true), $document(false)))->toBe($removed);
})->with([
    'a path' => [['paths' => ['/things' => ['$ref' => '#/components/pathItems/Shared']]], ['schema.required-added!'], ['schema.required-removed']],
    'a webhook' => [['webhooks' => ['thing' => ['$ref' => '#/components/pathItems/Shared']]], ['schema.required-added'], ['schema.required-removed!']],
    'both' => [
        ['paths' => ['/things' => ['$ref' => '#/components/pathItems/Shared']], 'webhooks' => ['thing' => ['$ref' => '#/components/pathItems/Shared']]],
        ['schema.required-added!', 'schema.required-added'],
        ['schema.required-removed!', 'schema.required-removed'],
    ],
]);

it('reads a schema that a discriminator can stand in for its parent', function (array $pet, array $cat, bool $read): void {
    $document = static fn (bool $required): array => [
        'paths' => ['/pets' => ['post' => [
            'requestBody' => callContent(['$ref' => '#/components/schemas/Cat']),
            'responses' => ['200' => ['description' => 'ok', ...callContent(['$ref' => '#/components/schemas/Pet'])]],
        ]]],
        'components' => ['schemas' => [
            'Pet' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']], ...$pet],
            'Mammal' => ['allOf' => [['$ref' => '#/components/schemas/Pet']]],
            'Cat' => $cat + callThing($required),
        ]],
    ];

    expect(callChanges($document(true), $document(false)))->toBe(['schema.required-removed'.($read ? '!' : '')])
        // It is sent as well, so what a client must now send breaks either way.
        ->and(callChanges($document(false), $document(true)))->toBe(['schema.required-added!']);
})->with(function (): array {
    $extends = static fn (string $name): array => ['allOf' => [['$ref' => '#/components/schemas/'.$name]]];
    $mapped = static fn (string $to): array => ['discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => $to]]];

    return [
        'by its own name' => [['discriminator' => ['propertyName' => 'kind']], $extends('Pet'), true],
        'by its own name, a parent between them' => [['discriminator' => ['propertyName' => 'kind']], $extends('Mammal'), true],
        'by a mapping to its name' => [$mapped('Cat'), [], true],
        'by a mapping to its pointer' => [$mapped('#/components/schemas/Cat'), [], true],
        'with no discriminator' => [[], $extends('Pet'), false],
    ];
});

it('calls a component that only a discriminator reaches used', function (): void {
    $document = static fn (bool $required): array => [
        'paths' => ['/pets' => ['get' => ['responses' => ['200' => ['description' => 'ok', ...callContent(['$ref' => '#/components/schemas/Pet'])]]]]],
        'components' => ['schemas' => [
            'Pet' => ['type' => 'object', 'discriminator' => ['propertyName' => 'kind']],
            'Cat' => ['allOf' => [['$ref' => '#/components/schemas/Pet']]] + callThing($required),
        ]],
    ];

    expect(callChanges($document(true), $document(false)))->toBe(['schema.required-removed!']);
});

it('calls a schema that gives way to a pointer at nothing breaking, and the repair safe', function (string $keyword, array $pointer): void {
    $document = static fn (array $schema): array => ['paths' => ['/things' => ['post' => [
        ...($keyword === 'requestBody' ? ['requestBody' => callContent($schema)] : []),
        'responses' => ['200' => ['description' => 'ok', ...($keyword === 'responses' ? callContent($schema) : [])]],
    ]]]];

    expect(callChanges($document(callThing(true)), $document($pointer)))->toBe(['schema.ref-changed!'])
        ->and(callChanges($document($pointer), $document(callThing(true))))->toBe(['schema.ref-changed']);
})->with(['requestBody', 'responses'])->with([
    'a pointer' => [['$ref' => '#/components/schemas/Gone']],
    'a pointer in a union of one' => [['oneOf' => [['$ref' => '#/components/schemas/Gone']]]],
]);

it('compares the calls an operation makes the API make', function (?array $old, ?array $new, array $expected): void {
    $document = static fn (?array $callbacks): array => [
        'paths' => ['/subscriptions' => ['post' => [...($callbacks === null ? [] : ['callbacks' => $callbacks]), 'responses' => ['204' => ['description' => 'ok']]]]],
        'components' => ['callbacks' => ['Stored' => callStored([])]],
    ];

    $changes = (new DocumentDiffer)->diff(callDocument($document($old)), callDocument($document($new)))->changes;

    expect(callChanges($document($old), $document($new)))->toBe(array_keys($expected))
        ->and(array_map(static fn (Change $change): string => $change->path, $changes))->toBe(array_values($expected));
})->with(function (): array {
    $at = 'POST /subscriptions callbacks stored';
    $call = $at.' POST {$url}';
    $header = static fn (bool $required): array => ['parameters' => [['name' => 'X-Key', 'in' => 'header', 'required' => $required]]];
    $answer = static fn (?bool $required): array => ['responses' => ['200' => ['description' => 'ok', ...($required === null ? [] : ['headers' => ['X-Seen' => ['required' => $required, 'schema' => ['type' => 'string']]]])]]];

    return [
        'one arrives' => [null, ['stored' => callStored([])], ['callback.added' => $call]],
        'one goes' => [['stored' => callStored([])], null, ['callback.removed!' => $call]],
        'one moves to another address' => [['stored' => callStored([])], ['stored' => callStored([], '{$other}')], ['callback.removed!' => $call, 'callback.added' => $at.' POST {$other}']],
        'one moves into a component' => [['stored' => callStored([])], ['stored' => ['$ref' => '#/components/callbacks/Stored']], []],
        'one points at nothing' => [['stored' => callStored([])], ['stored' => ['$ref' => '#/components/callbacks/Gone']], ['callback.unresolved-ref!' => $at]],
        'its path item points at nothing' => [['stored' => callStored([])], ['stored' => ['{$url}' => ['$ref' => '#/components/pathItems/Gone']]], ['callback.unresolved-ref!' => $at.' {$url}']],
        'a header is always sent' => [['stored' => callStored($header(false))], ['stored' => callStored($header(true))], ['parameter.became-required' => $call.' parameters header:X-Key']],
        'a header is not always sent' => [['stored' => callStored($header(true))], ['stored' => callStored($header(false))], ['parameter.became-optional!' => $call.' parameters header:X-Key']],
        'a header that is always sent arrives' => [['stored' => callStored([])], ['stored' => callStored($header(true))], ['parameter.added-required' => $call.' parameters header:X-Key']],
        'the answer must carry a header' => [['stored' => callStored($answer(null))], ['stored' => callStored($answer(true))], ['response.header-added!' => $call.' responses 200 headers X-Seen']],
        'the answer may leave a header out' => [['stored' => callStored($answer(true))], ['stored' => callStored($answer(false))], ['response.header-became-optional' => $call.' responses 200 headers X-Seen']],
        'the answer must carry the header it might' => [['stored' => callStored($answer(false))], ['stored' => callStored($answer(true))], ['response.header-became-required!' => $call.' responses 200 headers X-Seen']],
        'the answer needs no header' => [['stored' => callStored($answer(true))], ['stored' => callStored($answer(null))], ['response.required-header-removed' => $call.' responses 200 headers X-Seen']],
    ];
});

/**
 * @param  array<string, mixed>  $operation
 * @return array<string, mixed>
 */
function callStored(array $operation, string $address = '{$url}'): array
{
    return [$address => ['post' => $operation + ['responses' => ['200' => ['description' => 'ok']]]]];
}
