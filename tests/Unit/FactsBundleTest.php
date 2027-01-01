<?php

declare(strict_types=1);

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Facts\FactsBundle;
use Docuccino\Core\Facts\ParameterFact;
use Docuccino\Core\Facts\UnreadableBundleException;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Patch\Layer;
use Docuccino\Core\Provenance\Source;

/*
 * What a bundle says is what is read, and what cannot be read is left out and named. The adapter that wrote
 * it is another program, so no shape it sends may throw, and nothing it sends may reach a terminal raw.
 */

/** A bundle of one operation holding one fact, with `$change` made to the decoded whole. */
$bundle = static function (?Closure $change = null): string {
    $bundle = [
        'facts' => '0.1',
        'adapter' => ['name' => 'a', 'version' => '1', 'language' => 'go', 'framework' => 'b'],
        'packages' => new stdClass,
        'types' => new stdClass,
        'operations' => [[
            'method' => 'GET',
            'path' => '/links/{link}',
            'handler' => 'links.Show',
            'security' => [],
            'authorization' => [],
            'facts' => [[
                'fact' => 'parameter',
                'affects' => 'query',
                'producer' => 'integration:links',
                'layer' => 'integration',
                'name' => 'token',
                'type' => ['kind' => 'scalar', 'scalar' => 'string'],
                'presence' => 'required',
            ]],
        ]],
    ];
    if ($change !== null) {
        $change($bundle);
    }

    return (string) json_encode($bundle);
};

/** The same, with members of the one fact set; a null takes the member out. */
$withFact = static fn (array $members): string => $bundle(static function (array &$bundle) use ($members): void {
    $fact = array_filter([...$bundle['operations'][0]['facts'][0], ...$members], static fn (mixed $member): bool => $member !== null);
    $bundle['operations'][0]['facts'][0] = $fact;
});

$only = static fn (FactsBundle $read): ?ParameterFact => $read->facts('GET', '/links/{link}')[0] ?? null;

/** Every member as a plain value, so a comparison can tell an empty one from an absent one. */
$members = static fn (?ParameterFact $fact): ?array => $fact === null ? null : [
    ...get_object_vars($fact),
    'by' => [...get_object_vars($fact->by), 'source' => $fact->by->source === null ? null : get_object_vars($fact->by->source)],
];

it('reads back every member of a fact', function (ParameterFact $fact) use ($bundle, $only, $members): void {
    $read = FactsBundle::read($bundle(static function (array &$bundle) use ($fact): void {
        $bundle['operations'][0]['facts'] = [$fact->toArray()];
    }));

    expect($members($only($read)))->toBe($members($fact))
        ->and($read->problems())->toBe([]);
})->with([
    'required text' => [new ParameterFact('query', 'token', ['type' => 'string'], true, Contribution::integration('links'))],
    'an optional whole number' => [new ParameterFact('query', 'page', ['type' => 'integer'], false, Contribution::integration('links'))],
    'a description' => [new ParameterFact('query', 'token', ['type' => 'string'], true, Contribution::integration('links'), "Two\nlines – ünïcode.")],
    'an empty description, which is not an absent one' => [new ParameterFact('query', 'token', ['type' => 'string'], true, Contribution::integration('links'), '')],
    'notes, in order' => [new ParameterFact('query', 'token', ['type' => 'string'], true, Contribution::integration('links'), notes: ['b', 'a'])],
    'a default' => [new ParameterFact('query', 'page', ['type' => 'integer'], false, Contribution::integration('links'), default: 30)],
    'a default of 0, which is not an absent one' => [new ParameterFact('query', 'page', ['type' => 'integer'], false, Contribution::integration('links'), default: 0)],
    'a default below 0' => [new ParameterFact('query', 'page', ['type' => 'integer'], false, Contribution::integration('links'), default: -1)],
    'a lower bound' => [new ParameterFact('query', 'page', ['type' => 'integer', 'minimum' => 1], false, Contribution::integration('links'))],
    'a lower bound of 0, which is not an absent one' => [new ParameterFact('query', 'page', ['type' => 'integer', 'minimum' => 0], false, Contribution::integration('links'))],
    'an upper bound' => [new ParameterFact('query', 'page', ['type' => 'integer', 'maximum' => 100], false, Contribution::integration('links'))],
    'an upper bound of 0, which is not an absent one' => [new ParameterFact('query', 'page', ['type' => 'integer', 'maximum' => 0], false, Contribution::integration('links'))],
    'bounds that nothing satisfies, carried as stated' => [new ParameterFact('query', 'page', ['type' => 'integer', 'minimum' => 1, 'maximum' => 0], false, Contribution::integration('links'), default: 0)],
    'notes and bounds together' => [new ParameterFact('query', 'page', ['type' => 'integer', 'minimum' => 1, 'maximum' => 3], false, Contribution::integration('links'), notes: ['a'], default: 2)],
    'a whole source' => [new ParameterFact('query', 'token', ['type' => 'string'], true, Contribution::integration('links', new Source('app/Links.php', 12, 'App\Links::show')))],
    'nothing of its type or its presence' => [new ParameterFact('query', 'token', null, null, Contribution::integration('links'))],
    'a path parameter' => [new ParameterFact('path', 'link', ['type' => 'string'], true, Contribution::inference())],
    'a header' => [new ParameterFact('header', 'X-Trace', ['type' => 'string'], false, Contribution::integration('links'))],
    'a cookie' => [new ParameterFact('cookie', 'theme', ['type' => 'string'], false, Contribution::attribute())],
    'a format apart from the type\'s own' => [new ParameterFact('query', 'token', ['type' => 'string', 'format' => 'date-time'], null, Contribution::attribute(), format: 'date')],
    'a format and no type' => [new ParameterFact('query', 'token', null, null, Contribution::attribute(), format: 'date')],
    'an example' => [new ParameterFact('query', 'token', null, null, Contribution::attribute(), example: ['a' => 1.5, 'b' => []])],
    'an example that is empty' => [new ParameterFact('query', 'token', null, null, Contribution::attribute(), example: '')],
    'an author\'s default their type does not hold' => [new ParameterFact('query', 'token', ['type' => 'integer'], null, Contribution::attribute(), default: 'a')],
    'a default that is not checked' => [new ParameterFact('query', 'page', ['type' => 'integer', 'maximum' => 5], false, Contribution::integration('links'), default: 9, defaultUnchecked: true)],
    'a note in other words' => [new ParameterFact('query', 'token', ['type' => 'string'], true, Contribution::integration('links'), 'Two, with a comma.', ['a'], paraphrased: ['b', 'c'])],
    'keys in brackets' => [new ParameterFact('query', 'fields', ['type' => 'object', 'additionalProperties' => ['type' => 'string']], false, Contribution::integration('links'), bracketed: true)],
    'values with a comma between them' => [new ParameterFact('query', 'sort', ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['a', '-a']]], false, Contribution::integration('links'), default: ['-a'], commaSeparated: true)],
    'one key of an object' => [new ParameterFact('query', 'a[b', ['type' => 'array', 'items' => ['type' => 'string']], null, Contribution::integration('links'), 'The key.', ['One.'], ['x'], example: ['y'], commaSeparated: true, memberOf: 'filter')],
    'one whose key may be left out' => [new ParameterFact('query', '_', ['type' => 'string'], false, Contribution::integration('links'), memberOf: 'fields', keyOptional: true)],
    'a format declared to be none' => [new ParameterFact('query', 'token', null, null, Contribution::attribute(), format: '')],
    'only a group' => [new ParameterFact('query', 'filter', null, false, Contribution::integration('links'), 'The filters.', group: true)],
    'values with names and descriptions' => [new ParameterFact('query', 'sort', ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['0', '-0'], 'x-enumDescriptions' => ['0' => 'Up.', '-0' => 'Down.'], 'x-enum-descriptions' => ['Up.', 'Down.'], 'x-enum-varnames' => ['Up', 'Down'], 'x-enumNames' => ['Up', 'Down']]], false, Contribution::integration('links'))],
    'values of which one has a description' => [new ParameterFact('query', 'sort', ['type' => 'string', 'enum' => ['a', 'b'], 'x-enum-descriptions' => ['', 'Two.']], false, Contribution::integration('links'))],
    'how its record is found' => [new ParameterFact('path', 'link', ['type' => 'string'], true, Contribution::inference(), binding: ['key' => 'slug', 'scopedTo' => 'team', 'withTrashed' => true])],
    'only what it is matched on' => [new ParameterFact('path', 'link', ['type' => 'string'], true, Contribution::inference(), binding: ['key' => 'slug'])],
    'a source with no line' => [new ParameterFact('query', 'token', ['type' => 'string'], true, Contribution::integration('links', new Source('app/Links.php')))],
    'a source on line 0' => [new ParameterFact('query', 'token', ['type' => 'string'], true, Contribution::integration('links', new Source('app/Links.php', 0)))],
    'a closure\'s source' => [new ParameterFact('query', 'token', ['type' => 'string'], true, Contribution::integration('links', new Source('routes/api.php', 3, 'routes/api.php::{closure}')))],
    'a symbol with a scope in it' => [new ParameterFact('query', 'token', ['type' => 'string'], true, Contribution::integration('links', new Source('app.php', 3, 'App::show')))],
    'the fallback layer' => [new ParameterFact('query', 'token', ['type' => 'string'], true, Contribution::fallback())],
    'the inference layer' => [new ParameterFact('query', 'token', ['type' => 'string'], true, Contribution::inference())],
    'the docblock layer' => [new ParameterFact('query', 'token', ['type' => 'string'], true, Contribution::docblock())],
    'the attribute layer' => [new ParameterFact('query', 'token', ['type' => 'string'], true, Contribution::attribute())],
    'a confidence' => [new ParameterFact('query', 'token', ['type' => 'string'], true, Contribution::integration('links', confidence: 0.35))],
    'no confidence at all, which is not an absent one' => [new ParameterFact('query', 'token', ['type' => 'string'], true, Contribution::integration('links', confidence: 0.0))],
    'a whole confidence, which JSON writes as 1' => [new ParameterFact('query', 'token', ['type' => 'string'], true, Contribution::integration('links', confidence: 1.0))],
    'a specificity' => [new ParameterFact('query', 'token', ['type' => 'string'], true, Contribution::attribute(specificity: 1))],
    'a specificity below the usual' => [new ParameterFact('query', 'token', ['type' => 'string'], true, Contribution::attribute(specificity: -1))],
    'a layer its producer does not usually speak at' => [new ParameterFact('query', 'token', ['type' => 'string'], true, new Contribution(Layer::Fallback, 'inference'))],
]);

