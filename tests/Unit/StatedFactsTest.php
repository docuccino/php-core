<?php

declare(strict_types=1);

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Extensions\Validation\DeepObjectMembers;
use Docuccino\Core\Facts\AuthorizationFact;
use Docuccino\Core\Facts\BodyFact;
use Docuccino\Core\Facts\Fact;
use Docuccino\Core\Facts\FactReader;
use Docuccino\Core\Facts\OperationFact;
use Docuccino\Core\Facts\ParameterFact;
use Docuccino\Core\Facts\SecurityFact;
use Docuccino\Core\Facts\TypedFact;
use Docuccino\Core\Facts\ValueReader;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Pipeline\FragmentCache;
use Docuccino\Core\Pipeline\OperationFragment;
use Docuccino\Core\Provenance\Source;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/*
 * What an operation was told is kept beside what was written, so that the list alone gives the same operation
 * again: in whatever process, and whether it was built just now or read back from the cache.
 */
beforeEach(function (): void {
    $this->directory = temporaryDirectory('stated-facts');
    $this->cache = fn (): FragmentCache => new FragmentCache(true, $this->directory, 'tool', '1.0.0', 'v1');
});

afterEach(fn () => removeTemporaryDirectory($this->directory));

/** A query parameter, told apart by its description. */
$said = static fn (string $description, Contribution $by, string $name = 'token'): ParameterFact => new ParameterFact('query', $name, ['type' => 'string'], true, $by, $description);

/** @param  list<Fact>  $facts */
$stated = static function (array $facts, string $filters = 'bracketed'): OperationDraft {
    $operation = OperationDraft::keepingFacts(new RepresentationPolicy(filterStyle: $filters));
    foreach ($facts as $fact) {
        $operation->state($fact);
    }

    return $operation;
};

it('publishes the first of two facts of one rank, and keeps both in the order they were stated', function (array $contributions, string $published) use ($said, $stated): void {
    $facts = [$said('First.', $contributions[0]), $said('Second.', $contributions[1])];
    $operation = $stated($facts);

    expect($operation->freeze()->parameters[0]->toArray()['description'])->toBe($published)
        ->and($operation->facts())->toBe($facts)
        ->and($stated($operation->facts())->freeze()->toArray())->toBe($operation->freeze()->toArray());
})->with([
    'equal in everything' => [[Contribution::integration('a'), Contribution::integration('b')], 'First.'],
    'equal, with one of them surer' => [[Contribution::integration('a', confidence: 0.1), Contribution::integration('b', confidence: 1.0)], 'First.'],
    'the second more specific' => [[Contribution::integration('a'), Contribution::integration('b', specificity: 1)], 'Second.'],
    'the second in a higher layer' => [[Contribution::integration('a', specificity: 9), Contribution::attribute()], 'Second.'],
]);

it('forgets what was stated about a parameter that is taken away, and nothing else', function () use ($said, $stated): void {
    $by = Contribution::integration('links');
    $kept = $said('Kept.', $by, 'page');
    $operation = $stated([$said('First.', $by), $kept, $said('Second.', Contribution::attribute())]);
    $operation->removeParameter('query', 'token');

    expect($operation->facts())->toBe([$kept])
        ->and($stated($operation->facts())->freeze()->toArray())->toBe($operation->freeze()->toArray());

    $again = $said('Again.', $by);
    $operation->state($again);
    expect($operation->facts())->toBe([$kept, $again]);
});

/** Whoever learns the last limit asks the parameter, since a build may keep no facts to ask. */
it('leaves a default the server does not check on its parameter, for as long as that is there', function () use ($stated): void {
    $size = static fn (mixed $default, bool $unchecked): ParameterFact => new ParameterFact('query', 'size', ['type' => 'integer'], false, Contribution::integration('pages'), default: $default, defaultUnchecked: $unchecked);
    $operation = $stated([$size(50, true), $size(20, false), $size('all', true), $size(10, true)]);

    expect($operation->parameter('query', 'size')->uncheckedDefaults())->toBe([50, 10]);

    $operation->removeParameter('query', 'size');
    expect($operation->parameter('query', 'size')->uncheckedDefaults())->toBe([]);
});

