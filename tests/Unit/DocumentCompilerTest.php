<?php

declare(strict_types=1);

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Document\Operation;
use Docuccino\Core\Document\UirDocument;
use Docuccino\Core\Emit\EmitOptions;
use Docuccino\Core\Emit\Formats;
use Docuccino\Core\Emit\UirEmitter;
use Docuccino\Core\Extensions\BuiltIn\SharedErrorResponses;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Context\DocumentContext;
use Docuccino\Core\Extensions\Contracts\DocumentTransformer;
use Docuccino\Core\Extensions\Contracts\RouteNoteCollector;
use Docuccino\Core\Extensions\Document\UirDocumentDraft;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Facts\UnreadableBundleException;
use Docuccino\Core\Links\OperationLinks;
use Docuccino\Core\Links\RenamedMembers;
use Docuccino\Core\Links\ResponseLinkAssembly;
use Docuccino\Core\Lint\DocumentLint;
use Docuccino\Core\Lint\OperationIdStyleLint;
use Docuccino\Core\Overlay\OverlayDocument;
use Docuccino\Core\Pipeline\Assembler;
use Docuccino\Core\Pipeline\DocumentCompiler;
use Docuccino\Core\Pipeline\GenerationResult;
use Docuccino\Core\Pipeline\OperationFragment;
use Docuccino\Core\SpecValidation\OpenApiMetaSchema;
use Docuccino\Core\SpecValidation\Validator;

/*
 * Any adapter can have a document made: it sends the facts of an application as JSON, and nothing else about the
 * application is asked. `examples/go.json` is written by hand, as an adapter for Go would send it.
 */

/** @param  array<string, mixed>  $with  what to put in place of the example's own members */
$sent = static fn (array $with = []): string => (string) json_encode([
    ...(array) json_decode((string) file_get_contents(dirname(__DIR__, 4).'/docs/design/multi-language/examples/go.json')),
    ...$with,
]);

$settings = static fn (mixed ...$more): DocumentConfig => new DocumentConfig('default', ['title' => 'Helpdesk', 'version' => '1.0.0'], ...$more);

$compile = static fn (string $json, DocumentConfig $document, mixed ...$more): GenerationResult => (new DocumentCompiler(new Assembler('docuccino/go'), new Validator, '0.0.0'))
    ->compileBundle($json, $document, ...['transformers' => [new SharedErrorResponses], ...$more]);

/** @param  list<array<string, mixed>>  $facts */
$operation = static fn (array $facts, array $more = []): array => ['operations' => [['method' => 'GET', 'path' => '/a', 'handler' => 'a', 'security' => [], 'authorization' => [], 'facts' => $facts, ...$more]]];
$answer = ['fact' => 'response', 'affects' => 'response:200', 'producer' => 'inference', 'layer' => 'inference', 'status' => 200];

it('makes a valid OpenAPI document of what a Go application sends', function (string $format) use ($sent, $settings, $compile): void {
    $result = $compile($sent(), $settings());

    expect(OpenApiMetaSchema::findings($format, json_decode(Formats::emit($format, $result->document, new EmitOptions)->output)))->toBe([])
        // What the adapter reported itself, and nothing the core could not read.
        ->and(array_column(array_map(static fn ($diagnostic): array => $diagnostic->toArray(), $result->diagnostics), 'code'))->toBe(['go.handler-opaque']);
})->with(array_keys(OpenApiMetaSchema::SCHEMAS));