/** JSON has several things that are nearly a number, and none may be published as one or taken for silence. */
it('reads no number that is not a whole one, and says so', function (array $sent, string $problem) use ($withFact, $only, $members): void {
    $read = FactsBundle::read($withFact(['type' => ['kind' => 'scalar', 'scalar' => 'int'], ...$sent]));

    expect($members($only($read)))->toBe($members(new ParameterFact('query', 'token', ['type' => 'integer'], true, Contribution::integration('links'))))
        ->and($read->problems())->toBe(['operations[0].facts[0]'.$problem]);
})->with(static function (): iterable {
    $values = ['null' => null, 'false' => false, 'text' => '1', 'a fraction' => 1.5, 'a list' => [1], 'one too large to hold' => 1e30];
    foreach ($values as $name => $value) {
        foreach (['minimum', 'maximum'] as $is) {
            yield "{$name} for a {$is}" => [['constraints' => [['is' => $is, 'value' => $value]]], '.constraints[0] is not a constraint this reads.'];
        }
        // However large, a whole number is one.
        if ($value !== null && $value !== 1e30) {
            yield "{$name} for a default" => [['default' => $value], '.default is no value of the type.'];
        }
    }
    yield 'a bound with no value' => [['constraints' => [['is' => 'minimum']]], '.constraints[0] is not a constraint this reads.'];
    yield 'another kind of bound' => [['constraints' => [['is' => 'maxLength', 'value' => 1]]], '.constraints[0] is not a constraint this reads.'];
});

/** `$withFact` takes a null member out, and this one has to arrive. */
it('does not take a default of null for no default', function () use ($bundle, $only): void {
    $read = FactsBundle::read($bundle(static function (array &$bundle): void {
        $bundle['operations'][0]['facts'][0]['type']['scalar'] = 'int';
        $bundle['operations'][0]['facts'][0]['default'] = null;
    }));

    expect($only($read)?->default)->toBeNull()
        ->and($read->problems())->toBe(['operations[0].facts[0].default is no value of the type.']);
});

it('keeps the first of two bounds of one kind, and names what a bound adds', function () use ($withFact, $only): void {
    $read = FactsBundle::read($withFact(['type' => ['kind' => 'scalar', 'scalar' => 'int'], 'constraints' => [
        ['is' => 'minimum', 'value' => 0, 'exclusive' => true],
        ['is' => 'minimum', 'value' => 5],
        ['is' => 'maximum', 'value' => 9],
    ]]));

    expect($only($read)?->schema)->toBe(['type' => 'integer', 'minimum' => 0, 'maximum' => 9])
        ->and($read->problems())->toBe([
            'operations[0].facts[0].constraints[0] has a `exclusive`, which is not read.',
            'operations[0].facts[0].constraints[1] states a second `minimum`, so the first stands.',
        ]);
});

it('tells operations apart by method, path and host', function () use ($bundle): void {
    $read = FactsBundle::read($bundle(static function (array &$bundle): void {
        $first = $bundle['operations'][0];
        $named = static function (string $name, array $operation) use ($first): array {
            $first['facts'][0]['name'] = $name;

            return [...$first, ...$operation];
        };
        $servers = ['fact' => 'operation', 'affects' => 'operation', 'producer' => 'fallback', 'layer' => 'fallback', 'servers' => [['url' => 'https://a.example.com']]];
        $bundle['operations'] = [
            $named('get', []),
            $named('post', ['method' => 'POST']),
            $named('admin', ['host' => 'admin.example.com', 'facts' => [...$named('admin', [])['facts'], $servers]]),
            $named('tenant', ['host' => '{tenant}.example.com', 'facts' => [...$named('tenant', [])['facts'], $servers]]),
        ];
    }));
    $names = static fn (string $method, string $path, ?string $host = null): ?array => ($facts = $read->facts($method, $path, $host)) === null ? null : array_column($facts, 'name');

    expect($names('GET', '/links/{link}'))->toBe(['get'])
        ->and($names('POST', '/links/{link}'))->toBe(['post'])
        ->and($names('GET', '/links/{link}', 'admin.example.com'))->toBe(['admin'])
        ->and($names('GET', '/links/{link}', '{tenant}.example.com'))->toBe(['tenant'])
        ->and($names('POST', '/links/{link}', 'admin.example.com'))->toBeNull()
        ->and($names('GET', '/links'))->toBeNull()
        ->and($read->problems())->toBe([]);
});

