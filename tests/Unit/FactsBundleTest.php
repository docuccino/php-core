<?php

declare(strict_types=1);

use Docuccino\Core\Facts\FactsBundle;
use Docuccino\Core\Facts\ParameterFact;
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

$only = static fn (FactsBundle $read): ?ParameterFact => $read->parameters('GET', '/links/{link}')[0] ?? null;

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
    'required text' => [new ParameterFact('query', 'token', 'string', true, Contribution::integration('links'))],
    'an optional whole number' => [new ParameterFact('query', 'page', 'int', false, Contribution::integration('links'))],
    'a description' => [new ParameterFact('query', 'token', 'string', true, Contribution::integration('links'), "Two\nlines – ünïcode.")],
    'an empty description, which is not an absent one' => [new ParameterFact('query', 'token', 'string', true, Contribution::integration('links'), '')],
    'notes, in order' => [new ParameterFact('query', 'token', 'string', true, Contribution::integration('links'), notes: ['b', 'a'])],
    'a whole source' => [new ParameterFact('query', 'token', 'string', true, Contribution::integration('links', new Source('app/Links.php', 12, 'App\Links::show')))],
    'a source with no line' => [new ParameterFact('query', 'token', 'string', true, Contribution::integration('links', new Source('app/Links.php')))],
    'a source on line 0' => [new ParameterFact('query', 'token', 'string', true, Contribution::integration('links', new Source('app/Links.php', 0)))],
    'a closure\'s source' => [new ParameterFact('query', 'token', 'string', true, Contribution::integration('links', new Source('routes/api.php', 3, 'routes/api.php::{closure}')))],
    'a symbol with a scope in it' => [new ParameterFact('query', 'token', 'string', true, Contribution::integration('links', new Source('app.php', 3, 'App::show')))],
    'the fallback layer' => [new ParameterFact('query', 'token', 'string', true, Contribution::fallback())],
    'the inference layer' => [new ParameterFact('query', 'token', 'string', true, Contribution::inference())],
    'the docblock layer' => [new ParameterFact('query', 'token', 'string', true, Contribution::docblock())],
    'the attribute layer' => [new ParameterFact('query', 'token', 'string', true, Contribution::attribute())],
    'a layer its producer does not usually speak at' => [new ParameterFact('query', 'token', 'string', true, new Contribution(Layer::Fallback, 'inference'))],
]);

it('refuses to write what would be lost on the way', function (Contribution $by): void {
    expect(fn (): array => (new ParameterFact('query', 'token', 'string', true, $by))->toArray())->toThrow(LogicException::class);
})->with([
    'a confidence' => [Contribution::integration('links', confidence: 0.5)],
    'a specificity' => [Contribution::integration('links', specificity: 1)],
]);

it('tells operations apart by method, path and host', function () use ($bundle): void {
    $read = FactsBundle::read($bundle(static function (array &$bundle): void {
        $first = $bundle['operations'][0];
        $named = static function (string $name, array $operation) use ($first): array {
            $first['facts'][0]['name'] = $name;

            return [...$first, ...$operation];
        };
        $bundle['operations'] = [
            $named('get', []),
            $named('post', ['method' => 'POST']),
            $named('admin', ['host' => 'admin.example.com']),
            $named('tenant', ['host' => '{tenant}.example.com']),
        ];
    }));
    $names = static fn (string $method, string $path, ?string $host = null): array => array_column($read->parameters($method, $path, $host), 'name');

    expect($names('GET', '/links/{link}'))->toBe(['get'])
        ->and($names('POST', '/links/{link}'))->toBe(['post'])
        ->and($names('GET', '/links/{link}', 'admin.example.com'))->toBe(['admin'])
        ->and($names('GET', '/links/{link}', '{tenant}.example.com'))->toBe(['tenant'])
        ->and($names('POST', '/links/{link}', 'admin.example.com'))->toBe([])
        ->and($names('GET', '/links'))->toBe([])
        ->and($read->problems())->toBe([]);
});