it('publishes everything it was sent', function () use ($sent, $settings, $compile): void {
    $document = json_decode(Formats::emit('openapi-3.1', $compile($sent(), $settings())->document, new EmitOptions)->output, true);
    $schema = static fn (string $name): array => ['$ref' => '#/components/schemas/'.$name];
    [$list, $create] = [$document['paths']['/tickets']['get'], $document['paths']['/tickets']['post']];

    expect(array_map(array_keys(...), $document['paths']))->toBe(['/tickets' => ['get', 'post'], '/tickets/{id}' => ['get']])
        ->and($document['info']['title'])->toBe('Helpdesk')
        ->and($list['tags'])->toBe(['Tickets'])
        ->and($list['security'])->toBe([['bearerAuth' => []]])
        ->and(array_column($list['parameters'], 'schema', 'name'))->toBe(['page' => ['type' => 'integer', 'default' => 1, 'minimum' => 1], 'status' => $schema('Status')])
        ->and($list['responses']['200']['content']['application/json']['schema'])->toBe($schema('TicketPage'))
        // One error that two operations answer alike is shared.
        ->and($list['responses']['401'])->toBe($create['responses']['401'])->toHaveKey('$ref')
        ->and($create['requestBody']['content']['application/json']['schema'])->toBe($schema('NewTicket'))
        ->and($create['responses']['422']['content']['application/problem+json']['schema'])->toBe($schema('Problem'))
        ->and($document['paths']['/tickets/{id}']['get'])->toHaveKey('operationId', 'getTicket')->not->toHaveKey('security')
        ->and($document['webhooks']['ticket.closed']['post']['requestBody']['content']['application/json']['schema'])->toBe($schema('Ticket'))
        ->and(array_keys($document['components']['schemas']))->toBe(['NewTicket', 'Problem', 'Status', 'Ticket', 'TicketPage'])
        ->and($document['components']['schemas']['TicketPage']['properties']['data'])->toBe(['type' => 'array', 'items' => $schema('Ticket')])
        ->and($document['components']['schemas']['NewTicket']['properties'])->toEqual([
            'subject' => ['type' => 'string', 'minLength' => 5, 'description' => 'Says what is wrong, and not only that something is.', 'example' => 'The invoice for May is missing'],
            'reference' => ['type' => ['string', 'null'], 'maxLength' => 40],
            'urgent' => ['type' => 'boolean', 'default' => false],
            'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
        ])
        ->and($document['components']['schemas']['Status']['enum'])->toBe(['open', 'closed'])
        ->and($document['components']['securitySchemes'])->toBe(['bearerAuth' => ['scheme' => 'bearer', 'type' => 'http']]);
});

it('calls an operation in a report what the application calls it', function () use ($sent, $settings, $compile, $answer): void {
    $entry = static fn (string $path, array $more = []): array => ['method' => 'GET', 'path' => $path, 'handler' => 'a', 'security' => [], 'authorization' => [], 'facts' => [$answer], ...$more];
    $result = $compile($sent(['operations' => [$entry('/a/{x}'), $entry('/a/{y}', ['route' => 'GET /a/{y?}'])]]), $settings());

    expect(array_column(array_map(static fn ($diagnostic): array => $diagnostic->toArray(), $result->diagnostics), 'routeSignature', 'code'))->toHaveKey('route.operation-collision', 'GET /a/{y?}');
});

it('makes the same document whatever order the operations and types are sent in', function () use ($sent, $settings, $compile): void {
    $bundle = (array) json_decode($sent());
    $turned = $sent(['operations' => array_reverse($bundle['operations']), 'types' => array_reverse((array) $bundle['types'])]);
    $bytes = static fn (string $json): string => (new UirEmitter)->emit($compile($json, $settings())->document);

    expect($turned)->not->toBe($sent())->and($bytes($turned))->toBe($bytes($sent()));
});

it('follows the settings of the document', function () use ($sent, $settings, $compile): void {
    $document = $compile($sent(), $settings(
        security: ['schemes' => ['bearerAuth' => ['type' => 'http', 'scheme' => 'bearer', 'bearerFormat' => 'JWT']]],
        tags: ['default_strategy' => 'none'],
    ))->document->toArray();

    expect($document['components']['securitySchemes']['bearerAuth'])->toHaveKey('bearerFormat', 'JWT')
        ->and($document['paths']['/tickets']['get'])->not->toHaveKey('tags');
});

it('keeps the tags an adapter states over the group it sends', function () use ($sent, $settings, $compile, $operation, $answer): void {
    $tagged = ['fact' => 'operation', 'affects' => 'operation', 'producer' => 'fallback', 'layer' => 'fallback', 'tags' => ['Stated']];
    $document = $compile($sent($operation([$tagged, $answer], ['group' => 'Group'])), $settings())->document->toArray();

    expect($document['paths']['/a']['get']['tags'])->toBe(['Stated']);
});