/** Anything less than an error would be an empty document, or half of one, that a client is then generated from. */
it('fails on a bundle it cannot read, and says what to do', function (string $json, string $problem, string $whatToDo = UnreadableBundleException::REWRITE): void {
    expect(fn () => FactsBundle::read($json))->toThrow(new UnreadableBundleException(...explode(' ', $problem, 2), whatToDo: $whatToDo));
})->with([
    'nothing' => ['', 'bundle is not JSON'],
    'half a bundle' => ['{"facts": "0.1"', 'bundle is not JSON'],
    'bytes that are not text' => ["{\"facts\": \"\xFF\"}", 'bundle is not JSON'],
    'a member name PHP cannot hold' => ['{"\u0000a": 1}', 'bundle is not JSON'],
    'absurd nesting' => [str_repeat('[', 100_000).str_repeat(']', 100_000), 'bundle nests more than 112 deep', 'Look there for a value inside a value inside a value, and say it another way.'],
    'a number PHP reads as infinite' => ['{"facts": "0.1", "types": {"a": {"schema": {"enum": [1, 1e999]}}}, "operations": []}', 'bundle.types.a.schema.enum[1] is a number too large to be written'],
    'one below nothing, by a number' => ['{"facts": "0.1", "operations": [{"facts": [{"examples": [{"0": -1e999}]}]}]}', 'bundle.operations[0].facts[0].examples[0].0 is a number too large to be written'],
    'a list' => ['[]', 'bundle is not an object'],
    'a word' => ['"0.1"', 'bundle is not an object'],
    'an empty object' => ['{}', 'bundle has no `facts`'],
    'a version of another kind' => ['{"facts": "1.0"}', 'bundle.facts is not a version this reads, which is 0.x', UnreadableBundleException::UPDATE],
    'operations by name' => ['{"facts": "0.1", "adapter": {}, "packages": {}, "types": {}, "operations": {"a": {}}}', 'bundle.operations is not a list'],
]);

it('reads a bundle right up to the bytes it may have, and fails on one past it', function () use ($bundle): void {
    expect(FactsBundle::read(str_pad($bundle(), FactsBundle::MAX_BYTES))->problems())->toBe([])
        ->and(fn () => FactsBundle::read(str_pad($bundle(), FactsBundle::MAX_BYTES + 1)))->toThrow(UnreadableBundleException::class, 'bundle has more than 16777216 bytes. Split the application over several documents.');
});

it('fails on a bundle without a part it must have', function (array $within, string $member, string $at) use ($bundle): void {
    $json = $bundle(static function (array &$bundle) use ($within, $member): void {
        $bundle['webhooks'] = [['name' => 'a', 'method' => 'POST', 'facts' => []]];
        $part = &$bundle;
        foreach ($within as $step) {
            $part = &$part[$step];
        }
        unset($part[$member]);
    });

    expect(fn () => FactsBundle::read($json))->toThrow(new UnreadableBundleException($at, "has no `{$member}`", UnreadableBundleException::REWRITE));
})->with(static function (): iterable {
    // The published schema says which those are, all but the version, whose absence is told as a wrong one.
    $schema = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/docs/design/multi-language/facts.schema.json'), true);
    foreach ([
        'bundle' => [[], array_diff($schema['required'], ['facts'])],
        'operations[0]' => [['operations', 0], $schema['$defs']['operation']['required']],
        'webhooks[0]' => [['webhooks', 0], $schema['$defs']['webhook']['required']],
        'operations[0].facts[0]' => [['operations', 0, 'facts', 0], $schema['$defs']['fact']['required']],
    ] as $at => [$within, $required]) {
        foreach ($required as $member) {
            yield "{$at} without {$member}" => [$within, $member, $at];
        }
    }
});

it('fails on a kind of fact nobody knows', function (mixed $kind, string $problem) use ($withFact): void {
    expect(fn () => FactsBundle::read($withFact(['fact' => $kind])))->toThrow(new UnreadableBundleException('operations[0].facts[0]', $problem, UnreadableBundleException::UPDATE));
})->with([
    'a kind from a later version' => ['cookie.jar', 'is a `cookie.jar` fact, which this version of Docuccino does not know'],
    'a kind that is no text' => [['parameter'], 'does not say what kind of fact it is'],
]);

it('fails on a major version it does not know, and reads a minor one', function (mixed $version, bool $reads) use ($bundle, $only): void {
    $json = $bundle(static function (array &$bundle) use ($version): void {
        $bundle['facts'] = $version;
    });

    $reads
        ? expect($only(FactsBundle::read($json)))->not->toBeNull()->and(FactsBundle::read($json)->problems())->toBe([])
        : expect(fn () => FactsBundle::read($json))->toThrow(UnreadableBundleException::class, 'bundle.facts is not a version this reads, which is 0.x. Update Docuccino and the adapter');
})->with([
    'this one' => ['0.1', true],
    'a later minor one' => ['0.12', true],
    'the next major one' => ['1.0', false],
    'one that only starts like this one' => ["0.1\n", false],
    'a number' => [0.1, false],
    'none' => [null, false],
]);

it('leaves out a fact it cannot trust, and says which', function (array $members, string $problem) use ($withFact, $only): void {
    $read = FactsBundle::read($withFact($members));

    expect($only($read))->toBeNull()
        ->and($read->problems())->toContain('operations[0].facts[0]'.$problem);
})->with([
    'a location that is a list' => [['affects' => ['query']], '.affects is not one this reads, which is path or query or header or cookie.'],
    'another location' => [['affects' => 'body'], '.affects is not one this reads, which is path or query or header or cookie.'],
    'a header no client can send' => [['affects' => 'header', 'name' => 'two words'], '.name is not a name a header can have.'],
    'one key of a header' => [['affects' => 'header', 'memberOf' => 'filter'], '.memberOf is read of a query parameter alone.'],
    'a group of headers' => [['affects' => 'header', 'group' => true], '.group is read of a query parameter alone.'],
    'a group with a type of its own' => [['group' => true], '.group is said of what has a value of its own, and only its members have one.'],
    'a path with a part that may be left out' => [['affects' => 'path', 'presence' => 'optional'], '.presence is `optional`, and a path always has all its parameters.'],
    'no name' => [['name' => null], '.name is not text without control characters.'],
    'an empty name' => [['name' => ''], '.name is not text without control characters.'],
    'a number for a name' => [['name' => 1], '.name is not text without control characters.'],
    'a name that ends a line' => [['name' => "token\n"], '.name is not text without control characters.'],
    'a name with a C1 control' => [['name' => "to\u{9B}ken"], '.name is not text without control characters.'],
    'a word for a type' => [['type' => 'string'], '.type is not an object.'],
    'a kind of type it does not know' => [['type' => ['kind' => 'tuple', 'items' => []]], '.type.kind is not one this reads, which is scalar or literal or null or list or map or union or intersection or object or ref or unknown.'],
    'a scalar it does not know' => [['type' => ['kind' => 'scalar', 'scalar' => 'decimal']], '.type.scalar is not one this reads, which is string or int or float or bool.'],
    'a yes for a presence' => [['presence' => true], '.presence is not one this reads, which is required or optional.'],
    'a type and a schema' => [['schema' => ['type' => 'string']], ' has a `type` and a `schema`, which may say two things.'],
    'a producer that is the core\'s own' => [['producer' => 'config'], '.producer is not one an adapter may name.'],
    'a producer spelled wrongly' => [['producer' => "integration:links\n"], '.producer is not one an adapter may name.'],
    'the overlay layer' => [['layer' => 'overlay'], '.layer is not one an adapter may claim.'],
    'the config layer' => [['layer' => 'config'], '.layer is not one an adapter may claim.'],
    'a specificity that is not a whole number' => [['specificity' => 1.5], '.specificity is not a whole number.'],
    'a specificity in words' => [['specificity' => '1'], '.specificity is not a whole number.'],
    'a layer by its rank' => [['layer' => 20], '.layer is not one an adapter may claim.'],
]);

