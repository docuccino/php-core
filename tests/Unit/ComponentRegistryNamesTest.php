<?php

declare(strict_types=1);

use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Identity\IdentityGenerator;

/*
 * Names and ids of bodies with no identity, against every order their registrations can come in. A caller spells a
 * `$ref` with the slot it was handed, so each registration here is written out from the slots the others got.
 */
beforeEach(function (): void {
    /**
     * Every bucket's published names and ids, by the key each registration goes under here.
     *
     * @param  array<string, Closure(ComponentRegistry): string>  $registrations
     */
    $this->publish = static function (array $registrations): array {
        $components = new ComponentRegistry;
        $published = [];
        foreach ($registrations as $key => $register) {
            $published[$key] = $register($components);
        }
        $schemas = $components->schemaRenames();
        $responses = $components->responseRenames();
        $ids = $components->schemaNodeIds(new IdentityGenerator);
        foreach ($published as $key => $slot) {
            $published[$key] = str_starts_with($key, 'response') ? $responses[$slot] ?? $slot : [$schemas[$slot] ?? $slot, $ids[$slot]];
        }
        ksort($published);

        return $published;
    };
    $this->ref = static fn (string $slot): array => ['$ref' => '#/components/schemas/'.$slot];
    $this->post = static fn (ComponentRegistry $components, string $class): string => $components->registerSchema('Post', ['title' => $class], $class);
    /** Each order, as the registrations in it. */
    $this->orders = static function (array $registrations): array {
        $orders = [];
        foreach (array_keys($registrations) as $first) {
            $rest = array_diff_key($registrations, [$first => true]);
            array_push($orders, [$first => $registrations[$first], ...$rest], [$first => $registrations[$first], ...array_reverse($rest)]);
        }

        return $orders;
    };
});

it('names bodies that hold different classes of one name apart, in any order', function (): void {
    $holding = fn (string $class): Closure => fn (ComponentRegistry $c): string => $c->registerSchema('Thing', ['items' => ($this->ref)(($this->post)($c, $class))]);
    $orders = ($this->orders)(['a' => $holding('A\Post'), 'b' => $holding('B\Post'), 'c' => $holding('C\Post')]);
    $published = ($this->publish)($orders[0]);

    expect(array_unique(array_column($published, 0)))->toHaveCount(3)
        ->and(array_unique(array_column($published, 1)))->toHaveCount(3);
    foreach ($orders as $order) {
        expect(($this->publish)($order))->toBe($published);
    }
});

it('names bodies apart by a class that only a body inside them holds, in any order', function (): void {
    $holding = fn (string $class): Closure => function (ComponentRegistry $c) use ($class): string {
        $inner = $c->registerSchema('Inner', ['items' => ($this->ref)(($this->post)($c, $class))]);

        return $c->registerSchema('Outer', ['items' => ($this->ref)($inner)]);
    };
    $orders = ($this->orders)(['a' => $holding('A\Post'), 'b' => $holding('B\Post')]);
    $published = ($this->publish)($orders[0]);

    expect($published['a'][0])->not->toBe($published['b'][0])->and($published['a'][1])->not->toBe($published['b'][1])
        ->and(($this->publish)($orders[2]))->toBe($published);
});

it('names shared responses that hold different classes of one name apart, in any order', function (): void {
    $holding = fn (string $class): Closure => fn (ComponentRegistry $c): string => $c->registerResponse('Shared', ['content' => ['application/json' => ['schema' => ($this->ref)(($this->post)($c, $class))]]]);
    $nested = fn (string $class): Closure => fn (ComponentRegistry $c): string => $c->registerResponse('Outer', ['$ref' => '#/components/responses/'.$holding($class)($c)]);
    $orders = ($this->orders)(['response a' => $holding('A\Post'), 'response b' => $holding('B\Post'), 'response outer a' => $nested('A\Post'), 'response outer b' => $nested('B\Post')]);
    $published = ($this->publish)($orders[0]);

    expect(array_unique($published))->toHaveCount(4);
    foreach ($orders as $order) {
        expect(($this->publish)($order))->toBe($published);
    }
});

it('names a body the same whichever slot the one class in it had', function (): void {
    $registrations = [
        'thing' => fn (ComponentRegistry $c): string => $c->registerSchema('Thing', ['items' => ($this->ref)(($this->post)($c, 'A\Post'))]),
        'rival' => fn (ComponentRegistry $c): string => $c->registerSchema('Thing', ['type' => 'string']),
    ];
    $alone = ($this->publish)($registrations);
    $other = ['other' => fn (ComponentRegistry $c): string => ($this->post)($c, 'B\Post')];

    expect(array_diff_key(($this->publish)([...$other, ...$registrations]), $other))->toBe($alone)
        ->and(array_diff_key(($this->publish)([...$registrations, ...$other]), $other))->toBe($alone);
});