/** What an operation is called may not turn on what another is, so one name twice is reported and not told apart. */
it('calls an operation by its name where no fact says what to call it', function (array $operations, array $ids, int $duplicates = 0, string $setting = 'route-name') use ($sent, $settings, $compile, $answer): void {
    $operations = array_map(static function (array $operation) use ($answer): array {
        [$method, $path, $name, $id] = [...$operation, null, null];
        $stated = $id === null ? [] : [['fact' => 'operation', 'affects' => 'operation', 'producer' => 'fallback', 'layer' => 'fallback', 'operationId' => $id]];

        return ['method' => $method, 'path' => $path, ...($name === null ? [] : ['name' => $name]), 'handler' => 'a', 'security' => [], 'authorization' => [], 'facts' => [$answer, ...$stated]];
    }, $operations);
    $result = $compile($sent(['operations' => $operations]), $settings(representation: ['operation_id' => $setting]));
    $paths = $result->document->toArray()['paths'];

    expect(array_map(static fn (array $operation): ?string => $paths[$operation['path']][strtolower($operation['method'])]['operationId'] ?? null, $operations))->toBe($ids)
        ->and(array_count_values(array_column(array_map(static fn ($diagnostic): array => $diagnostic->toArray(), $result->diagnostics), 'code'))['route.duplicate-operation-id'] ?? 0)->toBe($duplicates);
})->with([
    'a name' => [[['GET', '/a', 'a.index']], ['a.index']],
    'no name' => [[['GET', '/a']], [null]],
    'an id of its own beside the name' => [[['GET', '/a', 'a.index', 'listAs']], ['listAs']],
    'one route of two methods' => [[['PUT', '/a', 'a.update'], ['PATCH', '/a', 'a.update']], ['a.update', 'a.update'], 1],
    'one of the two with an id' => [[['PUT', '/a', 'a.update'], ['PATCH', '/a', 'a.update', 'patchA']], ['a.update', 'patchA']],
    'one name on two paths' => [[['GET', '/a', 'a'], ['GET', '/b', 'a']], ['a', 'a'], 1],
    'a document that calls them something else' => [[['GET', '/a', 'a.index']], [null], 0, 'controller-method'],
]);

it('reports where an operation was read from if that is nowhere in the project, and publishes it', function (array $more, string $problem) use ($sent, $settings, $compile, $operation, $answer): void {
    $result = $compile($sent($operation([$answer], $more)), $settings());

    expect($result->document->toArray()['paths'])->toHaveKey('/a')
        ->and(array_column(array_filter(array_map(static fn ($diagnostic): array => $diagnostic->toArray(), $result->diagnostics), static fn (array $diagnostic): bool => $diagnostic['code'] === 'facts.unread'), 'message'))->toBe(['operations[0].'.$problem.'.']);
})->with([
    'a source that is no object' => [['source' => 'junk'], 'source is not an object'],
    'a source outside the project' => [['source' => ['file' => '/abs']], 'source.file is not a path inside the project'],
    'dependencies that are no list' => [['dependencies' => 'a.go'], 'dependencies is not a list'],
    'a dependency that is no path' => [['dependencies' => ['a.go', 5]], 'dependencies[1] is not text without control characters'],
    'a dependency outside the project' => [['dependencies' => ['/etc/x']], 'dependencies[0] is not a path inside the project'],
]);

it('publishes an instance of a generic type, and no type that is only an argument of one', function () use ($sent, $settings, $compile, $operation, $answer): void {
    $type = static fn (string $name, array $more = []): array => ['identity' => 'go:'.$name, 'name' => $name, 'namespace' => ['App'], 'fields' => [], ...$more];
    $result = $compile($sent([
        'types' => ['Post' => $type('Post'), 'Key' => $type('Key', ['arguments' => [['kind' => 'ref', 'type' => 'Post']]])],
        'webhooks' => [],
        ...$operation([[...$answer, 'mediaType' => 'application/json', 'type' => ['kind' => 'ref', 'type' => 'Key']]]),
    ]), $settings());
    $schemas = $result->document->toArray()['components']['schemas'];

    expect(array_keys($schemas))->toBe(['PostKey'])
        // What says where a component came from has to know it by the id it is published with.
        ->and(array_keys($result->schemaSources))->toBe([$schemas['PostKey']['x-docuccino']['id']]);
});

