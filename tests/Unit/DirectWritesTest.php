<?php

declare(strict_types=1);

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Draft\ParameterDraft;
use Docuccino\Core\Draft\ResponseDraft;
use Docuccino\Core\Draft\SchemaDraft;
use Docuccino\Core\Facts\FactReader;
use Docuccino\Core\Facts\ParameterFact;
use Docuccino\Core\Facts\ResponseFact;
use Docuccino\Core\Facts\ValueReader;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Patch\Layer;
use Docuccino\Core\Patch\Remove;
use Docuccino\Core\Provenance\Source;
use Docuccino\Core\Support\JsonValue;

/*
 * An application's own extension writes to a draft and states no fact, and a bundle has to have what it wrote. So a
 * draft keeps every write as a fact, and the facts alone, sent as JSON, make the same operation.
 */

/** What an application may call itself, at any layer. */
$acme = static fn (Layer $layer = Layer::Integration): Contribution => new Contribution($layer, 'Acme Docs', confidence: 0.5, specificity: 2);

/** What was found before anybody wrote directly, so that each write contests something. */
$found = static function (OperationDraft $operation): void {
    $by = Contribution::inference();
    $operation->state(new ParameterFact('query', 'filter', ['type' => 'object'], true, $by, 'Found.', bracketed: true));
    $operation->state(new ParameterFact('query', 'filter[status]', ['type' => 'string', 'maxLength' => 9], true, $by));
    $operation->state(new ResponseFact('200', $by, description: 'Found.', mediaType: 'application/json', schema: ['type' => 'array', 'items' => ['type' => 'string']]));
    $operation->state(new ResponseFact('200', $by, mediaType: 'text/*', schema: ['type' => 'string']));
    $operation->state(new ResponseFact('3XX', Contribution::fallback(), statusRead: false, headers: ['Location' => ['schema' => ['type' => 'string']]]));
};