/** An author's word is published whatever it is, but a `parameter` of that name is one no reader accepts. */
it('sends a parameter no request can carry as what it publishes', function (ParameterFact $fact, string $name) use ($bundle): void {
    $stated = OperationDraft::keepingFacts();
    $stated->state($fact);
    $sent = $stated->factData();
    $read = FactsBundle::read($bundle(static function (array &$bundle) use ($sent): void {
        $bundle['operations'][0]['facts'] = $sent;
    }));
    $operation = new OperationDraft;
    foreach ($read->facts('GET', '/links/{link}') ?? [] as $fragment) {
        $operation->state($fragment);
    }

    expect($read->problems())->toBe([])
        ->and($operation->parameterKeys())->toBe([$fact->in.':'.$name])
        ->and($operation->freeze()->toArray())->toBe($stated->freeze()->toArray());
})->with([
    'a header of two words' => [new ParameterFact('header', 'Bad Name', ['type' => 'string'], false, Contribution::attribute()), 'Bad Name'],
    'a query parameter with no name' => [new ParameterFact('query', '', ['type' => 'string'], false, Contribution::attribute()), ''],
    'a filter with no name' => [new ParameterFact('query', '', ['type' => 'string'], false, Contribution::integration('links'), memberOf: 'filter'), 'filter[]'],
]);

it('reads the values of a list without the names or descriptions that are not one for each', function (array $beside, string $problem) use ($withFact, $only): void {
    $read = FactsBundle::read($withFact(['constraints' => [['is' => 'oneOf', 'values' => ['a', 'b'], 'closed' => true, ...$beside]]]));

    expect($only($read)->schema)->toBe(['type' => 'string', 'enum' => ['a', 'b']])
        ->and($read->problems())->toBe(['operations[0].facts[0].constraints[0]'.$problem]);
})->with([
    'one name short' => [['names' => ['A']], '.names does not have one for each value.'],
    'a name that is a number' => [['names' => ['A', 2]], '.names[1] is not text without control characters.'],
    'one name for all' => [['names' => 'A'], '.names is not a list.'],
    'one description short' => [['descriptions' => ['First.']], '.descriptions does not have one for each value.'],
    'a description that is a number' => [['descriptions' => ['First.', 2]], '.descriptions[1] is not text.'],
]);

/** Later on only a whole parameter has its default held to its limits. */
it('holds the unchecked default of a key to its limits', function (int $default, array $problems) use ($withFact, $only): void {
    $read = FactsBundle::read($withFact([
        'memberOf' => 'page', 'type' => ['kind' => 'scalar', 'scalar' => 'int'], 'constraints' => [['is' => 'maximum', 'value' => 10]], 'default' => $default, 'defaultUnchecked' => true,
    ]));

    expect($only($read)->default)->toBe($problems === [] ? $default : null)
        ->and($only($read)->defaultUnchecked)->toBeFalse()
        ->and($read->problems())->toBe(['operations[0].facts[0].defaultUnchecked is read of a whole parameter alone.', ...$problems]);
})->with([
    'within them' => [5, []],
    'past them' => [500, ['operations[0].facts[0].default is past the limits of the type.']],
]);

it('publishes a fact without the part of it that cannot be trusted', function (array $sent, string $problem) use ($withFact, $only, $members): void {
    $read = FactsBundle::read($withFact($sent));

    expect($members($only($read)))->toBe($members(new ParameterFact('query', 'token', ['type' => 'string'], true, Contribution::integration('links'))))
        ->and($read->problems())->toBe(['operations[0].facts[0]'.$problem]);
})->with([
    'an unknown member' => [['deafult' => 1], ' has a `deafult`, which is not read.'],
    'an unknown member of its type' => [['type' => ['kind' => 'scalar', 'scalar' => 'string', 'size' => 1]], '.type has a `size`, which is not read.'],
    'a description that is not text' => [['description' => ['a']], '.description is not text.'],
    'constraints that are not a list' => [['constraints' => 'a'], '.constraints is not a list.'],
    'a constraint that is not an object' => [['constraints' => ['a']], '.constraints[0] is not an object.'],
    'a constraint it does not know' => [['constraints' => [['is' => 'divisible', 'value' => 1]]], '.constraints[0] is not a constraint this reads.'],
    'a number as the default for text' => [['default' => 1], '.default is no value of the type.'],
    'a default that is not known to be checked' => [['defaultUnchecked' => 'no'], '.defaultUnchecked is not true or false.'],
    'an example that is not in a list' => [['examples' => 'a'], '.examples is not a list.'],
    'keys sent some other way' => [['keys' => 'dots'], '.keys is not one this reads, which is brackets.'],
    'a key that may be left out of nothing' => [['keyOptional' => true], '.keyOptional is read of one key of a parameter alone.'],
    'a format that is not text' => [['constraints' => [['is' => 'format', 'value' => 1]]], '.constraints[0].value is not text without control characters.'],
    'values with something else between them' => [['delimiter' => '|'], '.delimiter is not one this reads, which is ,.'],
    'a record a query does not name' => [['binding' => ['key' => 'slug']], '.binding is read of a path parameter alone.'],
    'a format that ends a line' => [['constraints' => [['is' => 'format', 'value' => "a\nb"]]], '.constraints[0].value is not text without control characters.'],
    'values that may not be all there are' => [['constraints' => [['is' => 'oneOf', 'values' => ['a'], 'closed' => false]]], '.constraints[0] does not say its values are all there are, so any is accepted.'],
    'values that do not say whether they are' => [['constraints' => [['is' => 'oneOf', 'values' => ['a']]]], '.constraints[0] does not say its values are all there are, so any is accepted.'],
    'no values at all' => [['constraints' => [['is' => 'oneOf', 'values' => [], 'closed' => true]]], '.constraints[0] is not a constraint this reads.'],
    // One that could not be read is one the document would say is refused.
    'values the type cannot all hold' => [['constraints' => [['is' => 'oneOf', 'values' => ['a', 1], 'closed' => true]]], '.constraints[0] is not a constraint this reads.'],
    'a value that is no value' => [['constraints' => [['is' => 'oneOf', 'values' => ['a', null], 'closed' => true]]], '.constraints[0] is not a constraint this reads.'],
    'a length below nothing' => [['constraints' => [['is' => 'minLength', 'value' => -1]]], '.constraints[0] is not a constraint this reads.'],
    'an empty pattern' => [['constraints' => [['is' => 'pattern', 'value' => '']]], '.constraints[0] is not a constraint this reads.'],
    'a bound on text' => [['constraints' => [['is' => 'minimum', 'value' => 1]]], '.constraints[0] is not a constraint this reads.'],
    'a note that is not text' => [['constraints' => [['is' => 'note', 'note' => 1]]], '.constraints[0] is not a constraint this reads.'],
    'an empty note' => [['constraints' => [['is' => 'note', 'note' => '']]], '.constraints[0] is not a constraint this reads.'],
    'a blank note' => [['constraints' => [['is' => 'note', 'note' => " \n"]]], '.constraints[0] is not a constraint this reads.'],
    'a confidence above 1' => [['confidence' => 1.01], '.confidence is not a number from 0 to 1.'],
    'a confidence below 0' => [['confidence' => -1], '.confidence is not a number from 0 to 1.'],
    'a confidence in words' => [['confidence' => 'high'], '.confidence is not a number from 0 to 1.'],
    'a source that is a path' => [['source' => 'app/Links.php'], '.source is not an object.'],
    'a source with no file' => [['source' => ['line' => 1]], '.source.file is not text without control characters.'],
    'an absolute path' => [['source' => ['file' => '/etc/passwd']], '.source.file is not a path inside the project.'],
    'a drive' => [['source' => ['file' => 'C:\app\Links.php']], '.source.file is not a path inside the project.'],
    'a network share' => [['source' => ['file' => '\\\\host\share']], '.source.file is not a path inside the project.'],
    'a URL' => [['source' => ['file' => 'file:///etc/passwd']], '.source.file is not a path inside the project.'],
    'a path that climbs' => [['source' => ['file' => '../secrets.php']], '.source.file is not a path inside the project.'],
    'a path that climbs from within' => [['source' => ['file' => 'app\..\..\secrets.php']], '.source.file is not a path inside the project.'],
    'a line below zero' => [['source' => ['file' => 'a.php', 'line' => -1]], '.source.line is not a line number.'],
    'a line in words' => [['source' => ['file' => 'a.php', 'line' => '1']], '.source.line is not a line number.'],
    'an absolute symbol' => [['source' => ['file' => 'a.php', 'symbol' => '/srv/a.php::{closure}']], '.source.symbol starts with an absolute path.'],
    'a symbol at a backslash root' => [['source' => ['file' => 'a.php', 'symbol' => '\srv\a.php::{closure}']], '.source.symbol starts with an absolute path.'],
    'a symbol on a drive' => [['source' => ['file' => 'a.php', 'symbol' => 'C:\srv\a.php::{closure}']], '.source.symbol starts with an absolute path.'],
    'a symbol with a control character' => [['source' => ['file' => 'a.php', 'symbol' => "a\0b"]], '.source.symbol is not text without control characters.'],
]);