it('leaves out an operation it cannot be sure of, and says so', function () use ($sent, $settings, $compile, $operation, $answer): void {
    $result = $compile($sent($operation([$answer, ['fact' => 'native', 'affects' => 'security', 'producer' => 'inference', 'layer' => 'inference']])), $settings());

    expect($result->document->toArray()['paths'])->toBe([])
        ->and(array_map(static fn ($diagnostic): string => $diagnostic->code.' '.$diagnostic->severity->value, $result->diagnostics))->toContain('facts.unread warning');
});

it('asks for the security the document asks for where an operation names none', function () use ($sent, $settings, $compile, $operation, $answer): void {
    $document = $settings(security: ['document' => [['bearerAuth' => []]]]);
    $paths = static fn (array $security): array => array_keys($compile($sent($operation([$answer], ['security' => $security])), $document)->document->toArray()['paths']);

    // An adapter that says anybody may call it knows of no such setting, so neither is believed.
    expect($paths([(object) ['bearerAuth' => []]]))->toBe(['/a'])
        ->and($paths([]))->toBe([]);
});

it('publishes a response the application shares, and hands on what an operation is linked by', function () use ($sent, $settings, $compile, $operation, $answer): void {
    $collector = new class implements RouteNoteCollector
    {
        /** @var array<string, list<string>> */
        public array $collected = [];

        public function channel(): string
        {
            return OperationLinks::CHANNEL;
        }

        public function forget(): void {}

        public function collect(string $key, array $values): void
        {
            $this->collected[$key] = $values;
        }
    };
    $links = ['takes' => ['a' => ['resource' => 'A', 'key' => 'id']]];
    $ticket = '#/components/schemas/example.com~1helpdesk~1tickets.Ticket';
    $document = $compile($sent([
        'responses' => ['Shared' => ['description' => 'Shared.', 'content' => ['application/json' => ['schema' => ['$ref' => $ticket]]]]],
        ...$operation([[...$answer, 'sharedResponse' => 'Shared']], ['links' => $links]),
    ]), $settings(), collectors: [$collector])->document->toArray();

    expect($document['paths']['/a']['get']['responses']['200']['$ref'])->toBe('#/components/responses/Shared')
        ->and($document['components']['responses']['Shared']['content']['application/json']['schema'])->toBe(['$ref' => '#/components/schemas/Ticket'])
        ->and(array_keys($collector->collected))->toBe(['GET /a'])
        ->and(OperationLinks::fromJson($collector->collected['GET /a'][0])->takes['a']->key)->toBe('id');
});

/**
 * The example's operations, saying what they can be linked by: opening a ticket answers with its id, and showing one
 * looks it up by that.
 *
 * @return array<string, mixed>
 */
$linked = static function (): array {
    $operations = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/docs/design/multi-language/examples/go.json'))->operations;
    $said = [
        'POST /tickets' => ['gives' => [['status' => '201', 'resource' => 'ticket', 'key' => 'id', 'pointer' => '/id']]],
        'GET /tickets/{id}' => ['takes' => ['id' => ['resource' => 'ticket', 'key' => 'id']]],
    ];
    foreach ($operations as $operation) {
        if (isset($said["{$operation->method} {$operation->path}"])) {
            $operation->links = $said["{$operation->method} {$operation->path}"];
        }
    }

    return ['operations' => $operations];
};
$toTicket = ['getTicket' => ['operationId' => 'getTicket', 'parameters' => ['id' => '$response.body#/id'], 'x-docuccino' => ['provenance' => [['producer' => 'inference', 'layer' => 'inference']]]]];

// The ticket opened carries the id the other route takes, so a client can always follow it: no adapter has to ask.
it('links the operations of a bundle with nothing else handed over', function (array $transformers) use ($sent, $settings, $compile, $linked, $toTicket): void {
    $result = $compile($sent($linked()), $settings(), transformers: $transformers);
    $paths = $result->document->toArray()['paths'];

    expect($paths['/tickets']['post']['responses']['201']['links'] ?? null)->toBe($toTicket)
        ->and(substr_count((string) json_encode($paths), '"links"'))->toBe(1)
        ->and($result->diagnostics)->toEqual($compile($sent(), $settings(), transformers: $transformers)->diagnostics);
})->with([
    'no transformer' => [[]],
    'one that writes' => [[new SharedErrorResponses]],
    'a lint' => [[new OperationIdStyleLint]],
]);

