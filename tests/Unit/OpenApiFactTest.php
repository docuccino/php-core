<?php

declare(strict_types=1);

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Facts\FactReader;
use Docuccino\Core\Facts\OpenApiFact;
use Docuccino\Core\Facts\ValueReader;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Patch\Layer;
use Docuccino\Core\Patch\Remove;
use Docuccino\Core\Support\JsonValue;
use Opis\JsonSchema\Validator;

/* A value at a place in the operation, for whatever no other fact says. */

$by = new Contribution(Layer::Integration, 'acme');
$read = static function (array $fact) use (&$problems): ?OpenApiFact {
    $reader = new ValueReader;
    $read = FactReader::read(JsonValue::decode((string) json_encode($fact)), 'fact', $reader);
    $problems = $reader->problems();
    assert($read === null || $read instanceof OpenApiFact);

    return $read;
};

/** Whether an adapter tested against the schema may send it. */
$isInSchema = static function (array $fact): bool {
    $schema = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/docs/design/multi-language/facts.schema.json'));
    $fact = json_decode((string) json_encode($fact));

    return (new Validator)->validate($fact, (object) ['$ref' => '#/$defs/fact', '$defs' => $schema->{'$defs'}])->isValid();
};

/** An operation with something at every place a fact can take away. */
$standing = static function (): OperationDraft {
    $found = Contribution::inference();
    $operation = new OperationDraft;
    $operation->setSummary('Found.', $found);
    $operation->set('requestBody', ['content' => ['application/json' => ['schema' => ['type' => 'object']]]], $found);
    $operation->parameter('query', 'page')->setRequired(true, $found);
    $operation->parameter('query', 'page')->schema()->set('type', 'integer', $found);
    $operation->parameter('query', 'page')->schema()->set('minimum', 1, $found);
    $operation->parameter('query', 'filter')->schema()->property('status')->set('type', 'string', $found);
    $operation->response('200')->setDescription('Found.', $found);
    $operation->response('200')->content('application/json')->set('type', 'string', $found);

    return $operation;
};