it('reads the facts beside one it cannot', function () use ($bundle): void {
    $read = FactsBundle::read($bundle(static function (array &$bundle): void {
        $native = static fn (string $affects): array => ['fact' => 'native', 'affects' => $affects, 'producer' => 'inference', 'layer' => 'inference', 'native' => ['kind' => 'constraint', 'id' => 'iban']];
        array_unshift($bundle['operations'][0]['facts'], $native('cookie'), $native('body'));
        array_unshift($bundle['operations'], [...$bundle['operations'][0], 'path' => ''], null);
    }));

    expect(array_column($read->facts('GET', '/links/{link}'), 'name'))->toBe(['token'])
        ->and($read->problems())->toBe([
            'operations[0].path is not text without control characters.',
            'operations[1] is not an object.',
            'operations[2].facts[0] is something the adapter could not translate, and nothing here can either.',
            'operations[2].facts[1] is something the adapter could not translate, and nothing here can either.',
        ]);
});

/** An operation with a fact missing looks like one that never had it, so what may restrict it takes it along. */
it('leaves out an operation when it cannot tell who can use it', function (mixed $fact, bool $leftOut) use ($bundle): void {
    $read = FactsBundle::read($bundle(static function (array &$bundle) use ($fact): void {
        $bundle['operations'][0]['facts'][] = is_array($fact) ? ['affects' => 'query', 'producer' => 'inference', 'layer' => 'inference', ...$fact] : $fact;
    }));

    expect($read->problems())->not->toBe([])
        ->and($read->facts('GET', '/links/{link}') === null)->toBe($leftOut);
})->with([
    'not an object' => ['nonsense', true],
    'nothing' => [null, true],
    'a body that is not whole' => [['fact' => 'body', 'affects' => 'body'], false],
    'something seen and not translated, about security' => [['fact' => 'native', 'affects' => 'security'], true],
    'something seen and not translated, about something nobody defined' => [['fact' => 'native', 'affects' => "header\n"], true],
    'something seen and not translated, about a response' => [['fact' => 'native', 'affects' => 'response:5XX'], false],
    'something seen and not translated, about the operation' => [['fact' => 'native', 'affects' => 'operation'], true],
    'something seen and not translated, about a parameter' => [['fact' => 'native', 'affects' => 'query', 'native' => ['kind' => 'constraint', 'id' => 'iban']], false],
    'a fragment of the operation' => [['fact' => 'openapi', 'affects' => 'operation', 'layer' => 'gossip', 'target' => '/x-a', 'value' => 1], true],
    'a fragment of a response' => [['fact' => 'openapi', 'affects' => 'response:200', 'layer' => 'gossip', 'target' => '/responses/200/links', 'value' => 1], false],
    'a fragment that is not of what it says it is about' => [['fact' => 'openapi', 'affects' => 'query', 'target' => '/security', 'value' => []], true],
    'a fragment of nobody knows what' => [['fact' => 'openapi', 'affects' => 'query', 'value' => []], true],
    'a body that says it is about security' => [['fact' => 'body', 'affects' => 'security'], true],
    'a parameter that says it is about security' => [['fact' => 'parameter', 'affects' => 'security'], true],
    'a parameter that says it is about the operation' => [['fact' => 'parameter', 'affects' => 'operation'], true],
    'an operation nobody may say is internal' => [['fact' => 'operation', 'affects' => 'operation', 'producer' => 'attribute', 'layer' => 'config', 'internal' => true], true],
    'an operation that is internal in words' => [['fact' => 'operation', 'affects' => 'operation', 'producer' => 'attribute', 'layer' => 'attribute', 'internal' => 'yes'], true],
    'an operation that says nothing of being internal' => [['fact' => 'operation', 'affects' => 'operation', 'producer' => 'attribute', 'layer' => 'config', 'summary' => 'Hi.'], true],
]);

/**
 * The entry repeats what its facts come to, so that one that went missing shows. What the facts come to is written
 * out here for each case: the highest rank wins, then the first stated, and with no fact the document's own holds.
 */