it('links after what writes the document and before the lints that read it', function () use ($sent, $settings, $compile, $linked): void {
    $seen = new ArrayObject;
    $renames = new class implements DocumentTransformer
    {
        public function transform(UirDocumentDraft $document, DocumentContext $context): void
        {
            $doc = $document->toArray();
            $doc['paths']['/tickets/{id}']['get']['operationId'] = 'readTicket';
            $document->replace($doc);
        }
    };
    $lint = new class($seen) implements DocumentLint
    {
        /** @param  ArrayObject<int, mixed>  $seen */
        public function __construct(private readonly ArrayObject $seen) {}

        public function transform(UirDocumentDraft $document, DocumentContext $context): void
        {
            $this->seen[] = array_keys($document->toArray()['paths']['/tickets']['post']['responses']['201']['links'] ?? []);
        }
    };
    $compile($sent($linked()), $settings(), transformers: [$lint, $renames, $lint]);

    expect($seen->getArrayCopy())->toBe([[], ['readTicket']]);
});

it('keeps the join a caller placed, and what it knows was renamed', function () use ($sent, $settings, $compile, $linked, $toTicket): void {
    $renamed = new class implements RenamedMembers
    {
        /** @var array<string, array<string, true>> */
        public array $members = [];

        public function of(DocumentConfig $document): array
        {
            return $this->members;
        }
    };
    $links = new ResponseLinkAssembly($renamed);
    $bundle = $linked();
    $bundle['operations'][0]->links['gives'][0]['body'] = 'Ticket';
    $made = static function () use ($links, $compile, $sent, $settings, $bundle): ?array {
        $links->forget();

        return $compile($sent($bundle), $settings(), transformers: [$links], collectors: [$links])->document->toArray()['paths']['/tickets']['post']['responses']['201']['links'] ?? null;
    };

    expect($made())->toBe($toTicket);
    $renamed->members = ['Other' => ['id' => true], 'Ticket' => ['subject' => true]];
    expect($made())->toBe($toTicket);
    // A second join, knowing of no rename, would have linked it all the same.
    $renamed->members = ['Ticket' => ['id' => true]];
    expect($made())->toBeNull();
});

it('leaves nothing of one bundle for the next', function () use ($sent, $settings, $linked): void {
    $compiler = new DocumentCompiler(new Assembler('docuccino/go'), new Validator, '0.0.0');
    $wrong = $linked();
    $wrong['operations'][0]->links['declared'] = [['operation' => 'nowhere']];
    $made = static function (array $with) use ($compiler, $sent, $settings): array {
        $result = $compiler->compileBundle($sent($with), $settings());

        return [(new UirEmitter)->emit($result->document), array_map(static fn (Diagnostic $diagnostic): string => $diagnostic->code, $result->diagnostics)];
    };
    $first = $made([]);
    $second = $made($wrong);

    // What the join has to report reaches the caller too.
    expect($second[0])->toContain('"links"')
        ->and($second[1])->toContain('response-link.unknown-operation')
        ->and($made([]))->toBe($first)
        ->and($first[0])->not->toContain('"links"');
});

it('hands over the finished document once', function () use ($sent, $settings, $compile): void {
    $handed = [];
    $result = $compile($sent(), $settings(), meanwhile: static function (UirDocument $document) use (&$handed): void {
        $handed[] = $document;
    });

    expect($handed)->toBe([$result->document]);
});

it('describes every answer, as OpenAPI requires, by its status where no fact does', function (array $facts, array $descriptions) use ($sent, $settings, $compile, $operation): void {
    $document = $compile($sent($operation($facts)), $settings())->document;

    expect(array_column($document->toArray()['paths']['/a']['get']['responses'], 'description'))->toBe($descriptions)
        ->and(OpenApiMetaSchema::findings('openapi-3.1', json_decode(Formats::emit('openapi-3.1', $document, new EmitOptions)->output)))->toBe([]);
})->with([
    'an answer' => [[$answer], ['OK']],
    'an error' => [[$answer, [...$answer, 'fact' => 'error', 'affects' => 'response:404', 'status' => 404]], ['OK', 'Not Found']],
    'one of any status' => [[[...$answer, 'affects' => 'response:default', 'status' => 'default']], ['Response']],
    'one only an example names' => [[[...$answer, 'fact' => 'response.examples', 'mediaType' => 'application/json', 'examples' => ['a' => ['value' => 1]]]], ['OK']],
    'one described in a later fact' => [[$answer, [...$answer, 'description' => 'Written.']], ['Written.']],
]);