it('writes at its target what the draft itself would', function (string $target, mixed $value, string $affects, Closure $write, array $flags = []) use ($by, $read, $isInSchema, $standing, &$problems): void {
    $fact = new OpenApiFact($target, $value, $by, ...$flags);
    [$stated, $sent, $written] = [$standing(), $standing(), $standing()];
    $stated->state($fact);
    $again = $read($fact->toArray());
    $again?->applyTo($sent);
    $write($written);

    expect($problems)->toBe([])
        ->and($isInSchema($fact->toArray()))->toBeTrue()
        ->and($again)->toEqual($fact)
        ->and($fact->toArray()['affects'])->toBe($affects)
        ->and($stated->freeze()->toArray())->toEqual($written->freeze()->toArray())
        ->and($sent->freeze()->toArray())->toEqual($written->freeze()->toArray())
        ->and($written->freeze()->toArray())->not->toEqual($standing()->freeze()->toArray());
})->with([
    'a member of the operation' => ['/summary', 'Said.', 'operation', static fn (OperationDraft $on) => $on->setSummary('Said.', $by)],
    'one it had, taken away' => ['/summary', null, 'operation', static fn (OperationDraft $on) => $on->set('summary', Remove::value(), $by)],
    'an extension of it' => ['/x-owner', ['team' => 'a'], 'operation', static fn (OperationDraft $on) => $on->set('x-owner', ['team' => 'a'], $by)],
    'a note on it' => ['/description', 'Too.', 'operation', static fn (OperationDraft $on) => $on->declareDescriptionNote('Too.', $by), ['isNote' => true]],
    'who may call it' => ['/security', [['token' => []]], 'security', static fn (OperationDraft $on) => $on->setSecurity([['token' => []]], $by)],
    'its body' => ['/requestBody', ['content' => ['text/plain' => ['schema' => []]]], 'body', static fn (OperationDraft $on) => $on->set('requestBody', ['content' => ['text/plain' => ['schema' => []]]], $by)],
    'an example of its body' => ['/requestBody/content/application~1json/example', ['a' => 1], 'body', static fn (OperationDraft $on) => $on->declareRequestBodyExamples('application/json', [], ['a' => 1])],
    'a named example of its body' => ['/requestBody/content/application~1json/examples/one', ['value' => null], 'body', static fn (OperationDraft $on) => $on->declareRequestBodyExamples('application/json', ['one' => ['value' => null]])],
    'a parameter there now' => ['/parameters/header:X-Tenant', [], 'header', static fn (OperationDraft $on) => $on->parameter('header', 'X-Tenant')],
    'a parameter taken away' => ['/parameters/query:page', null, 'query', static fn (OperationDraft $on) => $on->removeParameter('query', 'page')],
    'a parameter with a slash and a colon in its name' => ['/parameters/query:a~1b:c/required', true, 'query', static fn (OperationDraft $on) => $on->parameter('query', 'a/b:c')->setRequired(true, $by)],
    'a note on a parameter' => ['/parameters/query:page/description', 'Too.', 'query', static fn (OperationDraft $on) => $on->parameter('query', 'page')->declareDescriptionNote('Too.', $by), ['isNote' => true]],
    'an example of a parameter' => ['/parameters/query:page/example', 2, 'query', static fn (OperationDraft $on) => $on->parameter('query', 'page')->set('example', 2, $by)],
    'a named example of a parameter' => ['/parameters/query:page/examples/two', ['value' => 2], 'query', static fn (OperationDraft $on) => $on->parameter('query', 'page')->declareExamples(['two' => ['value' => 2]])],
    'a finding about a parameter' => ['/parameters/query:page/x-docuccino/facts/seen', true, 'query', static fn (OperationDraft $on) => $on->parameter('query', 'page')->setDocuccinoFact('seen', true)],
    'a keyword' => ['/parameters/query:page/schema/maximum', 9, 'query', static fn (OperationDraft $on) => $on->parameter('query', 'page')->schema()->set('maximum', 9, $by)],
    'a keyword taken away' => ['/parameters/query:page/schema/minimum', null, 'query', static fn (OperationDraft $on) => $on->parameter('query', 'page')->schema()->set('minimum', Remove::value(), $by)],
    'a whole shape' => ['/parameters/query:page/schema', ['type' => 'string'], 'query', static fn (OperationDraft $on) => $on->parameter('query', 'page')->schema()->declareShape(['type' => 'string'], $by), ['isWhole' => true]],
    'a property' => ['/parameters/query:filter/schema/properties/a/type', 'string', 'query', static fn (OperationDraft $on) => $on->parameter('query', 'filter')->schema()->property('a')->set('type', 'string', $by)],
    'a property there now' => ['/parameters/query:filter/schema/properties/a', [], 'query', static fn (OperationDraft $on) => $on->parameter('query', 'filter')->schema()->property('a')],
    'a property taken away' => ['/parameters/query:filter/schema/properties/status', null, 'query', static fn (OperationDraft $on) => $on->parameter('query', 'filter')->schema()->removeProperty('status')],
    'a property that is required' => ['/parameters/query:filter/schema/required/status', true, 'query', static fn (OperationDraft $on) => $on->parameter('query', 'filter')->schema()->stateMemberRequired('status', true, $by)],
    'a note on a schema' => ['/parameters/query:page/schema/description', 'Too.', 'query', static fn (OperationDraft $on) => $on->parameter('query', 'page')->schema()->declareDescriptionNote('Too.', $by), ['isNote' => true]],
    'how a value is made up' => ['/parameters/query:page/schema/x-docuccino/mock', ['faker' => 'word'], 'query', static fn (OperationDraft $on) => $on->parameter('query', 'page')->schema()->assignMock(['faker' => 'word'])],
    'a finding about a schema' => ['/parameters/query:page/schema/x-docuccino/facts/seen', true, 'query', static fn (OperationDraft $on) => $on->parameter('query', 'page')->schema()->setDocuccinoFact('seen', true)],
    'a response there now' => ['/responses/404', [], 'response:404', static fn (OperationDraft $on) => $on->response('404')],
    'a response taken away' => ['/responses/200', null, 'response:200', static fn (OperationDraft $on) => $on->removeResponse('200')],
    'an empty object' => ['/parameters/query:page/schema/example', new stdClass, 'query', static fn (OperationDraft $on) => $on->parameter('query', 'page')->schema()->set('example', new stdClass, $by)],
    'an object with the names of a list' => ['/parameters/query:page/schema/default', (object) ['0' => new stdClass], 'query', static fn (OperationDraft $on) => $on->parameter('query', 'page')->schema()->set('default', (object) ['0' => new stdClass], $by)],
    'a reference that is only data' => ['/x-codegen', ['$ref' => './local.yaml#/x'], 'operation', static fn (OperationDraft $on) => $on->set('x-codegen', ['$ref' => './local.yaml#/x'], $by)],
    'the headers of a response' => ['/responses/200/headers', ['X-Id' => ['schema' => []]], 'response:200', static fn (OperationDraft $on) => $on->response('200')->set('headers', ['X-Id' => ['schema' => []]], $by)],
    'another media type' => ['/responses/200/content/text~1plain', [], 'response:200', static fn (OperationDraft $on) => $on->response('200')->content('text/plain')],
    'a media type taken away' => ['/responses/200/content/application~1json', null, 'response:200', static fn (OperationDraft $on) => $on->response('200')->retireContent('application/json', $by)],
    'a keyword of a body' => ['/responses/200/content/application~1json/schema/maxLength', 9, 'response:200', static fn (OperationDraft $on) => $on->response('200')->content('application/json')->set('maxLength', 9, $by)],
    'whether a status only stands in' => ['/responses/default/x-docuccino/facts/statusUnplaced', true, 'response:default', static fn (OperationDraft $on) => $on->response('default')->recordStatusPlacement(true)],
    'the prose of a type a body refers to' => ['/responses/200/x-docuccino/facts/schemaDescriptions/application~1json', 'A link.', 'response:200', static fn (OperationDraft $on) => $on->response('200')->describeReferencedSchema('application/json', 'A link.')],
]);