/** Most builds write no bundle, and are not to pay for one. */
it('writes the same where nobody asked for the facts, and says it kept none', function () use ($said, $stated): void {
    $facts = [$said('First.', Contribution::integration('links')), $said('Page.', Contribution::attribute(), 'page')];
    $operation = new OperationDraft;
    foreach ($facts as $fact) {
        $operation->state($fact);
    }
    $operation->removeParameter('query', 'token');
    $kept = $stated($facts);
    $kept->removeParameter('query', 'token');

    expect($operation->freeze()->toArray())->toBe($kept->freeze()->toArray())
        ->and($operation->facts())->toBeNull()
        ->and($operation->factData())->toBeNull();
});

/** None stated and none kept are two answers, and a bundle may only be written from the first. */
it('tells no facts from facts nobody kept, out of the cache and renamed too', function (?array $facts): void {
    ($this->cache)()->put('key', new OperationFragment('/a', 'get', (new OperationDraft)->freeze(), 'GET /a', facts: $facts), []);
    $read = ($this->cache)()->get('key');

    expect($read?->facts)->toBe($facts)
        ->and($read->withOperation($read->operation)->facts)->toBe($facts)
        ->and($read->withRenamedComponents([], [], ['oauth' => 'oauth_2'])->facts)->toBe($facts)
        ->and(array_key_exists('facts', $read->toArray()))->toBe($facts !== null);
})->with(['none stated' => [[]], 'none kept' => [null]]);

it('gives back from the cache every fact that went in', function () use ($stated): void {
    $facts = [
        new ParameterFact('query', 'page', ['type' => 'integer', 'minimum' => 0, 'maximum' => 5], false, Contribution::integration('links', new Source('app/Links.php', 3, 'App\Links::show'), 1.0), 'The page.', ['One.'], 0),
        new ParameterFact('query', 'token', ['type' => 'string'], true, Contribution::attribute(specificity: 2)),
    ];
    $operation = $stated($facts);
    ($this->cache)()->put('key', new OperationFragment('/a', 'get', $operation->freeze(), 'GET /a', facts: $operation->factData()), []);
    $read = ($this->cache)()->get('key');

    // Exactly, so a confidence of 1.0 has not become a 1.
    expect($read?->facts)->toBe([$facts[0]->toArray(), $facts[1]->toArray()])
        ->and($read->withOperation($read->operation)->facts)->toBe($read->facts)
        ->and($read->withRenamedComponents(['A' => 'B'], [])->facts)->toBe($read->facts);

    $reader = new ValueReader;
    $again = $stated(array_map(static fn (array $fact): Fact => FactReader::read($fact, 'fact', $reader) ?? throw new LogicException, $read->facts));
    expect($again->freeze()->toArray())->toBe($operation->freeze()->toArray());
});

/** The entry is this build's own, so what a bundle would be refused for is no reason to build the route again. */
it('keeps facts no bundle could carry', function (): void {
    $facts = [['fact' => 'cookie.jar', 'name' => "a\nb", 'values' => [null, 1, 1.0, '', ['a' => [null]]]], ['fact' => 'parameter', 'description' => 1]];
    ($this->cache)()->put('key', new OperationFragment('/a', 'get', (new OperationDraft)->freeze(), 'GET /a', facts: $facts), []);

    expect(($this->cache)()->get('key')?->facts)->toBe($facts);
});