it('leaves out an operation whose facts are not what it says of itself', function (array $facts, ?array $document, mixed $security, mixed $authorization, ?string $wrong) use ($bundle): void {
    $read = FactsBundle::read($bundle(static function (array &$bundle) use ($facts, $security, $authorization): void {
        $facts = array_map(static fn (array $fact): array => ['affects' => 'security', 'producer' => 'integration:links', 'layer' => 'integration', ...$fact], $facts);
        $said = array_filter(['security' => $security, 'authorization' => $authorization], static fn (mixed $member): bool => $member !== null);
        $bundle['operations'][0] = ['method' => 'GET', 'path' => '/a', 'handler' => 'a', ...$said, 'facts' => $facts];
    }), new DocumentConfig('default', ['title' => 'A', 'version' => '1'], security: array_filter(['document' => $document], is_array(...))));

    expect($read->facts('GET', '/a') === null)->toBe($wrong !== null)
        ->and($read->problems())->toBe($wrong === null ? [] : ['operations[0].'.$wrong]);
})->with(function (): iterable {
    $key = ['key' => []];
    $oauth = ['oauth' => ['read', 'write']];
    $asks = static fn (array|stdClass ...$anyOf): array => ['fact' => 'security', 'anyOf' => $anyOf];
    $needs = static fn (array ...$requires): array => ['fact' => 'authorization', 'requires' => $requires];
    $edit = ['grant' => 'permission', 'match' => 'any', 'values' => ['edit']];
    $admin = ['grant' => 'role', 'match' => 'any', 'values' => ['admin']];
    $read = ['grant' => 'tokenAbility', 'match' => 'all', 'values' => ['read', 'write']];
    $other = static fn (string $member): string => $member.' is not what the facts and the document\'s own security add up to, so the operation is left out.';

    // What it says, and is so.
    yield 'no facts, and open' => [[], null, [], [], null];
    yield 'no facts, in a document that asks for nothing' => [[], [], [], [], null];
    yield 'no facts, in a document that asks for a scheme' => [[], [$key], [$key], [], null];
    yield 'nothing asked for, in a document that asks for a scheme' => [[$asks()], [$key], [], [], null];
    yield 'a scheme or nothing' => [[$asks($key, new stdClass)], null, [$key, new stdClass], [], null];
    yield 'the first of two that disagree' => [[$asks($key), $asks($oauth)], null, [$key], [], null];
    yield 'the higher of two that disagree' => [[$asks($key), ['layer' => 'attribute', ...$asks($oauth)]], null, [$oauth], [], null];
    yield 'every kind of grant' => [[$needs($edit, $admin, ['realm' => 'staff', ...$edit, 'grant' => 'roleOrPermission'], $read)], null, [], [$edit, $admin, ['realm' => 'staff', ...$edit, 'grant' => 'roleOrPermission'], $read], null];

    // The document publishes these alike.
    yield 'the schemes of one requirement in another order' => [[$asks(['key' => [], ...$oauth])], null, [[...$oauth, 'key' => []]], [], null];
    yield 'one requirement twice' => [[$asks($key, $key)], null, [$key], [], null];
    yield 'abilities before permissions' => [[$needs($edit, $read)], null, [], [$read, $edit], null];

    // And these not.
    yield 'the alternatives in another order' => [[$asks($key, $oauth)], null, [$oauth, $key], [], $other('security')];
    yield 'the scopes in another order' => [[$asks($oauth)], null, [['oauth' => ['write', 'read']]], [], $other('security')];

    // One fact of several is gone, or was never published.
    yield 'the only scheme is gone' => [[], null, [$key], [], $other('security')];
    yield 'the stricter of two schemes is gone' => [[$asks($key)], null, [$oauth], [], $other('security')];
    yield 'a stricter scheme than the document\'s is gone' => [[], [$key], [$oauth], [], $other('security')];
    yield 'the document\'s own is not known' => [[], null, [$key], [], $other('security')];
    yield 'an alternative too many' => [[$asks($key, $oauth)], null, [$key], [], $other('security')];
    yield 'a scope short' => [[$asks(['oauth' => ['read']])], null, [$oauth], [], $other('security')];
    yield 'open, and a scheme is asked for' => [[$asks($key)], null, [], [], $other('security')];
    yield 'the only grant is gone' => [[], null, [], [$edit], $other('authorization')];
    yield 'one grant of two is gone' => [[$needs($edit)], null, [], [$edit, $admin], $other('authorization')];
    yield 'two facts of one rank, of which one is published' => [[$needs($edit), $needs($admin)], null, [], [$edit, $admin], $other('authorization')];
    yield 'another realm' => [[$needs($edit)], null, [], [['realm' => 'staff', ...$edit]], $other('authorization')];
    yield 'any ability for all of them' => [[$needs(['match' => 'any'] + $read)], null, [], [$read], $other('authorization')];

    // It does not say, or not so that it can be read.
    yield 'security in a word' => [[], null, 'open', [], 'security is not a list of requirements.'];
    yield 'authorization in a word' => [[], null, [], 'none', 'authorization is not a list of requirements.'];
    yield 'a grant nobody defined' => [[], null, [], [['grant' => 'guard'] + $edit], 'authorization[0].grant is not one this reads, which is permission or role or roleOrPermission or tokenAbility.'];
});

/** Neither entry can be taken for the true one, so which came first may not matter either. */
it('leaves out an operation with two entries', function (array $first, array $second) use ($bundle): void {
    $entry = ['method' => 'GET', 'path' => '/a', 'handler' => 'a', 'security' => [], 'authorization' => [], 'facts' => []];
    foreach ([[$first, $second], [$second, $first]] as $pair) {
        $read = FactsBundle::read($bundle(static function (array &$bundle) use ($pair, $entry): void {
            $bundle['operations'] = [[...$entry, ...$pair[0]], [...$entry, 'path' => '/b'], [...$entry, ...$pair[1]]];
        }));

        expect($read->facts('GET', '/a', $first['host'] ?? null))->toBeNull()
            ->and($read->facts('GET', '/a', $second['host'] ?? null))->toBeNull()
            ->and($read->facts('GET', '/b'))->toBe([])
            ->and($read->problems())->toContain('operations[2] is a second entry for one operation, so the operation is left out.');
    }
})->with([
    'alike' => [[], []],
    'one that says more' => [[], ['facts' => [null]]],
    'one host, in two cases' => [['host' => 'a.example.com'], ['host' => 'A.example.com']],
]);

it('leaves out an operation another entry may have meant', function (array $entry, string $problem) use ($bundle): void {
    $canonical = ['method' => 'GET', 'path' => '/a/b', 'handler' => 'a', 'security' => [], 'authorization' => [], 'facts' => []];
    foreach ([[$canonical, [...$canonical, ...$entry]], [[...$canonical, ...$entry], $canonical]] as $operations) {
        $read = FactsBundle::read($bundle(static function (array &$bundle) use ($operations): void {
            $bundle['operations'] = $operations;
        }));

        expect($read->facts('GET', '/a/b'))->toBeNull()
            ->and($read->facts($entry['method'] ?? 'GET', $entry['path'] ?? '/a/b'))->toBeNull()
            ->and(implode("\n", $read->problems()))->toContain($problem);
    }
})->with([
    'a slash at the end' => [['path' => '/a/b/'], '.path is another way to write `/a/b`, so the operation is left out.'],
    'no slash at the start' => [['path' => 'a/b'], '.path does not start with a slash.'],
    'two slashes' => [['path' => '/a//b'], '.path is another way to write `/a/b`, so the operation is left out.'],
    'a segment that stays' => [['path' => '/a/./b'], '.path is another way to write `/a/b`, so the operation is left out.'],
    'a segment that climbs' => [['path' => '/a/c/../b'], '.path is another way to write `/a/b`, so the operation is left out.'],
    'one that climbs in disguise' => [['path' => '/a/c/%2e%2E/b'], '.path is another way to write `/a/b`, so the operation is left out.'],
    'a letter escaped' => [['path' => '/%61/b'], '.path is another way to write `/a/b`, so the operation is left out.'],
    'a query' => [['path' => '/a/b?c=/d'], '.path is another way to write `/a/b`, so the operation is left out.'],
    'a line break' => [['path' => "/a/b\n"], '.path is not text without control characters.'],
    'a method in lower case' => [['method' => 'get'], '.method is not one this reads'],
    'a method with a space' => [['method' => 'GET '], '.method is not one this reads'],
    'a host that is empty' => [['host' => ''], '.host is not text without control characters.'],
    'a host that is nothing' => [['host' => null], '.host is not text without control characters.'],
]);

it('takes the paths the schema takes', function (string $path, bool $accepted) use ($bundle): void {
    $schema = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/docs/design/multi-language/facts.schema.json'), true);
    $read = FactsBundle::read($bundle(static function (array &$bundle) use ($path): void {
        $bundle['operations'][0]['path'] = $path;
    }));

    expect($read->facts('GET', $path) !== null)->toBe($accepted)
        ->and(preg_match('~'.$schema['$defs']['operation']['properties']['path']['pattern'].'~uD', $path) === 1)->toBe($accepted);
})->with([
    'the root' => ['/', true],
    'segments' => ['/a/b-c_d.e~f', true],
    'a parameter' => ['/a/{b}/c.{format}', true],
    'dots that are a name' => ['/a/...', true],
    'letters of any script' => ['/größe', true],
    'an escape that has to be' => ['/a%2Fb%20c%C3%A9', true],
    'upper case' => ['/A', true],
    'nothing' => ['', false],
    'no slash at the start' => ['a', false],
    'only slashes' => ['//', false],
    'a slash at the end' => ['/a/', false],
    'two slashes' => ['/a//b', false],
    'a dot' => ['/a/.', false],
    'two dots' => ['/../a', false],
    'an optional parameter' => ['/a/{b?}', false],
    'a query' => ['/a?b', false],
    'a fragment' => ['/a#b', false],
    'an escaped letter' => ['/%7Aoo', false],
    'an escaped digit' => ['/a%30', false],
    'an escaped dash' => ['/a%2Db', false],
    'an escape in lower case' => ['/a%c3%A9', false],
    'an escape half in lower case' => ['/a%2f', false],
    'a line break' => ["/a\n", false],
]);

