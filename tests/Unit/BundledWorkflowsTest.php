<?php

declare(strict_types=1);

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Document\UirDocument;
use Docuccino\Core\Emit\EmitOptions;
use Docuccino\Core\Emit\Formats;
use Docuccino\Core\Emit\UirEmitter;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Lint\OperationIdStyleLint;
use Docuccino\Core\Pipeline\Assembler;
use Docuccino\Core\Pipeline\DocumentCompiler;
use Docuccino\Core\Pipeline\GenerationResult;
use Docuccino\Core\SpecValidation\Validator;
use Docuccino\Core\Support\JsonValue;
use Docuccino\Core\Tests\Support\ArazzoSchema;
use Docuccino\Core\Workflows\WorkflowAssembly;

/*
 * A workflow is a promise that these calls, in this order, get a consumer there. An adapter in any language says which
 * step each operation is, and the core makes the sequence and answers for what does not add up.
 */

/** @param  array<string, list<mixed>>  $steps  of the example's operations, by method and path, in place of its own */
$sent = static function (array $steps, bool $isTurned = false): string {
    $bundle = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/docs/design/multi-language/examples/go.json'));
    foreach ($bundle->operations as $operation) {
        unset($operation->workflowSteps);
        if (isset($steps["{$operation->method} {$operation->path}"])) {
            $operation->workflowSteps = $steps["{$operation->method} {$operation->path}"];
        }
    }
    $bundle->operations = $isTurned ? array_reverse($bundle->operations) : $bundle->operations;

    return (string) json_encode($bundle, JSON_PRESERVE_ZERO_FRACTION);
};

/** @param  array<string, mixed>  $workflows  as `docuccino.yaml` has them */
$compile = static fn (string $json, array $workflows = [], bool $isOnly = false, mixed ...$more): GenerationResult => (new DocumentCompiler(new Assembler('docuccino/go'), new Validator, '0.0.0'))
    ->compileBundle($json, new DocumentConfig('default', ['title' => 'Helpdesk', 'version' => '1.0.0'], workflows: $workflows, isOnlyDocument: $isOnly), ...$more);

/** @return list<Diagnostic> what was reported beside the example's own */
$reported = static fn (GenerationResult $result): array => array_values(array_filter($result->diagnostics, static fn (Diagnostic $diagnostic): bool => $diagnostic->code !== 'go.handler-opaque'));

$workflows = static fn (GenerationResult $result): array => $result->document->toArray()['x-docuccino']['workflows'] ?? [];

it('makes an Arazzo file of the steps a Go application sends', function () use ($compile, $reported): void {
    $result = $compile((string) file_get_contents(dirname(__DIR__, 4).'/docs/design/multi-language/examples/go.json'), ['open-ticket' => [
        'summary' => 'Ask for help',
        'inputs' => ['type' => 'object', 'properties' => ['subject' => ['type' => 'string']]],
        'outputs' => ['ticket' => '$steps.open.outputs.ticket'],
    ]]);
    $arazzo = Formats::emit('arazzo', $result->document, new EmitOptions)->output;
    $workflow = json_decode($arazzo, true)['workflows'][0];

    expect(ArazzoSchema::validator()->validate(json_decode($arazzo), ArazzoSchema::PUBLISHED)->isValid())->toBeTrue()
        ->and($reported($result))->toBe([])
        ->and($workflow)->toMatchArray(['workflowId' => 'open-ticket', 'summary' => 'Ask for help', 'outputs' => ['ticket' => '$steps.open.outputs.ticket']])
        ->and($workflow['inputs']['properties'])->toBe(['subject' => ['type' => 'string']])
        ->and(array_column($workflow['steps'], 'operationId', 'stepId'))->toBe(['open' => 'createTicket', 'getTicket' => 'getTicket'])
        ->and($workflow['steps'][0]['requestBody'])->toBe(['contentType' => 'application/json', 'payload' => ['subject' => '$inputs.subject', 'urgent' => true]])
        // Nothing of the bundle says that the id is in the path: the operation does.
        ->and($workflow['steps'][1]['parameters'])->toBe([['name' => 'id', 'in' => 'path', 'value' => '$steps.open.outputs.ticket']]);
});