it('renames a scheme in the facts wherever it renames it in the operation', function () use ($stated): void {
    $by = Contribution::integration('links');
    $operation = $stated([
        new SecurityFact([['oauth' => ['read'], 'key' => []], []], $by),
        new SecurityFact([['oauth' => []]], Contribution::attribute()),
        new OperationFact($by, summary: 'oauth'),
    ]);
    $built = new OperationFragment('/a', 'get', $operation->freeze(), 'GET /a', facts: $operation->factData());
    ($this->cache)()->put('key', $built, []);

    // What was read back is not quite what was built: `{}` is an object in both, and `{"key": []}` is not.
    foreach ([$built, ($this->cache)()->get('key')] as $fragment) {
        $renamed = $fragment?->withRenamedComponents([], [], ['oauth' => 'oauth_2']);

        expect($renamed?->operation->security)->toBe([['oauth_2' => []]])
            ->and(json_encode(array_column($renamed->facts, 'anyOf')))->toBe('[[{"oauth_2":["read"],"key":[]},{}],[{"oauth_2":[]}]]')
            ->and($renamed->facts[2])->toBe($fragment->facts[2]);
    }
});

it('forgets what was stated about the members of a parameter that is taken away', function () use ($said, $stated): void {
    $by = Contribution::integration('links');
    $filter = new ParameterFact('query', 'filter', ['type' => 'object', 'additionalProperties' => ['type' => 'string']], false, $by, bracketed: true);
    // Stated before there was a `filter` to be a member of, so it has a parameter of its own.
    $own = $said('Own.', Contribution::attribute(), 'filter[own]');
    $header = new ParameterFact('header', 'filter', ['type' => 'string'], false, $by);
    $operation = $stated([$own, $filter, $said('Status.', Contribution::attribute(), 'filter[status]'), $header, $said('Other.', $by, 'filters')]);
    expect($operation->parameterKeys())->toBe(['header:filter', 'query:filter', 'query:filter[own]', 'query:filters']);

    $operation->removeParameter('query', 'filter');

    expect(array_column($operation->facts(), 'name'))->toBe(['filter[own]', 'filter', 'filters'])
        ->and($stated($operation->facts())->freeze()->toArray())->toBe($operation->freeze()->toArray());
});

it('forgets what was stated about one key, or about all of them with the object', function (string $filters, string $removed, array $left) use ($stated): void {
    $by = Contribution::integration('links');
    $text = ['type' => 'string'];
    $operation = $stated([
        new ParameterFact('query', 'filter', null, false, $by, group: true),
        new ParameterFact('query', 'status', $text, false, $by, memberOf: 'filter'),
        new ParameterFact('query', 'a]b', $text, false, $by, memberOf: 'filter'),
        new ParameterFact('query', '_', $text, false, $by, memberOf: 'fields', keyOptional: true),
        new ParameterFact('query', 'status', $text, false, $by),
    ], $filters);
    $operation->removeParameter('query', $removed);
    (new DeepObjectMembers($operation))->remove($removed);

    expect(array_map(static fn (ParameterFact $fact): string => ltrim($fact->memberOf.'/'.$fact->name, '/'), $operation->facts()))->toBe($left)
        ->and($stated($operation->facts(), $filters)->freeze()->toArray())->toBe($operation->freeze()->toArray());
})->with([
    'one key in an object' => ['deepObject', 'filter[status]', ['filter', 'filter/a]b', 'fields/_', 'status']],
    'the object' => ['deepObject', 'filter', ['fields/_', 'status']],
    'a parameter of the same name' => ['deepObject', 'status', ['filter', 'filter/status', 'filter/a]b', 'fields/_']],
    'one key that is a parameter' => ['bracketed', 'filter[status]', ['filter', 'filter/a]b', 'fields/_', 'status']],
    'one whose key is left out' => ['bracketed', 'fields', ['filter', 'filter/status', 'filter/a]b', 'status']],
]);

it('says which names are a member of a parameter, and makes none by asking', function (): void {
    $operation = new OperationDraft;
    $operation->parameter('query', 'filter')->set('style', 'deepObject', Contribution::integration('links'));
    $operation->parameter('query', 'page')->setRequired(true, Contribution::integration('links'));
    $before = $operation->freeze()->toArray();

    $members = array_filter(['filter[status]', 'filter[a][b]', 'filter', 'filters[a]', 'page[size]', 'other[a]'], $operation->hasMember(...));

    expect($members)->toBe(['filter[status]', 'filter[a][b]'])
        ->and($operation->freeze()->toArray())->toBe($before);
});