it('reads what the default tag is made from', function () use ($bundle): void {
    $read = static fn (mixed $group): FactsBundle => FactsBundle::read($bundle(static function (array &$bundle) use ($group): void {
        $bundle['operations'][0]['group'] = $group;
    }));

    expect($read('Blog posts')->group('GET', '/links/{link}'))->toBe('Blog posts')
        ->and($read('Blog posts')->problems())->toBe([])
        ->and($read('Blog posts')->group('GET', '/links'))->toBeNull()
        ->and($read("Post\0")->group('GET', '/links/{link}'))->toBeNull()
        ->and($read("Post\0")->facts('GET', '/links/{link}'))->toHaveCount(1)
        ->and($read("Post\0")->problems())->toBe(['operations[0].group is not text without control characters.']);
});

it('leaves out an operation whose facts are not a list', function (mixed $facts) use ($bundle): void {
    $read = FactsBundle::read($bundle(static function (array &$bundle) use ($facts): void {
        $bundle['operations'][0]['facts'] = $facts;
    }));

    expect($read->facts('GET', '/links/{link}'))->toBeNull()
        ->and($read->problems())->toBe(['operations[0].facts is not a list, so its operation is left out.']);
})->with(['none' => [null], 'by name' => [['a' => []]], 'text' => ['none']]);

it('reads what each security scheme is, and names one it cannot', function () use ($bundle): void {
    $key = ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Key'];
    $read = FactsBundle::read($bundle(static function (array &$bundle) use ($key): void {
        $bundle['securitySchemes'] = ['key' => $key, '7' => $key, 'a key' => $key, 'word' => 'bearer', 'other' => ['type' => 'bearer']];
    }));

    expect($read->securityScheme('key'))->toBe($key)
        ->and($read->securityScheme('7'))->toBe($key)
        ->and($read->securityScheme('a key'))->toBeNull()
        ->and($read->securityScheme('word'))->toBeNull()
        ->and($read->securityScheme('other'))->toBeNull()
        ->and($read->facts('GET', '/links/{link}'))->toHaveCount(1)
        ->and($read->problems())->toBe([
            'securitySchemes.a key is not a name a component can have.',
            'securitySchemes.word is not an object.',
            'securitySchemes.other.type is not one this reads, which is apiKey or http or mutualTLS or oauth2 or openIdConnect.',
        ]);
});

it('tells an operation with nothing to say from one that is not there', function () use ($bundle): void {
    $read = FactsBundle::read($bundle(static function (array &$bundle): void {
        $bundle['operations'][0]['facts'] = [];
    }));

    expect($read->facts('GET', '/links/{link}'))->toBe([])
        ->and($read->facts('GET', '/links'))->toBeNull();
});

it('reads the methods the schema lists, and names any other', function () use ($bundle): void {
    $schema = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/docs/design/multi-language/facts.schema.json'), true);
    $listed = $schema['$defs']['method']['enum'];
    $read = static fn (mixed $method): FactsBundle => FactsBundle::read($bundle(static function (array &$bundle) use ($method): void {
        $bundle['operations'][0]['method'] = $method;
    }));

    foreach ($listed as $method) {
        expect($read($method)->facts($method, '/links/{link}'))->toHaveCount(1, $method);
    }
    foreach (['get', 'CONNECT', "GET\n", null] as $method) {
        expect($read($method)->problems())->toBe(['operations[0].method is not one this reads, which is '.implode(' or ', $listed).'.']);
    }
    expect(count($listed))->toBeGreaterThan(5);
});

it('names a path no route could have', function () use ($bundle): void {
    $read = FactsBundle::read($bundle(static function (array &$bundle): void {
        $bundle['operations'][0]['path'] = 'links/{link}';
    }));

    expect($read->facts('GET', 'links/{link}'))->toBeNull()
        ->and($read->problems())->toBe(['operations[0].path does not start with a slash.']);
});

it('keeps every fact about one parameter, in the order stated', function () use ($bundle): void {
    $read = FactsBundle::read($bundle(static function (array &$bundle): void {
        $fact = $bundle['operations'][0]['facts'][0];
        $bundle['operations'][0]['facts'] = [
            [...$fact, 'description' => 'First.'],
            [...$fact, 'description' => 'Second.', 'layer' => 'attribute'],
            [...$fact, 'description' => 'Another producer.', 'producer' => 'inference'],
            [...$fact, 'description' => 'Another name.', 'name' => 'page'],
        ];
    }));

    expect(array_column($read->facts('GET', '/links/{link}'), 'description'))->toBe(['First.', 'Second.', 'Another producer.', 'Another name.'])
        ->and($read->problems())->toBe([]);
});

it('does not take an operation whose host it cannot read for one on every host', function () use ($bundle, $only): void {
    $read = FactsBundle::read($bundle(static function (array &$bundle): void {
        $bundle['operations'][0]['host'] = '';
    }));

    expect($only($read))->toBeNull()
        ->and($read->problems())->toBe(['operations[0].host is not text without control characters.']);
});

it('prints nothing a bundle sent as it was sent', function () use ($bundle): void {
    $read = FactsBundle::read($bundle(static function (array &$bundle): void {
        $bundle["\e[31mred"] = 1;
        // PHP turns this member's name into a number.
        $bundle['7'] = 1;
        $bundle['operations'][0]["a\u{202E}b"] = 1;
    }));

    expect($read->problems())->toBe([
        'bundle has a `\x1B[31mred`, which is not read.',
        'bundle has a `7`, which is not read.',
        'operations[0] has a `a\u{202E}b`, which is not read.',
    ]);
});

/** Many types can lead to one key of any length, and each says so. */
it('keeps a problem short however much it quotes, and its end', function (): void {
    $key = str_repeat('é', 100_000);
    $problems = FactsBundle::read((string) json_encode(['facts' => '0.1', 'adapter' => [], 'packages' => [], 'types' => new stdClass, 'operations' => [], $key => 1]))->problems();

    expect($problems)->toHaveCount(1)
        ->and(strlen($problems[0]))->toBeLessThan(600)
        ->and(mb_check_encoding($problems[0], 'UTF-8'))->toBeTrue()
        ->and($problems[0])->toStartWith('bundle')->toEndWith('.');
});

/**
 * What a part of a type accepts decides, under `not`, what the rest refuses. So a fact that leads to a type
 * nobody could read accepts anything, whichever type stands between them.
 */