it('names bodies apart that lead back to a class holding them, in any order', function (): void {
    $node = fn (string $class): Closure => function (ComponentRegistry $c) use ($class): string {
        $slot = $c->reserveSchemaName('Node', $class);
        $wrap = $c->registerSchema('Wrap', ['anyOf' => [($this->ref)($slot), ['type' => 'null']]]);
        $c->registerSchema('Node', ['properties' => ['next' => ($this->ref)($wrap)]], $class);

        return $wrap;
    };
    $published = ($this->publish)(['a' => $node('A\Node'), 'b' => $node('B\Node')]);

    expect($published['a'])->not->toBe($published['b'])
        ->and(($this->publish)(['b' => $node('B\Node'), 'a' => $node('A\Node')]))->toBe($published);
});

/** Nothing the product writes refers to itself without a class; an extension that writes the `$ref` out can. */
it('settles bodies that lead back to themselves without a class', function (): void {
    $list = fn (string $name, string $class): Closure => function (ComponentRegistry $c) use ($name, $class): string {
        $slot = $c->registerSchema('List', ['title' => $name]);
        $c->replaceSchema($slot, ['items' => ($this->ref)(($this->post)($c, $class)), 'prefixItems' => [($this->ref)($slot)]], null);

        return $slot;
    };
    $published = ($this->publish)(['a' => $list('a', 'A\Post'), 'b' => $list('b', 'B\Post')]);

    expect($published['a'])->not->toBe($published['b'])
        ->and(($this->publish)(['b' => $list('b', 'B\Post'), 'a' => $list('a', 'A\Post')]))->toBe($published);
});

it('keeps the plain name of a body nothing contests, whatever it refers to', function (): void {
    $components = new ComponentRegistry;
    ($this->post)($components, 'A\Post');
    $components->registerSchema('Thing', ['items' => ($this->ref)(($this->post)($components, 'B\Post'))]);

    expect($components->schemaRenames())->not->toHaveKey('Thing')
        ->and(ComponentNames::referenced($components->schemas()['Thing']))->toBe(['Post_2']);
});

/** Two ways down at each of 30 levels: a walk that took each way would never come back. */
it('settles bodies that lead to one component many ways', function (bool $cycle): void {
    $top = fn (string $class): Closure => function (ComponentRegistry $c) use ($class, $cycle): string {
        $level = [($this->post)($c, $class)];
        if ($cycle) {
            $slot = $c->registerSchema('List', ['title' => $class]);
            $c->replaceSchema($slot, ['items' => ($this->ref)($slot), 'not' => ($this->ref)($level[0])], null);
            $level = [$slot];
        }
        for ($n = 0; $n < 30; $n++) {
            $body = ['anyOf' => array_map($this->ref, $level)];
            $level = [$c->registerSchema('A'.$n, $body), $c->registerSchema('B'.$n, $body)];
        }

        return $c->registerSchema('Top', ['anyOf' => array_map($this->ref, $level)]);
    };
    $published = ($this->publish)(['a' => $top('A\Post'), 'b' => $top('B\Post')]);

    expect($published['a'])->not->toBe($published['b'])
        ->and(($this->publish)(['b' => $top('B\Post'), 'a' => $top('A\Post')]))->toBe($published);
})->with(['down to a class' => [false], 'down to a body that refers to itself' => [true]]);

/** Alike but for where the innermost leads back to: the middle one, or the outer one. */
it('names bodies apart that lead back to different places', function (): void {
    $chain = fn (string $title, int $to): Closure => function (ComponentRegistry $c) use ($title, $to): string {
        $slots = array_map(static fn (int $n): string => $c->registerSchema('Same', ['title' => $title.$n]), [0, 1, 2]);
        foreach ([$slots[1], $slots[2], $slots[$to]] as $i => $next) {
            $c->replaceSchema($slots[$i], ['items' => ($this->ref)($next)], null);
        }

        return $slots[0];
    };
    $published = ($this->publish)(['a' => $chain('a', 0), 'b' => $chain('b', 1)]);

    expect($published['a'])->not->toBe($published['b'])
        ->and(($this->publish)(['b' => $chain('b', 1), 'a' => $chain('a', 0)]))->toBe($published);
});