it('applies the overlays of the document', function () use ($sent, $settings, $compile): void {
    $overlay = OverlayDocument::fromArray(['overlay' => '1.0.0', 'info' => ['title' => 'O', 'version' => '1'], 'actions' => [['target' => '$.info', 'update' => ['title' => 'Overlaid']]]]);

    expect($compile($sent(), $settings(), overlays: [$overlay])->document->toArray()['info']['title'])->toBe('Overlaid');
});

it('publishes the same one of two hosts on a path whichever is sent first', function () use ($sent, $settings, $compile, $operation, $answer): void {
    $servers = static fn (string $host): array => ['fact' => 'operation', 'affects' => 'operation', 'producer' => 'fallback', 'layer' => 'fallback', 'servers' => [['url' => 'https://'.$host]]];
    [$a, $b] = array_map(static fn (string $host): array => $operation([$answer, $servers($host)], ['host' => $host])['operations'][0], ['a.example.com', 'b.example.com']);
    $build = static function (array $operations) use ($sent, $settings, $compile): array {
        $result = $compile($sent(['operations' => $operations]), $settings());

        return [$result->document->toArray(), array_map(static fn ($diagnostic): array => $diagnostic->toArray(), $result->diagnostics)];
    };

    expect($build([$b, $a]))->toBe($build([$a, $b]))
        ->and($build([$b, $a])[0]['paths']['/a']['get']['servers'])->toBe([['url' => 'https://a.example.com']]);
});

it('says so where it cannot publish the host an operation is on', function () use ($sent, $settings, $compile, $operation, $answer): void {
    $result = $compile($sent($operation([$answer], ['host' => 'a.example.com'])), $settings());

    expect($result->document->toArray()['paths']['/a']['get'])->not->toHaveKey('servers')
        ->and(implode(' ', array_map(static fn ($diagnostic): string => $diagnostic->message, $result->diagnostics)))->toContain('operations[0].host is not published');
});

/** Any adapter may be wrong about a status, so the core holds what it reads to the rule its own drafts have. */
it('publishes no answer at a key that is no status, and no other in its place', function (int|string $status) use ($sent, $settings, $compile, $operation, $answer): void {
    $shop = ['producer' => 'integration:shop', 'layer' => 'integration'];
    $result = $compile($sent($operation([
        [...$answer, ...$shop, 'affects' => 'response', 'status' => $status, 'description' => 'Odd.', 'mediaType' => 'a/b', 'type' => ['kind' => 'null']],
        ['fact' => 'openapi', ...$shop, 'affects' => 'response:'.$status, 'target' => "/responses/{$status}/description", 'value' => 'Odd.'],
    ])), $settings());
    $reported = array_values(array_filter($result->diagnostics, static fn (Diagnostic $diagnostic): bool => $diagnostic->code !== 'go.handler-opaque'));

    expect($result->document->toArray()['paths']['/a']['get'])->not->toHaveKey('responses')
        ->and($reported)->toHaveCount(1)
        ->and($reported[0]->message)->toBe("`integration:shop` gives an answer at `{$status}`, which is no status, so it is left out.")
        ->and($reported[0]->routeSignature)->toBe('GET /a');
})->with([1000, 999, 99, '4xx', 'abc']);