it('runs the steps in the order they state, whatever order the operations are sent in', function () use ($sent, $compile, $workflows): void {
    $steps = [
        'POST /tickets' => [['workflow' => 'b', 'order' => 9], ['workflow' => 'a', 'order' => 2]],
        'GET /tickets' => [['workflow' => 'a', 'order' => 1]],
        'GET /tickets/{id}' => [['workflow' => 'a', 'order' => 3]],
    ];
    $made = $workflows($compile($sent($steps)));

    expect(array_column($made, 'id'))->toBe(['a', 'b'])
        ->and(array_column($made[0]['steps'], 'id'))->toBe(['listTickets', 'createTicket', 'getTicket'])
        ->and($workflows($compile($sent($steps, isTurned: true))))->toBe($made);
});

it('sends a body as it was written', function () use ($sent, $compile, $workflows): void {
    $step = static fn (mixed $body): array => ['POST /tickets' => [['workflow' => 'a', 'order' => 1, 'body' => $body, 'contentType' => 'application/merge-patch+json']]];
    $payload = static fn (mixed $body): string => (string) json_encode($workflows($compile($sent($step($body))))[0]['steps'][0]['body'], JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    $written = static fn (string $body): string => '{"contentType":"application/merge-patch+json","payload":'.$body.'}';

    foreach (['{}', '[]', '{"a":{},"b":[],"c":1.0}', '[{"a":1}]', '{"0":"x"}'] as $body) {
        expect($payload(json_decode($body)))->toBe($written($body));
    }
});

/** What the core reports is read by whoever wrote the application, and that is no PHP developer here. */
it('reports what does not add up in words of no language', function (array $steps, array $configured, string $code) use ($sent, $compile, $reported): void {
    $said = $reported($compile($sent($steps), $configured));

    expect(array_map(static fn (Diagnostic $diagnostic): string => $diagnostic->code, $said))->toBe([$code])
        ->and($said[0]->message.$said[0]->help)->not->toMatch('/#\[|php|attribute|enum/i');
})->with([
    'a workflow nobody is a step of' => [[], ['gone' => ['summary' => 'Gone.']], 'workflow.describes-nothing'],
    'a name Arazzo has no place for' => [['GET /tickets' => [['workflow' => 'a b', 'order' => 1]]], [], 'workflow.name-unusable'],
    'a parameter the operation has not' => [['GET /tickets' => [['workflow' => 'a', 'order' => 1, 'parameters' => ['nope' => 1]]]], [], 'workflow.parameter-undeclared'],
    'an output the answer has not' => [['POST /tickets' => [['workflow' => 'a', 'order' => 1, 'outputs' => ['x' => '$response.body#/nope']]]], [], 'workflow.output-undocumented'],
    'an output no step has' => [['GET /tickets' => [['workflow' => 'a', 'order' => 1, 'id' => 'one', 'parameters' => ['status' => '$steps.one.outputs.x']]]], [], 'workflow.output-unresolved'],
    'one place for two steps' => [['GET /tickets' => [['workflow' => 'a', 'order' => 1, 'id' => 'list']], 'POST /tickets' => [['workflow' => 'a', 'order' => 1, 'id' => 'open']]], [], 'workflow.order-contested'],
    'one id for two steps' => [['GET /tickets' => [['workflow' => 'a', 'order' => 1], ['workflow' => 'a', 'order' => 2]]], [], 'workflow.step-id-repeated'],
    'a step that could not be sent' => [['GET /tickets' => [['workflow' => 'a', 'unreadable' => 'a channel is no JSON']]], [], 'workflow.step-unreadable'],
]);

/** The first step has the output `made`, and the second reads what is asked for. */
$reading = static fn (mixed $value, string $where = 'body'): array => [
    'POST /tickets' => [['workflow' => 'a', 'order' => 1, 'id' => 'open', 'outputs' => ['made' => '$response.body#/id', 'made.by' => '$response.body#/id']]],
    'GET /tickets' => [['workflow' => 'a', 'order' => 2, 'id' => 'list', $where => $value]],
];
$takes = static fn (array $schema): array => ['a' => ['inputs' => $schema]];

it('says where a step reads what nothing has, and what there is', function (mixed $value, string $where, string $code, string $place, string $there) use ($sent, $compile, $reported, $reading, $takes): void {
    $said = $reported($compile($sent($reading($value, $where)), $takes(['type' => 'object', 'properties' => ['email' => ['type' => 'string'], 'name' => ['type' => 'string']]]), isOnly: true));

    expect(array_column($said, 'code'))->toBe([$code])
        ->and($said[0]->message)->toContain('"list"', '"a"', $place)
        ->and($said[0]->help)->toContain($there)
        ->and($said[0]->message.$said[0]->help)->not->toMatch('/#\[|php|attribute|enum/i');
})->with([
    'an input, in a parameter' => [['status' => '$inputs.nope'], 'parameters', 'workflow.input-undeclared', 'its parameter `status`', '`$inputs.email`, `$inputs.name`'],
    'an input, deep in a body' => [['who' => [['mail' => '$inputs.nope']]], 'body', 'workflow.input-undeclared', 'its body at `/who/0/mail`', '`$inputs.email`, `$inputs.name`'],
    'an input, within a text' => [['subject' => 'From {$inputs.nope}'], 'body', 'workflow.input-undeclared', 'its body at `/subject`', '`$inputs.email`, `$inputs.name`'],
    'an input, in an output' => [['x' => '$inputs.nope'], 'outputs', 'workflow.input-undeclared', 'its output `x`', '`$inputs.email`, `$inputs.name`'],
    'an input below an object that JSON alone can hold' => [['0' => '$inputs.nope'], 'body', 'workflow.input-undeclared', 'its body at `/0`', '`$inputs.email`, `$inputs.name`'],
    'an output its step does not state' => [['id' => '$steps.open.outputs.nope'], 'body', 'workflow.output-unresolved', 'its body at `/id`', '`$steps.open.outputs.made`'],
    'a step there is not' => [['id' => '$steps.nope.outputs.made'], 'body', 'workflow.output-unresolved', 'its body at `/id`', '`$steps.open.outputs.made`'],
    'an output of its own' => [['id' => '$steps.list.outputs.made'], 'body', 'workflow.output-unresolved', 'its body at `/id`', '`$steps.open.outputs.made`'],
]);

it('says nothing where it cannot know, or where the name is right', function (mixed $value, array $inputs, bool $isOnly) use ($sent, $compile, $reported, $reading, $takes): void {
    expect($reported($compile($sent($reading(['x' => $value])), $inputs === [] ? [] : $takes($inputs), isOnly: $isOnly)))->toBe([]);
})->with([
    'a workflow that does not say what it takes' => ['$inputs.nope', [], true],
    'inputs without a list of names' => ['$inputs.nope', ['type' => 'object'], true],
    'inputs that take more than they list' => ['$inputs.nope', ['properties' => ['a' => []], 'additionalProperties' => true], true],
    'inputs that take more of one kind' => ['$inputs.nope', ['properties' => ['a' => []], 'patternProperties' => ['^n' => []]], true],
    'inputs described in another place' => ['$inputs.nope', ['properties' => ['a' => []], 'allOf' => [['$ref' => '#/x']]], true],
    'an input that is only required' => ['$inputs.nope', ['properties' => ['a' => []], 'required' => ['nope']], true],
    'an input that is there' => ['$inputs.a', ['properties' => ['a' => []]], true],
    'a part of an input' => ['$inputs.a.city', ['properties' => ['a' => []]], true],
    'an input with a dot in its name' => ['{$inputs.a.city}', ['properties' => ['a.city' => []]], true],
    'an output with a dot in its name' => ['$steps.open.outputs.made.by', [], true],
    'a part of an output' => ['$steps.open.outputs.made#/id', [], true],
    'a text that only mentions one' => ['Costs $inputs.nope or $steps.open.outputs.nope', ['properties' => ['a' => []]], true],
    'a step that may be in another document' => ['$steps.nope.outputs.made', [], false],
]);

it('reports an input that a closed schema does not take', function () use ($sent, $compile, $reported, $reading, $takes): void {
    $said = $reported($compile($sent($reading(['x' => '$inputs.nope'])), $takes(['properties' => ['a' => []], 'additionalProperties' => false])));

    expect(array_column($said, 'code'))->toBe(['workflow.input-undeclared']);
});

it('says nothing of a step that is missing beside one it could not read', function () use ($sent, $compile, $reported, $reading): void {
    $steps = $reading(['id' => '$steps.lost.outputs.made']);
    $steps['POST /tickets'][] = ['workflow' => 'a', 'unreadable' => 'a channel is no JSON'];

    expect(array_column($reported($compile($sent($steps), isOnly: true)), 'code'))->toBe(['workflow.step-unreadable']);
});

it('reports what a workflow hands back and nothing has', function (string $expression, array $codes) use ($sent, $compile, $reported, $reading): void {
    $said = $reported($compile($sent($reading(['x' => 1])), ['a' => ['inputs' => ['properties' => ['b' => []]], 'outputs' => ['result' => $expression]]], isOnly: true));

    expect(array_column($said, 'code'))->toBe($codes);
    if ($said !== []) {
        expect($said[0]->message)->toContain('its output `result`')->not->toContain('The step');
    }
})->with([
    'an output that is there' => ['$steps.open.outputs.made', []],
    'an output its step does not state' => ['$steps.open.outputs.nope', ['workflow.output-unresolved']],
    'a step there is not' => ['$steps.nope.outputs.y', ['workflow.output-unresolved']],
    'an input there is not' => ['$inputs.nope', ['workflow.input-undeclared']],
]);

it('says nothing of a step whose operation it does not publish', function () use ($sent, $compile, $workflows, $reported): void {
    $bundle = json_decode($sent(['GET /tickets' => [['workflow' => 'a', 'order' => 1]], 'POST /tickets' => [['workflow' => 'a', 'order' => 2]]]));
    foreach ($bundle->operations as $operation) {
        if ($operation->method === 'POST') {
            $operation->facts[] = ['fact' => 'native', 'affects' => 'security', 'producer' => 'inference', 'layer' => 'inference'];
        }
    }
    $result = $compile((string) json_encode($bundle));

    expect(array_column($workflows($result)[0]['steps'], 'id'))->toBe(['listTickets'])
        ->and(array_unique(array_map(static fn (Diagnostic $diagnostic): string => $diagnostic->code, $reported($result))))->toBe(['facts.unread']);
});

it('leaves out a step it cannot read whole, and keeps the operation and the step beside it', function (mixed $step, string $problem) use ($sent, $compile, $workflows, $reported): void {
    $result = $compile($sent(['GET /tickets' => [$step, ['workflow' => 'a', 'order' => 1, 'id' => 'good']]]));

    expect(array_column($workflows($result)[0]['steps'], 'id'))->toBe(['good'])
        ->and($result->document->toArray()['paths']['/tickets'])->toHaveKey('get')
        ->and(array_map(static fn (Diagnostic $diagnostic): string => $diagnostic->message, $reported($result)))->toContain("operations[1].workflowSteps[0]{$problem}.");
})->with([
    'no object' => ['a', ' is not an object'],
    'no workflow' => [['order' => 2], '.workflow is not text'],
    'no order' => [['workflow' => 'a'], '.order is not a whole number of up to 9007199254740991'],
    'an order that is a fraction' => [['workflow' => 'a', 'order' => 1.5], '.order is not a whole number of up to 9007199254740991'],
    'an order past any number that is kept' => [['workflow' => 'a', 'order' => 1e30], '.order is not a whole number of up to 9007199254740991'],
    'an order in words' => [['workflow' => 'a', 'order' => 'first'], ' is left out of its workflow'],
    'an id that is no text' => [['workflow' => 'a', 'order' => 2, 'id' => 5], '.id is not text'],
    'a description that is no text' => [['workflow' => 'a', 'order' => 2, 'description' => 5], '.description is not text'],
    'parameters with no names' => [['workflow' => 'a', 'order' => 2, 'parameters' => [1]], '.parameters is not an object'],
    'a body of nothing' => [['workflow' => 'a', 'order' => 2, 'body' => null], '.body is not an object or a list'],
    'an output that is no expression' => [['workflow' => 'a', 'order' => 2, 'outputs' => ['x' => 1]], '.outputs.x is not text'],
    'a body no document could hold' => [['workflow' => 'a', 'order' => 2, 'body' => json_decode(str_repeat('[', 70).str_repeat(']', 70))], ' nests more than 64 deep'],
]);

it('publishes a step without a member nobody defined, and says so', function () use ($sent, $compile, $workflows, $reported): void {
    $result = $compile($sent(['GET /tickets' => [['workflow' => 'a', 'order' => 1, 'retries' => 3]]]));

    expect($workflows($result)[0]['steps'])->toHaveCount(1)
        ->and(array_map(static fn (Diagnostic $diagnostic): string => $diagnostic->message, $reported($result)))->toBe(['operations[1].workflowSteps[0] has a `retries`, which is not read.']);
});

/** PHP makes a number of a key that reads as one, and a list of a map of them. */
it('takes a name that is a number, wherever a workflow has one', function (string $name) use ($sent, $compile, $workflows, $reported): void {
    $parameter = ['fact' => 'parameter', 'affects' => 'query', 'producer' => 'inference', 'layer' => 'inference', 'name' => $name, 'type' => ['kind' => 'scalar', 'scalar' => 'string'], 'presence' => 'optional'];
    $bundle = json_decode($sent(['POST /tickets' => [[
        'workflow' => $name, 'order' => 1, 'id' => $name, 'parameters' => (object) [$name => "\$inputs.{$name}"], 'body' => (object) [$name => 'x'], 'outputs' => (object) [$name => '$response.body#/id'],
    ]]]));
    $bundle->operations[0]->facts[] = $parameter;
    $result = $compile((string) json_encode($bundle), [$name => ['inputs' => ['type' => 'object', 'properties' => [$name => ['type' => 'string']]], 'outputs' => [$name => "\$steps.{$name}.outputs.{$name}"]]]);
    $uir = (new UirEmitter)->emit($result->document);

    expect($reported($result))->toBe([])->and($workflows($result))->toHaveCount(1);
    foreach ([$result->document, UirDocument::fromArray(JsonValue::decode($uir))] as $document) {
        foreach ([$uir, Formats::emit('arazzo', $document, new EmitOptions)->output] as $output) {
            expect((string) json_encode(json_decode($output)))
                ->toContain('"properties":{"'.$name.'":{"type":"string"}}', '"payload":{"'.$name.'":"x"}', '"outputs":{"'.$name.'":"$response.body#\/id"}', '"outputs":{"'.$name.'":"$steps.'.$name.'.outputs.'.$name.'"}', '"name":"'.$name.'"');
        }
    }
})->with(['0', '200']);

it('reports what is wrong with an output whose name is a number', function () use ($sent, $compile, $reported): void {
    $said = $reported($compile($sent(['POST /tickets' => [['workflow' => 'a', 'order' => 1, 'outputs' => (object) ['0' => '$response.body#/nope']]]])));

    expect(array_map(static fn (Diagnostic $diagnostic): string => $diagnostic->code, $said))->toBe(['workflow.output-undocumented']);
});

it('leaves out of an Arazzo file an object no parameter there may be, and says so', function (string $value, bool $isKept) use ($sent, $compile): void {
    $result = Formats::emit('arazzo', $compile($sent(['GET /tickets' => [['workflow' => 'a', 'order' => 1, 'parameters' => ['page' => 1, 'status' => json_decode($value)]]]]))->document, new EmitOptions);

    expect(ArazzoSchema::validator()->validate(json_decode($result->output), ArazzoSchema::PUBLISHED)->isValid())->toBeTrue()
        ->and(array_column(json_decode($result->output, true)['workflows'][0]['steps'][0]['parameters'], 'name'))->toBe($isKept ? ['page', 'status'] : ['page'])
        ->and(array_map(static fn (Diagnostic $diagnostic): string => $diagnostic->code, $result->report->diagnostics))->toBe($isKept ? [] : ['arazzo.value-unusable']);
})->with([
    'nothing in it' => ['{}', false],
    'a member' => ['{"a":{}}', false],
    'numbers for names' => ['{"0":1}', false],
    'part of a selector' => ['{"context":"$response.body","selector":"/id"}', false],
    'a selector' => ['{"context":"$response.body","selector":"/id","type":"jsonpointer"}', true],
    'a list' => ['[{"a":1}]', true],
    'null' => ['null', true],
]);

it('reads an order JSON writes with a point', function () use ($sent, $compile, $workflows): void {
    $made = $workflows($compile($sent(['GET /tickets' => [['workflow' => 'a', 'order' => 2.0, 'id' => 'two'], ['workflow' => 'a', 'order' => 1, 'id' => 'one']]])));

    expect(array_column($made[0]['steps'], 'id'))->toBe(['one', 'two']);
});

it('reads no more steps of one operation than any has', function (int $count, array $problems) use ($sent, $compile, $workflows, $reported): void {
    $result = $compile($sent(['GET /tickets' => array_map(static fn (int $order): array => ['workflow' => 'a', 'order' => $order, 'id' => "s{$order}"], range(1, $count))]));

    expect($workflows($result)[0]['steps'] ?? [])->toHaveCount($problems === [] ? $count : 0)
        ->and(array_map(static fn (Diagnostic $diagnostic): string => $diagnostic->message, $reported($result)))->toBe($problems);
})->with([
    'as many' => [1_000, []],
    'one more' => [1_001, ['operations[1].workflowSteps has more than 1000 of them, so none is read.']],
]);

it('keeps the assembly a caller placed', function () use ($sent, $compile, $workflows, $reported): void {
    $own = new WorkflowAssembly;
    $json = $sent(['GET /tickets' => [['workflow' => 'a', 'order' => 1, 'parameters' => ['nope' => 1]]]]);
    $placed = $compile($json, transformers: [$own, new OperationIdStyleLint], collectors: [$own]);

    // A second one would report it all again.
    expect($workflows($placed))->toBe($workflows($compile($json)))->toHaveCount(1)
        ->and($reported($placed))->toHaveCount(1);
});