it('contests what stands there by rank', function () use ($standing): void {
    $operation = $standing();
    $operation->state(new OpenApiFact('/summary', 'Guessed.', Contribution::fallback()));
    $operation->state(new OpenApiFact('/parameters/query:page/schema/type', 'string', Contribution::attribute()));
    $out = $operation->freeze()->toArray();

    expect($out['summary'])->toBe('Found.')
        ->and($out['parameters'][0]['schema']['type'])->toBe('string')
        ->and($out['parameters'][0]['schema']['x-docuccino']['provenance'][0]['overrode'])->toBe([['field' => 'type', 'value' => 'integer', 'producer' => 'inference']]);
});

it('refuses one with nowhere to go, or that is not whole', function (array $with, string $problem) use ($read, $isInSchema, &$problems): void {
    $fact = ['fact' => 'openapi', 'affects' => 'operation', 'producer' => 'acme', 'layer' => 'config', 'target' => '/x-a', 'value' => 1];
    $fact = array_filter([...$fact, ...$with], static fn (mixed $member): bool => $member !== 'none');

    expect($read($fact))->toBeNull()
        // What it is about is said twice, which a schema cannot compare.
        ->and($isInSchema($fact))->toBe($problem === '.affects is not what its `target` is part of.')
        ->and($problems)->toContain('fact'.$problem);
})->with(function (): array {
    $at = static fn (string $target, string $affects, mixed $value = 1): array => ['target' => $target, 'affects' => $affects, 'value' => $value];
    $nowhere = '.target is no place this writes to, or its value is not one that can go there.';

    return [
        'no target' => [['target' => 'none'], ' has no `target` that starts with a slash, or no `value` to put there.'],
        'a target with no slash' => [['target' => 'summary'], ' has no `target` that starts with a slash, or no `value` to put there.'],
        'no value' => [['value' => 'none'], ' has no `target` that starts with a slash, or no `value` to put there.'],
        'one that says it is about something else' => [['affects' => 'query'], '.affects is not what its `target` is part of.'],
        'a producer of nothing' => [['producer' => ''], '.producer is not one an adapter may name.'],
        'a flag in words' => [['isWhole' => 'yes'], '.isWhole is not true or false.'],
        'the operation itself' => [$at('/', 'operation'), $nowhere],
        'inside a member' => [$at('/x-a/b', 'operation'), $nowhere],
        'all the parameters\' first' => [$at('/parameters/0/name', 'operation'), $nowhere],
        'a parameter that is nowhere' => [$at('/parameters/body:a', 'operation', []), $nowhere],
        'a parameter with a value' => [$at('/parameters/query:a', 'query', ['required' => true]), $nowhere],
        'inside a member of a parameter' => [$at('/parameters/query:a/content/b', 'query'), $nowhere],
        'a schema that does not say it is whole' => [$at('/parameters/query:a/schema', 'query', ['type' => 'string']), $nowhere],
        'inside a keyword' => [$at('/parameters/query:a/schema/items/type', 'query', 'string'), $nowhere],
        'a required in words' => [$at('/parameters/query:a/schema/required/b', 'query', 'yes'), $nowhere],
        'a note that is no text' => [[...$at('/description', 'operation'), 'isNote' => true], $nowhere],
        'a note on something else' => [[...$at('/summary', 'operation', 'a'), 'isNote' => true], $nowhere],
        'a finding nobody knows' => [$at('/responses/200/x-docuccino/facts/a', 'response:200'), $nowhere],
        'an example of a body with no name' => [$at('/requestBody/content/a~1b/examples', 'body', []), $nowhere],
        'a response with no name' => [$at('/responses//description', 'response', 'Late.'), $nowhere],
        'a name that is a number' => [$at('/operationId', 'operation'), $nowhere],
        'a summary that is a number' => [$at('/summary', 'operation'), $nowhere],
        'a description that is a number' => [$at('/description', 'operation'), $nowhere],
        'a deprecated in words' => [$at('/deprecated', 'operation', 'yes'), $nowhere],
        'a tag that is a number' => [$at('/tags', 'operation', ['a', 1]), $nowhere],
        'a tag by name' => [$at('/tags', 'operation', ['a' => 'b']), $nowhere],
        'a scheme that is only named' => [$at('/security', 'security', ['token']), $nowhere],
        'a parameter described by a number' => [$at('/parameters/query:a/description', 'query'), $nowhere],
        'a parameter required in words' => [$at('/parameters/query:a/required', 'query', 'yes'), $nowhere],
        'a parameter deprecated in words' => [$at('/parameters/query:a/deprecated', 'query', 'yes'), $nowhere],
        'a response described by a number' => [$at('/responses/200/description', 'response:200', 5), $nowhere],
        'a response that refers to a number' => [$at('/responses/200/$ref', 'response:200', 5), $nowhere],
        'the headers of a response as a list' => [$at('/responses/200/headers', 'response:200', ['X-Id']), $nowhere],
        'a schema described by a number' => [$at('/responses/200/content/a~1b/schema/properties/a/description', 'response:200', 5), $nowhere],
        'the required of a schema in words' => [$at('/responses/200/content/a~1b/schema/required', 'response:200', 'a'), $nowhere],
        'how a value is made up in words' => [$at('/parameters/query:a/schema/x-docuccino/mock', 'query', 'word'), $nowhere],
        'whether a status only stands in, in words' => [$at('/responses/200/x-docuccino/facts/statusUnplaced', 'response:200', 'yes'), $nowhere],
        'the prose of a type as a number' => [$at('/responses/200/x-docuccino/facts/schemaDescriptions/a~1b', 'response:200'), $nowhere],
        'what an error is called, as text' => [$at('/responses/200/x-docuccino/facts/component', 'response:200', 'NotFound'), $nowhere],
        'an example that is no object' => [$at('/parameters/query:a/examples/one', 'query'), $nowhere],
        'an example of a body that is no object' => [$at('/requestBody/content/a~1b/examples/one', 'body'), $nowhere],
        'inside a body' => [$at('/requestBody/content/a~1b/schema', 'body', []), $nowhere],
    ];
});