/**
 * A fact outlives what it was applied to in two ways: the draft drops that part, or the components it names
 * are renamed. Every kind says here which methods drop it, and gives one of itself that names a component.
 */
it('has every kind of fact answer for what takes it away and what renames it', function (): void {
    $by = Contribution::integration('links');
    $a = ['$ref' => '#/components/schemas/A'];
    $kinds = [
        AuthorizationFact::KIND => ['removers' => [], 'naming' => []],
        BodyFact::KIND => ['removers' => [], 'naming' => [new BodyFact($a, ['application/json'], true, $by), new BodyFact(['type' => 'object', 'properties' => ['a' => $a]], ['application/json'], true, $by)]],
        OperationFact::KIND => ['removers' => [], 'naming' => []],
        ParameterFact::KIND => ['removers' => ['removeParameter'], 'naming' => array_map(static fn (array $schema): Fact => new ParameterFact('query', 'token', $schema, null, $by), [
            $a, ['type' => 'array', 'items' => $a], ['type' => 'object', 'additionalProperties' => ['anyOf' => [['type' => 'null'], $a]]], ['type' => 'object', 'not' => $a],
        ])],
        SecurityFact::KIND => ['removers' => [], 'naming' => [new SecurityFact([['A' => []]], $by)]],
    ];

    $found = [];
    foreach (phpSourcesIn(dirname(__DIR__, 2).'/src') as $path => $file) {
        $class = 'Docuccino\\Core\\'.str_replace(['/', '.php'], ['\\', ''], $path);
        if (str_starts_with($path, 'Facts/') && is_subclass_of($class, Fact::class) && class_exists($class)) {
            $found[] = $class::KIND;
            // One that states a type names components, so it owes an example.
            expect($kinds[$class::KIND]['naming'] !== [])->toBe(is_subclass_of($class, TypedFact::class) || $class === SecurityFact::class);
        }
    }
    expect($found)->toBe(array_keys($kinds));

    foreach (array_merge(...array_column($kinds, 'naming')) as $fact) {
        $data = $fact->toArray();
        ($this->cache)()->put('key', new OperationFragment('/a', 'get', (new OperationDraft)->freeze(), 'GET /a', facts: [$data]), []);
        $renamed = ($this->cache)()->get('key')?->withRenamedComponents(['A' => 'B'], [], ['A' => 'B'])->facts;

        expect(json_encode($data))->toMatch('#"A"|/A"#')
            ->and(json_encode($renamed))->toBe(preg_replace('#(["/])A"#', '$1B"', (string) json_encode([$data])));
    }

    // Whatever unsets part of a draft takes something away, whatever it is called.
    $finder = new NodeFinder;
    $drops = [];
    $draft = (new ParserFactory)->createForHostVersion()->parse((string) file_get_contents(dirname(__DIR__, 2).'/src/Draft/OperationDraft.php')) ?? [];
    foreach ($finder->findInstanceOf($draft, Node\Stmt\ClassMethod::class) as $method) {
        $ofThis = static fn (Node $node): bool => $node instanceof Node\Expr\PropertyFetch && $node->var instanceof Node\Expr\Variable && $node->var->name === 'this';
        if ($finder->findFirst($finder->findInstanceOf($method->stmts ?? [], Node\Stmt\Unset_::class), $ofThis) !== null) {
            $drops[$method->name->toString()] = $finder->findFirst($method->stmts ?? [], static fn (Node $node): bool => $ofThis($node) && $node->name instanceof Node\Identifier && $node->name->toString() === 'facts') !== null;
        }
    }

    expect($drops)->toBe([
        'removeParameter' => true,
        'removeResponse' => false,
        'supersedeStatusRange' => false,
        'supersedeUnreadStatus' => false,
    ])->and(array_keys(array_filter($drops)))->toBe(array_values(array_unique(array_merge(...array_column($kinds, 'removers')))));
});