it('refuses a bundle it cannot read at all', function (string $json, string $problem): void {
    $read = FactsBundle::read($json);

    expect($read->parameters('GET', '/links/{link}'))->toBe([])
        ->and($read->problems())->toBe([$problem]);
})->with([
    'nothing' => ['', 'bundle is not JSON, or is nested too deeply to read.'],
    'half a bundle' => ['{"facts": "0.1"', 'bundle is not JSON, or is nested too deeply to read.'],
    'bytes that are not text' => ["{\"facts\": \"\xFF\"}", 'bundle is not JSON, or is nested too deeply to read.'],
    'a member name PHP cannot hold' => ['{"\u0000a": 1}', 'bundle is not JSON, or is nested too deeply to read.'],
    'absurd nesting' => [str_repeat('[', 100_000).str_repeat(']', 100_000), 'bundle is not JSON, or is nested too deeply to read.'],
    'a list' => ['[]', 'bundle is not an object.'],
    'a word' => ['"0.1"', 'bundle is not an object.'],
    'an empty object' => ['{}', 'bundle.facts is not a version this reads, which is 0.x.'],
    'no operations' => ['{"facts": "0.1"}', 'operations is not a list.'],
    'operations by name' => ['{"facts": "0.1", "operations": {"a": {}}}', 'operations is not a list.'],
    'an operation that is a list' => ['{"facts": "0.1", "operations": [[1]]}', 'operations[0] is not an object.'],
]);

it('refuses a major version it does not know, and reads a minor one', function (mixed $version, bool $reads) use ($bundle, $only): void {
    $read = FactsBundle::read($bundle(static function (array &$bundle) use ($version): void {
        $bundle['facts'] = $version;
    }));

    expect($only($read) !== null)->toBe($reads)
        ->and($read->problems())->toBe($reads ? [] : ['bundle.facts is not a version this reads, which is 0.x.']);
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
    'no kind' => [['fact' => null], '.fact is not text without control characters.'],
    'a kind it does not know' => [['fact' => 'cookie.jar'], ' is a `cookie.jar` fact, which is not read.'],
    'no location' => [['affects' => null], '.affects is not one this reads, which is query.'],
    'a location that is a list' => [['affects' => ['query']], '.affects is not one this reads, which is query.'],
    'another location' => [['affects' => 'path'], '.affects is not one this reads, which is query.'],
    'no name' => [['name' => null], '.name is not text without control characters.'],
    'an empty name' => [['name' => ''], '.name is not text without control characters.'],
    'a number for a name' => [['name' => 1], '.name is not text without control characters.'],
    'a name that ends a line' => [['name' => "token\n"], '.name is not text without control characters.'],
    'a name with a C1 control' => [['name' => "to\u{9B}ken"], '.name is not text without control characters.'],
    'no type' => [['type' => null], '.type is not an object.'],
    'a word for a type' => [['type' => 'string'], '.type is not an object.'],
    'a kind of type it does not know' => [['type' => ['kind' => 'ref', 'type' => 'Post']], '.type.kind is not one this reads, which is scalar.'],
    'a scalar it does not know' => [['type' => ['kind' => 'scalar', 'scalar' => 'decimal']], '.type.scalar is not one this reads, which is string or int.'],
    'no presence' => [['presence' => null], '.presence is not one this reads, which is required or optional.'],
    'a yes for a presence' => [['presence' => true], '.presence is not one this reads, which is required or optional.'],
    'no producer' => [['producer' => null], '.producer is not one an adapter may name.'],
    'a producer that is the core\'s own' => [['producer' => 'config'], '.producer is not one an adapter may name.'],
    'a producer spelled wrongly' => [['producer' => "integration:links\n"], '.producer is not one an adapter may name.'],
    'no layer' => [['layer' => null], '.layer is not one an adapter may claim.'],
    'the overlay layer' => [['layer' => 'overlay'], '.layer is not one an adapter may claim.'],
    'the config layer' => [['layer' => 'config'], '.layer is not one an adapter may claim.'],
    'a layer by its rank' => [['layer' => 20], '.layer is not one an adapter may claim.'],
]);