/** `Top` leads into the cycle of `Loop` and `Back`: what walking it leaves behind may not change how those two are spelled. */
it('names the bodies of a cycle alike whichever was walked first', function (): void {
    $publish = function (array $order): array {
        $components = new ComponentRegistry;
        $slots = [];
        foreach (['A\Post', 'B\Post'] as $class) {
            foreach ($order as $name) {
                $slots[$class][$name] = $components->registerSchema($name, ['title' => $class]);
            }
            $components->replaceSchema($slots[$class]['Top'], ['not' => ($this->ref)($slots[$class]['Loop'])], null);
            $components->replaceSchema($slots[$class]['Loop'], ['items' => ($this->ref)($slots[$class]['Back'])], null);
            $components->replaceSchema($slots[$class]['Back'], ['items' => ($this->ref)($slots[$class]['Loop']), 'not' => ($this->ref)(($this->post)($components, $class))], null);
        }
        $renames = $components->schemaRenames();

        return array_map(static fn (array $of): array => [$renames[$of['Top']], $renames[$of['Loop']], $renames[$of['Back']]], $slots);
    };
    $published = $publish(['Top', 'Loop', 'Back']);

    expect(array_unique(array_merge(...array_values($published))))->toHaveCount(6)
        ->and($publish(['Back', 'Loop', 'Top']))->toBe($published);
});

it('names bodies apart that differ only several references away', function (Closure $end): void {
    $chain = fn (int $which): Closure => function (ComponentRegistry $c) use ($end, $which): string {
        $slot = $end($c, $which);
        foreach (['Fourth', 'Third', 'Second', 'First'] as $name) {
            $slot = $c->registerSchema($name, ['items' => ($this->ref)($slot)]);
        }

        return $slot;
    };
    $published = ($this->publish)(['a' => $chain(0), 'b' => $chain(1)]);

    expect($published['a'][0])->not->toBe($published['b'][0])->and($published['a'][1])->not->toBe($published['b'][1])
        ->and(($this->publish)(['b' => $chain(1), 'a' => $chain(0)]))->toBe($published);
})->with([
    'in a class' => [fn (ComponentRegistry $c, int $which): string => $c->registerSchema('Post', ['type' => 'string'], ['A\Post', 'B\Post'][$which])],
    'in a body' => [fn (ComponentRegistry $c, int $which): string => $c->registerSchema('Leaf', ['const' => $which])],
    'in the name a body asks for' => [fn (ComponentRegistry $c, int $which): string => $c->registerSchema(['Leaf', 'Seed'][$which], ['type' => 'string'])],
]);

/** To a reader who only follows them, one that refers to itself and two that refer to each other never end alike. */
it('names a body that refers to itself apart from two that refer to each other', function (): void {
    $self = function (ComponentRegistry $c): string {
        $slot = $c->registerSchema('Loop', ['title' => 'self']);
        $c->replaceSchema($slot, ['items' => ($this->ref)($slot)], null);

        return $slot;
    };
    $pair = function (ComponentRegistry $c): string {
        $slots = [$c->registerSchema('Loop', ['title' => 'one']), $c->registerSchema('Loop', ['title' => 'two'])];
        $c->replaceSchema($slots[0], ['items' => ($this->ref)($slots[1])], null);
        $c->replaceSchema($slots[1], ['items' => ($this->ref)($slots[0])], null);

        return $slots[0];
    };
    $published = ($this->publish)(['self' => $self, 'pair' => $pair]);

    expect($published['self'][1])->not->toBe($published['pair'][1])
        ->and(($this->publish)(['pair' => $pair, 'self' => $self])['self'])->toBe($published['self']);
});

/** The hashes in a cycle never settle, so when they are read has to be the body's own affair. */
it('names tied bodies alike beside others that reach further', function (): void {
    $loop = fn (string $class): Closure => function (ComponentRegistry $c) use ($class): string {
        $slot = $c->registerSchema('Loop', ['title' => $class]);
        $c->replaceSchema($slot, ['items' => ($this->ref)($slot), 'not' => ($this->ref)(($this->post)($c, $class))], null);

        return $slot;
    };
    $chain = fn (string $class): Closure => function (ComponentRegistry $c) use ($class): string {
        $slot = ($this->post)($c, $class);
        foreach (['Third', 'Second', 'First'] as $name) {
            $slot = $c->registerSchema($name, ['items' => ($this->ref)($slot)]);
        }

        return $slot;
    };
    $tied = ['a' => $loop('A\Post'), 'b' => $loop('B\Post')];
    $others = ['c' => $chain('A\Post'), 'd' => $chain('B\Post')];

    expect(array_diff_key(($this->publish)([...$others, ...$tied]), $others))->toBe(($this->publish)($tied));
});