$writes = [
    'OperationDraft::setOperationId' => static fn (OperationDraft $on) => $on->setOperationId('forms.index', $acme()),
    'OperationDraft::setSummary' => static fn (OperationDraft $on) => $on->setSummary('Lists.', $acme()),
    'OperationDraft::setDescription' => static fn (OperationDraft $on) => $on->setDescription('Lists them.', $acme()),
    'OperationDraft::setDeprecated' => static fn (OperationDraft $on) => $on->setDeprecated(true, $acme()),
    'OperationDraft::setTags' => static fn (OperationDraft $on) => $on->setTags(['b', 'a'], $acme()),
    'OperationDraft::setSecurity' => static fn (OperationDraft $on) => $on->setSecurity([['token' => []], []], $acme(Layer::Config)),
    'OperationDraft::set' => static function (OperationDraft $on) use ($acme): void {
        $on->set('requestBody', ['content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => [], 'items' => []]]]], $acme());
        $on->set('x-owner', ['team' => ['a', 'b'], 'none' => []], $acme());
        $on->set('externalDocs', ['url' => 'https://example.com'], $acme());
        $on->set('externalDocs', Remove::value(), $acme(Layer::Attribute));
    },
    'OperationDraft::parameter' => static fn (OperationDraft $on) => $on->parameter('cookie', 'a/b~c:d'),
    'OperationDraft::removeParameter' => static function (OperationDraft $on) use ($acme): void {
        $on->parameter('header', 'X-Tenant')->setRequired(true, $acme());
        $on->removeParameter('header', 'X-Tenant');
        $on->removeParameter('query', 'filter');
    },
    'OperationDraft::response' => static fn (OperationDraft $on) => $on->response('418'),
    'OperationDraft::removeResponse' => static function (OperationDraft $on) use ($acme): void {
        $on->response('403')->setDescription('No.', $acme());
        $on->removeResponse('403');
        $on->removeResponse('200');
    },
    'OperationDraft::supersedeStatusRange' => static fn (OperationDraft $on) => $on->supersedeStatusRange('302', Contribution::attribute()),
    'OperationDraft::supersedeUnreadStatus' => static function (OperationDraft $on): void {
        $on->response('default')->recordStatusPlacement(true);
        $on->response('default')->setDescription('Any.', Contribution::fallback());
        $on->supersedeUnreadStatus('202', Contribution::attribute());
    },
    'OperationDraft::declareRequestBodyExamples' => static function (OperationDraft $on) use ($acme): void {
        $on->set('requestBody', ['content' => ['application/json' => ['schema' => []], 'text/csv' => ['schema' => []]]], $acme());
        $on->declareRequestBodyExamples('application/json', ['one' => ['value' => ['a' => []]], 'two' => ['summary' => 'Two.', 'value' => null]]);
        $on->declareRequestBodyExamples('text/csv', [], 'a,b');
    },
    'OperationDraft::declareRequestBodyDescription' => static function (OperationDraft $on) use ($acme): void {
        $on->set('requestBody', ['content' => ['application/json' => ['schema' => []]]], $acme());
        $on->declareRequestBodyDescription('Send it whole.');
    },
    'OperationDraft::declareDescriptionNote' => static fn (OperationDraft $on) => $on->declareDescriptionNote('Needs a token.', $acme()),
    'ParameterDraft::setDescription' => static fn (OperationDraft $on) => $on->parameter('query', 'filter')->setDescription('Which.', $acme()),
    'ParameterDraft::declareDescriptionNote' => static function (OperationDraft $on) use ($acme): void {
        $on->parameter('query', 'filter')->setDescription('Which. One.', $acme());
        $on->parameter('query', 'filter')->declareDescriptionNote('One.', $acme(), inOwnDescription: true);
        $on->parameter('query', 'filter')->declareDescriptionNote('Two.', $acme());
    },
    'ParameterDraft::setRequired' => static fn (OperationDraft $on) => $on->parameter('query', 'filter')->setRequired(false, $acme()),
    'ParameterDraft::setDeprecated' => static fn (OperationDraft $on) => $on->parameter('query', 'filter')->setDeprecated(true, $acme()),
    'ParameterDraft::set' => static fn (OperationDraft $on) => $on->parameter('query', 'filter')->set('allowReserved', true, $acme()),
    'ParameterDraft::schema' => static fn (OperationDraft $on) => $on->parameter('header', 'X-Any')->schema(),
    'ParameterDraft::declareExamples' => static fn (OperationDraft $on) => $on->parameter('query', 'filter')->declareExamples(['b' => ['value' => 1], 'a' => ['value' => []]]),
    'ParameterDraft::setDocuccinoFact' => static fn (OperationDraft $on) => $on->parameter('query', 'filter')->setDocuccinoFact('seen', ['a' => 1]),
    'SchemaDraft::set' => static function (OperationDraft $on) use ($acme): void {
        $on->parameter('query', 'filter')->schema()->set('minProperties', 1, $acme());
        $on->parameter('query', 'filter')->schema()->set('type', Remove::value(), $acme());
    },
    'SchemaDraft::declareShape' => static function (OperationDraft $on) use ($acme): void {
        $on->response('200')->content('application/json')->declareShape(['type' => 'object', 'properties' => ['a' => []]], $acme());
        $on->response('200')->content('application/json')->declareShape(['type' => 'string'], Contribution::inference());
        $on->parameter('header', 'X-Any')->schema()->declareShape([], $acme());
    },
    'SchemaDraft::declareDescriptionNote' => static fn (OperationDraft $on) => $on->response('200')->content('application/json')->declareDescriptionNote('In order.', $acme()),
    'SchemaDraft::property' => static function (OperationDraft $on) use ($acme): void {
        $on->response('403')->content('application/json')->property('reason');
        $on->response('403')->content('application/json')->property('0')->property('properties')->set('type', 'string', $acme());
    },
    'SchemaDraft::assignMock' => static function (OperationDraft $on): void {
        $on->parameter('query', 'filter')->schema()->assignMock(['faker' => 'word']);
        $on->parameter('header', 'X-Any')->schema()->assignMock(['faker' => 'word']);
        $on->parameter('header', 'X-Any')->schema()->assignMock(null);
    },
    'ResponseDraft::setDescription' => static fn (OperationDraft $on) => $on->response('200')->setDescription('Them.', $acme()),
    'ResponseDraft::setRef' => static fn (OperationDraft $on) => $on->response('404')->setRef('#/components/responses/Gone', $acme()),
    'ResponseDraft::set' => static fn (OperationDraft $on) => $on->response('200')->set('links', ['next' => ['operationId' => 'a']], $acme()),
    'ResponseDraft::claimComponentName' => static function (OperationDraft $on) use ($acme): void {
        $on->response('404')->claimComponentName('Gone', $acme(), isStatusDefault: true, namesResponse: true, description: 'It is gone.');
        $on->response('404')->claimComponentName('not a name', $acme(Layer::Attribute));
    },
    'ResponseDraft::describeReferencedSchema' => static fn (OperationDraft $on) => $on->response('200')->describeReferencedSchema('application/json', 'A form.'),
    'ResponseDraft::recordStatusPlacement' => static fn (OperationDraft $on) => $on->response('default')->recordStatusPlacement(true),
    'ResponseDraft::content' => static function (OperationDraft $on) use ($acme): void {
        $on->response('200')->content('image/png');
        $on->response('204')->content('application/json')->set('type', 'string', $acme());
    },
    'ResponseDraft::supersedeMediaRange' => static function (OperationDraft $on) use ($acme): void {
        $on->response('200')->supersedeMediaRange('text/csv', $acme());
        $on->response('200')->content('text/csv')->set('type', 'string', $acme());
    },
    'ResponseDraft::setExample' => static fn (OperationDraft $on) => $on->response('200')->setExample('application/json', ['a', []], ['b', 'a']),
    'ResponseDraft::illustrateExamples' => static fn (OperationDraft $on) => $on->response('200')->illustrateExamples('application/json', ['one' => ['value' => []]]),
    'ResponseDraft::declareExamples' => static function (OperationDraft $on): void {
        $on->response('200')->declareExamples('application/json', ['one' => ['value' => 1]]);
        $on->response('200')->declareExamples('text/*', [], 'a');
    },
];

/** A stand-in that was retired and is written to again says nothing more, to the next declared status either. */
$retired = static function (Closure $late): Closure {
    return static function (OperationDraft $on) use ($late): void {
        $standIn = $on->response('default');
        $standIn->recordStatusPlacement(true);
        $standIn->setDescription('Any.', Contribution::fallback());
        $standIn->content('application/json')->set('type', 'object', Contribution::fallback());
        $held = $standIn->content('application/json');
        $on->supersedeUnreadStatus('201', Contribution::attribute());
        $late($standIn, $held);
        $on->supersedeUnreadStatus('202', Contribution::attribute());
    };
};
$writes = [
    'late' => $retired(static function (ResponseDraft $standIn): void {
        $standIn->setDescription('Late.', Contribution::inference());
        $standIn->set('x-late', true, Contribution::inference());
    }),
    'late, to the body it had' => $retired(static function (ResponseDraft $standIn, SchemaDraft $held): void {
        $held->set('maxProperties', 3, Contribution::inference());
        $held->property('late')->set('type', 'string', Contribution::inference());
    }),
    'late, to a body fetched again and to a new one' => $retired(static function (ResponseDraft $standIn): void {
        $standIn->content('application/json')->set('maxProperties', 3, Contribution::inference());
        $standIn->content('text/csv')->set('type', 'string', Contribution::inference());
    }),
    'late, to a redirect range it held' => static function (OperationDraft $on): void {
        $range = $on->response('3XX');
        $range->setDescription('Moved.', Contribution::fallback());
        $range->content('application/json')->set('type', 'object', Contribution::fallback());
        $on->supersedeStatusRange('302', Contribution::attribute());
        $range->content('application/json')->set('maxProperties', 3, Contribution::inference());
        $range->set('x-late', true, Contribution::inference());
    },
    ...$writes,
];

it('makes the same operation of its facts alone', function (Closure $write) use ($found): void {
    [$written, $before, $read] = [OperationDraft::keepingFacts(), new OperationDraft, new OperationDraft];
    $found($written);
    $found($before);
    $write($written);

    $reader = new ValueReader;
    $sent = JsonValue::decode((string) json_encode($written->factData(), JSON_PRESERVE_ZERO_FRACTION));
    foreach (is_array($sent) ? $sent : [] as $index => $fact) {
        FactReader::read($fact, "facts[{$index}]", $reader)?->applyTo($read);
    }

    expect($reader->problems())->toBe([])
        ->and(json_encode($read->freeze()->toArray()))->toBe(json_encode($written->freeze()->toArray()))
        ->and(json_encode($read->freeze()->toArray()))->not->toBe(json_encode($before->freeze()->toArray()));
})->with(array_map(static fn (Closure $write): array => [$write], $writes));

it('writes the same whether or not its facts are kept', function (Closure $write) use ($found): void {
    [$kept, $not] = [OperationDraft::keepingFacts(), new OperationDraft];
    foreach ([$kept, $not] as $operation) {
        $found($operation);
        $write($operation);
    }

    expect($kept->freeze()->toArray())->toEqual($not->freeze()->toArray())->and($not->facts())->toBeNull();
})->with(array_map(static fn (Closure $write): array => [$write], $writes));

it('has a row above for all that an application can write', function () use ($writes): void {
    $public = [];
    foreach ([OperationDraft::class, ParameterDraft::class, SchemaDraft::class, ResponseDraft::class] as $class) {
        foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (! $method->isConstructor() && ! $method->isStatic() && preg_match('/^\s*\*\s*@internal\b/m', (string) $method->getDocComment()) !== 1) {
                $public[] = $method->getDeclaringClass()->getShortName().'::'.$method->getName();
            }
        }
    }
    // These only answer. That an operation validates its input is in no document, whatever comes of it.
    $asks = ['hasParameter', 'hasResponse', 'parameterKeys', 'responseStatuses', 'declareValidatesInput', 'validatesInput', 'producerFor', 'producersFor', 'resolvedField', 'key', 'hasProperty', 'saysNothingAboutTheInstance', 'componentClaim', 'componentClaimIsStatusDefault', 'componentClaimNamesResponse', 'componentClaimDescription', 'statusIsUnplaced', 'isBodyless', 'examplePlaceholders', 'primaryMediaType', 'hasContent', 'uncheckedDefaults', 'declareUncheckedDefault'];
    $public = array_filter($public, static fn (string $method): bool => ! in_array(explode('::', $method)[1], $asks, true));

    expect(array_values(array_diff($public, array_keys($writes))))->toBe([])
        ->and(array_values(array_diff(array_filter(array_keys($writes), static fn (string $row): bool => ! str_starts_with($row, 'late')), $public)))->toBe([])
        ->and(count($public))->toBeGreaterThan(35);
});

it('keeps a write once, in order with the facts beside it, and none that a fact makes', function () use ($acme): void {
    $operation = OperationDraft::keepingFacts();
    $operation->setSummary('A.', $acme());
    $operation->state(new ParameterFact('query', 'page', ['type' => 'integer'], true, Contribution::inference()));
    $operation->parameter('query', 'page')->setRequired(null, $acme());
    $operation->parameter('query', 'page')->schema()->declareShape(['type' => 'string', 'maxLength' => 2], $acme());

    expect(array_map(static fn (array $fact): string => $fact['target'] ?? $fact['name'], $operation->factData() ?? []))->toBe(['/summary', 'page', '/parameters/query:page/schema']);
});

it('describes a response that nobody did, once', function (): void {
    $operation = OperationDraft::keepingFacts();
    $by = Contribution::integration('shop');
    $operation->response('404');
    $operation->response('409')->setDescription('Taken.', $by);
    $operation->response('410')->set('$ref', '#/components/responses/Gone', $by);
    $operation->response('424')->set('description', Remove::value(), $by);
    $operation->describeResponses();
    $kept = $operation->factData();
    $operation->describeResponses();
    $responses = $operation->freeze()->toArray()['responses'];

    expect(array_map(static fn (array $response): ?string => $response['description'] ?? null, $responses))
        ->toBe(['404' => 'Not Found', '409' => 'Taken.', '410' => null, '424' => null])
        ->and($operation->factData())->toEqual($kept);
});

it('has no answer at a key that is no status, and says once who gave it', function () use ($acme): void {
    $operation = OperationDraft::keepingFacts();
    $operation->response('200')->setDescription('Fine.', $acme());
    $operation->response('4xx')->content('application/json')->property('a')->set('type', 'string', $acme());
    $operation->response('4xx')->setDescription('Odd.', Contribution::inference());
    $operation->state(new ResponseFact('999', Contribution::attribute(new Source('app/A.php', 3)), description: 'Odd.'));
    $operation->response('abc');
    $operation->response('600');
    $operation->removeResponse('600');

    expect($operation->responseStatuses())->toBe(['200'])
        ->and($operation->hasResponse('4xx'))->toBeFalse()
        ->and(array_keys($operation->freeze()->responses))->toBe([200])
        ->and(json_encode($operation->factData()))->not->toContain('Odd', '4xx', '999', 'abc')
        ->and(array_map(static fn (Diagnostic $report): array => [$report->message, $report->source?->file], $operation->refusedStatuses('GET /a')))->toBe([
            ['`Acme Docs` gives an answer at `4xx`, which is no status, so it is left out.', null],
            ['`attribute` gives an answer at `999`, which is no status, so it is left out.', 'app/A.php'],
            ['Something that did not say what it is gives an answer at `abc`, which is no status, so it is left out.', null],
        ]);
});

it('knows every key an answer can have', function (): void {
    foreach (['100', '204', '599', '1XX', '5XX', 'default'] as $key) {
        expect(OperationDraft::isStatus($key))->toBeTrue($key);
    }
    foreach (['099', '600', '4xx', '4Xx', '6XX', '0XX', "200\n", ' 200', '2000', '', 'Default'] as $key) {
        expect(OperationDraft::isStatus($key))->toBeFalse($key);
    }
});