it('publishes a fact without the part of it that cannot be trusted', function (array $sent, string $problem) use ($withFact, $only, $members): void {
    $read = FactsBundle::read($withFact($sent));

    expect($members($only($read)))->toBe($members(new ParameterFact('query', 'token', 'string', true, Contribution::integration('links'))))
        ->and($read->problems())->toBe(['operations[0].facts[0]'.$problem]);
})->with([
    'an unknown member' => [['deafult' => 1], ' has a `deafult`, which is not read.'],
    'an unknown member of its type' => [['type' => ['kind' => 'scalar', 'scalar' => 'string', 'format' => 'uuid']], '.type has a `format`, which is not read.'],
    'a description that is not text' => [['description' => ['a']], '.description is not text.'],
    'constraints that are not a list' => [['constraints' => 'a'], '.constraints is not a list.'],
    'a constraint that is not an object' => [['constraints' => ['a']], '.constraints[0] is not an object.'],
    'a constraint it does not know' => [['constraints' => [['is' => 'maxLength', 'value' => 1]]], '.constraints[0] is not a constraint this reads.'],
    'a note that is not text' => [['constraints' => [['is' => 'note', 'note' => 1]]], '.constraints[0] is not a constraint this reads.'],
    'an empty note' => [['constraints' => [['is' => 'note', 'note' => '']]], '.constraints[0] is not a constraint this reads.'],
    'a blank note' => [['constraints' => [['is' => 'note', 'note' => " \n"]]], '.constraints[0] is not a constraint this reads.'],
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
        array_unshift($bundle['operations'][0]['facts'], 'nonsense', ['fact' => 'body']);
        array_unshift($bundle['operations'], ['method' => 'GET'], null);
    }));

    expect(array_column($read->parameters('GET', '/links/{link}'), 'name'))->toBe(['token'])
        ->and($read->problems())->toBe([
            'operations[0].path is not text without control characters.',
            'operations[1] is not an object.',
            'operations[2].facts[0] is not an object.',
            'operations[2].facts[1] is a `body` fact, which is not read.',
        ]);
});

it('reads the methods the schema lists, and names any other', function () use ($bundle): void {
    $schema = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/docs/design/multi-language/facts.schema.json'), true);
    $listed = $schema['$defs']['operation']['properties']['method']['enum'];
    $read = static fn (mixed $method): FactsBundle => FactsBundle::read($bundle(static function (array &$bundle) use ($method): void {
        $bundle['operations'][0]['method'] = $method;
    }));

    foreach ($listed as $method) {
        expect($read($method)->parameters($method, '/links/{link}'))->toHaveCount(1, $method);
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

    expect($read->parameters('GET', 'links/{link}'))->toBe([])
        ->and($read->problems())->toBe(['operations[0].path does not start with a slash.']);
});

it('keeps the first of two facts one producer states about one parameter', function () use ($bundle): void {
    $read = FactsBundle::read($bundle(static function (array &$bundle): void {
        $fact = $bundle['operations'][0]['facts'][0];
        $bundle['operations'][0]['facts'] = [
            [...$fact, 'description' => 'First.'],
            [...$fact, 'description' => 'Second.', 'layer' => 'attribute'],
            [...$fact, 'description' => 'Another producer.', 'producer' => 'inference'],
            [...$fact, 'description' => 'Another name.', 'name' => 'page'],
        ];
        $bundle['operations'][] = $bundle['operations'][0];
        $bundle['operations'][1]['facts'] = [$fact];
    }));
    $again = 'states a parameter its producer has already stated, so the first stands.';

    expect(array_column($read->parameters('GET', '/links/{link}'), 'description'))->toBe(['First.', 'Another producer.', 'Another name.'])
        ->and($read->problems())->toBe(["operations[0].facts[1] {$again}", "operations[1].facts[0] {$again}"]);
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
