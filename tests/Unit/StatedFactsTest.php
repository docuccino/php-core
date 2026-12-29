<?php

declare(strict_types=1);

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Facts\AuthorizationFact;
use Docuccino\Core\Facts\Fact;
use Docuccino\Core\Facts\FactReader;
use Docuccino\Core\Facts\OperationFact;
use Docuccino\Core\Facts\ParameterFact;
use Docuccino\Core\Facts\SecurityFact;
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
$said = static fn (string $description, Contribution $by, string $name = 'token'): ParameterFact => new ParameterFact('query', $name, 'string', true, $by, $description);

/** @param  list<Fact>  $facts */
$stated = static function (array $facts): OperationDraft {
    $operation = new OperationDraft;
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

it('gives back from the cache every fact that went in', function () use ($stated): void {
    $facts = [
        new ParameterFact('query', 'page', 'int', false, Contribution::integration('links', new Source('app/Links.php', 3, 'App\Links::show'), 1.0), 'The page.', ['One.'], 0, 0, 5),
        new ParameterFact('query', 'token', 'string', true, Contribution::attribute(specificity: 2)),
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

/**
 * A fact outlives what it was applied to in two ways: the draft drops that part, or the components it names
 * are renamed. Every kind says here which methods drop it, and whether it names a component.
 */
it('has every kind of fact answer for what takes it away and what renames it', function (): void {
    $kinds = [
        AuthorizationFact::KIND => ['removers' => [], 'namesComponents' => false],
        OperationFact::KIND => ['removers' => [], 'namesComponents' => false],
        ParameterFact::KIND => ['removers' => ['removeParameter'], 'namesComponents' => false],
        SecurityFact::KIND => ['removers' => [], 'namesComponents' => true],
    ];

    $found = [];
    foreach (phpSourcesIn(dirname(__DIR__, 2).'/src') as $path => $file) {
        $class = 'Docuccino\\Core\\'.str_replace(['/', '.php'], ['\\', ''], $path);
        if (str_starts_with($path, 'Facts/') && is_subclass_of($class, Fact::class)) {
            $found[] = $class::KIND;
        }
    }
    expect($found)->toBe(array_keys($kinds))
        // OperationFragment::withRenamedComponents() renames in these alone, so it has to change with the next that does.
        ->and(array_keys(array_filter($kinds, static fn (array $kind): bool => $kind['namesComponents'])))->toBe([SecurityFact::KIND]);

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