it('accepts anything where a type leads to one that was not read', function (array $members, array $types, string $layer, ?string $lost): void {
    $facts = [
        // Found first, and still standing where only what was found is lost.
        ['fact' => 'parameter', 'affects' => 'query', 'producer' => 'fallback', 'layer' => 'fallback', 'name' => 'a', 'type' => ['kind' => 'scalar', 'scalar' => 'int'], 'constraints' => [['is' => 'minimum', 'value' => 5]], 'default' => 9],
        ['fact' => 'parameter', 'affects' => 'query', 'producer' => $layer, 'layer' => $layer, 'name' => 'a', 'presence' => 'required', ...$members],
    ];
    $bundle = FactsBundle::read((string) json_encode(['facts' => '0.1', 'adapter' => [], 'packages' => [], 'types' => (object) $types, 'operations' => [
        ['method' => 'GET', 'path' => '/a', 'handler' => 'a', 'security' => [], 'authorization' => [], 'facts' => $facts],
    ]]));
    $operation = new OperationDraft;
    foreach ($bundle->facts('GET', '/a') ?? [] as $fact) {
        $operation->state($fact);
    }
    $schema = $operation->freeze()->toArray()['parameters'][0]['schema'];
    unset($schema['x-docuccino']);

    if ($lost === null) {
        expect($bundle->problems())->toBe([])->and($schema)->toHaveKey('not');

        return;
    }
    expect($bundle->problems())->toContain("operations[0].facts[1] leads to `#/components/schemas/{$lost}`, which is no type that was read, so anything is accepted.")
        ->and($schema)->toBe($layer === 'attribute' ? ['default' => 9] : ['type' => 'integer', 'default' => 9, 'minimum' => 5]);
})->with([
    'directly' => [['type' => ['kind' => 'ref', 'type' => 'gone']], [], 'attribute', 'gone'],
    'by a list' => [['type' => ['kind' => 'list', 'items' => ['kind' => 'ref', 'type' => 'gone']]], [], 'attribute', 'gone'],
    'by a literal' => [['schema' => ['not' => ['$ref' => '#/components/schemas/gone']]], [], 'attribute', 'gone'],
    'by a type that accepts anything because of it' => [['schema' => ['not' => ['$ref' => '#/components/schemas/b']]], ['b' => ['name' => 'B', 'schema' => ['items' => ['$ref' => '#/components/schemas/gone']]]], 'attribute', 'gone'],
    'found, and not declared' => [['type' => ['kind' => 'ref', 'type' => 'gone']], [], 'inference', 'gone'],
    'not at all' => [['schema' => ['not' => ['$ref' => '#/components/schemas/b']]], ['b' => ['name' => 'B', 'schema' => ['type' => 'null']]], 'attribute', null],
]);

/** OpenAPI has every path parameter required, and a document that leaves it out of one is not valid. */
it('publishes a path parameter as required whether or not a fact says so', function (array $presences, array $problems): void {
    $facts = array_map(static fn (?string $presence): array => [
        'fact' => 'parameter', 'affects' => 'path', 'producer' => 'inference', 'layer' => 'inference', 'name' => 'id',
        'type' => ['kind' => 'scalar', 'scalar' => 'int'], ...($presence === null ? [] : ['presence' => $presence]),
    ], $presences);
    $bundle = FactsBundle::read((string) json_encode(['facts' => '0.1', 'adapter' => [], 'packages' => [], 'types' => new stdClass, 'operations' => [
        ['method' => 'GET', 'path' => '/a/{id}', 'handler' => 'a', 'security' => [], 'authorization' => [], 'facts' => $facts],
    ]]));
    $operation = new OperationDraft;
    foreach ($bundle->facts('GET', '/a/{id}') ?? [] as $fact) {
        $operation->state($fact);
    }

    expect($operation->freeze()->toArray()['parameters'][0])->toMatchArray(['in' => 'path', 'name' => 'id', 'required' => true])
        ->and($bundle->problems())->toBe($problems);
})->with([
    'by none' => [[null, null], ['operations[0].facts never say that the path parameter `id` is required, so it is taken to be.']],
    'by the second alone' => [[null, 'required'], []],
    'by all' => [['required', 'required'], []],
]);

it('reads a write as part of its operation, whatever it is about', function (array $write, array $beside, array $problems, Closure $holds) use ($bundle): void {
    $read = FactsBundle::read($bundle(static function (array &$bundle) use ($write, $beside): void {
        $bundle['types'] = $beside['types'] ?? $bundle['types'];
        $bundle['operations'][0] = [...$bundle['operations'][0], ...array_diff_key($beside, ['types' => true])];
        $bundle['operations'][0]['facts'][] = ['fact' => 'openapi', 'producer' => 'acme', 'layer' => 'config', ...$write];
    }));
    $operation = new OperationDraft;
    foreach ($read->facts('GET', '/links/{link}', $beside['host'] ?? null) ?? [] as $fact) {
        $operation->state($fact);
    }

    expect($read->problems())->toBe($problems)
        ->and($holds($operation->freeze()->toArray()))->toBeTrue();
})->with([
    'who may call it, as the entry says too' => [
        ['affects' => 'security', 'target' => '/security', 'value' => [['token' => []]]], ['security' => [['token' => []]]], [],
        static fn (array $out): bool => $out['security'] === [['token' => []]],
    ],
    'the servers of one on a host' => [
        ['affects' => 'operation', 'target' => '/servers', 'value' => [['url' => 'https://a.example.com']]], ['host' => 'a.example.com'], [],
        static fn (array $out): bool => $out['servers'] === [['url' => 'https://a.example.com']],
    ],
    'an answer of a type that could not be read' => [
        ['affects' => 'response:200', 'target' => '/responses/200/content/application~1json/schema', 'value' => ['$ref' => '#/components/schemas/refused'], 'isWhole' => true], ['types' => ['refused' => 5]],
        ['types.refused is not an object.', 'operations[0].facts[1] leads to `#/components/schemas/refused`, which is no type that was read, so anything is accepted.', 'operations[0].facts[1] is about an answer, so `200` is published with a body of any shape.'],
        static fn (array $out): bool => $out['responses']['200']['content'] == ['*/*' => ['schema' => []]],
    ],
    'a parameter of a type that could not be read' => [
        ['affects' => 'query', 'target' => '/parameters/query:token/schema', 'value' => ['$ref' => '#/components/schemas/refused'], 'isWhole' => true], ['types' => ['refused' => 5]],
        ['types.refused is not an object.', 'operations[0].facts[1] leads to `#/components/schemas/refused`, which is no type that was read, so anything is accepted.'],
        static fn (array $out): bool => array_diff_key($out['parameters'][0]['schema'], ['x-docuccino' => true]) === [],
    ],
    'an answer of a type nobody sent, as a build without a bundle publishes it' => [
        ['affects' => 'response:200', 'target' => '/responses/200/content/application~1json/schema', 'value' => ['$ref' => '#/components/schemas/nowhere'], 'isWhole' => true], [], [],
        static fn (array $out): bool => $out['responses']['200']['content']['application/json']['schema']['$ref'] === '#/components/schemas/nowhere',
    ],
    'a shared response nobody sent' => [
        ['affects' => 'response:409', 'target' => '/responses/409/$ref', 'value' => '#/components/responses/nowhere'], [], [],
        static fn (array $out): bool => $out['responses']['409']['$ref'] === '#/components/responses/nowhere',
    ],
]);

it('leaves out a webhook a write gives a caller, and only such a write where it is of a path', function () use ($bundle): void {
    $write = ['fact' => 'openapi', 'producer' => 'acme', 'layer' => 'config'];
    $read = FactsBundle::read($bundle(static function (array &$bundle) use ($write): void {
        $bundle['webhooks'] = [
            ['name' => 'paid', 'method' => 'POST', 'facts' => [[...$write, 'affects' => 'security', 'target' => '/security', 'value' => []]]],
            ['name' => 'sent', 'method' => 'POST', 'facts' => [[...$write, 'affects' => 'path', 'target' => '/parameters/path:id', 'value' => new stdClass]]],
        ];
    }));

    expect(array_map(static fn (array $webhook): array => [$webhook['name'], $webhook['facts']], $read->webhooks()))->toBe([['sent', []]]);
});