/** A document nests 128 deep at most, and one that was read has to be written whatever puts more around its values. */
it('reads nothing that nests too deep to be written', function (Closure $with) use ($sent, $settings, $compile): void {
    $value = static fn (int $depth): array => array_reduce(range(1, $depth), static fn (array $value): array => ['a' => $value], ['a' => 1]);
    $written = $refused = 0;
    foreach (range(80, 125) as $depth) {
        try {
            $document = $compile($sent($with($value, $depth)), $settings())->document;
            expect((new UirEmitter)->emit($document))->not->toBe('')
                ->and(Formats::emit('openapi-3.1', $document, new EmitOptions)->output)->not->toBe('');
            $written++;
        } catch (UnreadableBundleException $failure) {
            expect($failure->getMessage())->toContain('nests more than 112 deep');
            $refused++;
        }
    }

    expect($written)->toBeGreaterThan(0)->and($refused)->toBeGreaterThan(0);
})->with(function () use ($operation, $answer): array {
    $write = static fn (string $target, mixed $value, string $affects = 'response:200', array $more = []): array => $operation([$answer, ['fact' => 'openapi', 'affects' => $affects, 'producer' => 'shop', 'layer' => 'integration', 'target' => $target, 'value' => $value, ...$more]]);

    return [
        'by a target alone' => [static fn (Closure $value, int $depth): array => $write('/responses/200/content/a~1b/schema'.str_repeat('/properties/a', intdiv($depth, 2)).'/type', 'string')],
        'by a target and its value' => [static fn (Closure $value, int $depth): array => $write('/responses/200/content/a~1b/schema/properties/a/example', $value($depth))],
        'by a parameter' => [static fn (Closure $value, int $depth): array => $write('/parameters/query:a/schema/x-a', $value($depth), 'query')],
        'by a member of the operation' => [static fn (Closure $value, int $depth): array => $write('/x-a', $value($depth), 'operation')],
        'by an example of a body' => [static fn (Closure $value, int $depth): array => $write('/requestBody/content/a~1b/examples/a', ['value' => $value($depth)], 'body')],
        'by an example of an answer' => [static fn (Closure $value, int $depth): array => $operation([$answer, [...$answer, 'fact' => 'response.examples', 'mediaType' => 'a/b', 'examples' => [['name' => 'a', 'value' => $value($depth)]]]])],
        'by a shared response' => [static fn (Closure $value, int $depth): array => [...$operation([[...$answer, 'sharedResponse' => 'a']]), 'responses' => ['a' => ['description' => 'A.', 'content' => ['a/b' => ['example' => $value($depth)]]]]]],
    ];
});

it('names the write that goes too deep', function () use ($sent, $settings, $compile, $operation): void {
    $write = ['fact' => 'openapi', 'affects' => 'query', 'producer' => 'shop', 'layer' => 'integration', 'target' => '/parameters/query:a/schema'.str_repeat('/properties/a', 10_000), 'value' => (object) []];

    expect(fn () => $compile($sent($operation([$write])), $settings()))->toThrow(UnreadableBundleException::class, 'operations[0].facts[0] nests more than 112 deep.');
});

/*
 * Which of two operations is published, and what a report calls the other, may not turn on the order they were found
 * in. So the expected order is written out here: by method, then path, then host, and the webhooks after them.
 */
it('takes operations in the same order, whatever order they were found in', function (): void {
    $found = static fn (string $method, string $path, ?string $host = null, string $id = 'same', bool $webhook = false): OperationFragment => new OperationFragment(
        $path, $method, Operation::fromArray(['operationId' => $id, 'x-docuccino' => ['id' => "op:{$method}{$path}{$host}"], 'responses' => ['200' => ['description' => 'OK']]]), strtoupper($method)." {$host}{$path}", webhook: $webhook, host: $host,
    );
    $expected = [
        $found('get', '/a/{x}'), $found('get', '/a/{y}'), $found('get', '/b'), $found('get', '/b', 'a.example'), $found('get', '/b', 'B.example'),
        $found('patch', '/a'), $found('put', '/a'), $found('post', 'z', webhook: true), $found('post', 'b', webhook: true),
    ];
    $compile = static function (array $fragments): array {
        $result = (new DocumentCompiler(new Assembler('docuccino/go'), new Validator, '0.0.0'))->compile(new DocumentConfig('default', ['title' => 'a', 'version' => '1']), $fragments, new ComponentRegistry);

        return [(new UirEmitter)->emit($result->document), array_map(static fn (Diagnostic $diagnostic): array => $diagnostic->toArray(), $result->diagnostics)];
    };
    // The webhooks keep the order they are in.
    $turned = [...array_reverse(array_slice($expected, 0, 7)), ...array_slice($expected, 7)];
    $messages = implode("\n", array_column($compile($turned)[1], 'message'));

    expect(OperationFragment::inOrder($turned))->toBe($expected)
        ->and(OperationFragment::inOrder([$expected[7], $expected[0], $expected[8]]))->toBe([$expected[0], $expected[7], $expected[8]])
        ->and($compile($turned))->toBe($compile($expected))
        ->and($messages)->toContain('GET /a/{y} is already held by GET /a/{x}', '"same" is claimed by both GET /a/{x} and PUT /a;');
});
