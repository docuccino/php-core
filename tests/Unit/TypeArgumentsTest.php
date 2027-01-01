<?php

declare(strict_types=1);

use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Facts\FactsBundle;
use Docuccino\Core\Identity\IdentityGenerator;

/*
 * An instance of a generic type shares its identity with every other, so its arguments are what tells it apart: in its
 * id by what they change of the JSON, and in its name by how they read.
 */

/** Two types of one name and one of another, and whatever instances a case is about. */
$types = static fn (array $more): array => [
    'a/Post' => ['identity' => 'go:a/Post', 'name' => 'Post', 'namespace' => ['Acme', 'Blog'], 'fields' => []],
    'b/Post' => ['identity' => 'go:b/Post', 'name' => 'Post', 'namespace' => ['Acme', 'Shop'], 'fields' => []],
    'User' => ['identity' => 'go:User', 'name' => 'User', 'namespace' => ['Acme'], 'fields' => []],
    ...$more,
];
$ref = static fn (string $key): array => ['kind' => 'ref', 'type' => $key];
$page = static fn (array $arguments, array $more = []): array => ['identity' => 'go:Page', 'name' => 'Page', 'namespace' => ['Lib', 'Paging'], 'arguments' => $arguments, 'fields' => [], ...$more];

/** Published name => node id, and what could not be read. */
$published = static function (array $types): array {
    $bundle = FactsBundle::read((string) json_encode(['facts' => '0.1',  'adapter' => [], 'packages' => [], 'types' => $types, 'operations' => []], JSON_PRESERVE_ZERO_FRACTION));
    $components = new ComponentRegistry;
    $bundle->fileTypes($components);
    $ids = ComponentNames::rekey($components->schemaNodeIds(new IdentityGenerator), $components->schemaRenames());
    ksort($ids);

    return [$ids, $bundle->problems()];
};

it('hashes the arguments into the id, after the identity and the view', function () use ($types, $ref, $page, $published): void {
    $id = (new IdentityGenerator)->namedSchemaId(...);
    [$ids, $problems] = $published($types([
        'p' => $page([$ref('User')]),
        'q' => $page([$ref('User'), ['kind' => 'scalar', 'scalar' => 'string']], ['view' => 'request']),
        'r' => $page([$ref('p')]),
    ]));

    $user = '{"$ref":"'.str_replace('/', '\/', $id('go:User')).'"}';
    expect($problems)->toBe([])
        ->and($ids['UserPage'])->toBe($id('go:Page', [$user]))
        ->and($ids['UserStringPageRequest'])->toBe($id('go:Page#request', [$user, '{"type":"string"}']))
        ->and($ids['UserPagePage'])->toBe($id('go:Page', ['{"$ref":"'.$ids['UserPage'].'"}']));
});

it('names an instance by its arguments, then its type, then its view', function (array $arguments, string $name, array $more = []) use ($types, $page, $published): void {
    [$ids, $problems] = $published($types(['p' => $page($arguments, $more)]));

    expect($problems)->toBe([])->and($ids)->toHaveKey($name)->toHaveCount(4);
})->with(static function () use ($ref): iterable {
    $scalar = static fn (string $scalar): array => ['kind' => 'scalar', 'scalar' => $scalar];

    yield 'a type' => [[$ref('User')], 'UserPage'];
    yield 'two' => [[$ref('User'), $ref('a/Post')], 'UserPostPage'];
    yield 'a view' => [[$ref('User')], 'UserPageRequest', ['view' => 'request']];
    foreach (['string' => 'String', 'int' => 'Integer', 'float' => 'Number', 'bool' => 'Boolean'] as $sent => $word) {
        yield $sent => [[$scalar($sent)], $word.'Page'];
    }
    yield 'null' => [[['kind' => 'null']], 'NullPage'];
    yield 'a list' => [[['kind' => 'list', 'items' => $ref('User')]], 'UserListPage'];
    yield 'a map' => [[['kind' => 'map', 'key' => $scalar('string'), 'value' => $scalar('int')]], 'IntegerMapPage'];
    yield 'one of two' => [[['kind' => 'union', 'members' => [$ref('User'), $scalar('int')]]], 'IntegerOrUserPage'];
    yield 'text or null' => [[['kind' => 'union', 'members' => [$scalar('string'), ['kind' => 'null']]]], 'StringOrNullPage'];
    yield 'the same two the other way round' => [[['kind' => 'union', 'members' => [$scalar('int'), $ref('User')]]], 'IntegerOrUserPage'];
    yield 'null, which is always last' => [[['kind' => 'union', 'members' => [['kind' => 'null'], $ref('User'), $scalar('string')]]], 'StringOrUserOrNullPage'];
    yield 'both of two' => [[['kind' => 'intersection', 'members' => [$ref('User'), $ref('a/Post')]]], 'PostAndUserPage'];
    yield 'an object with no name' => [[['kind' => 'object', 'fields' => []]], 'ObjectPage'];
    yield 'a value' => [[['kind' => 'literal', 'value' => 'draft']], 'DraftPage'];
    yield 'a number' => [[['kind' => 'literal', 'value' => 16]], '16Page'];
    yield 'more than a name may hold' => [array_fill(0, 200, $ref('User')), 'Page'];
});

it('counts what changes the JSON or what is accepted, and nothing else', function (array $one, array $other, bool $alike, int $reported = 0) use ($types, $page, $published): void {
    // What is equal is one type, so it has one name whichever of the two is there alone.
    [$ids, $problems] = $published($types(['p' => $page([$one]), 'q' => $page([$other])]));
    [[$alone], [$other]] = [$published($types(['p' => $page([$one])])), $published($types(['p' => $page([$other])]))];

    expect($ids)->toHaveCount($alike ? 4 : 5)
        ->and($problems)->toHaveCount($reported)
        ->and($alone === $other)->toBe($alike);
})->with(static function () use ($ref): iterable {
    $text = ['kind' => 'scalar', 'scalar' => 'string'];
    $null = ['kind' => 'null'];
    $object = static fn (array ...$fields): array => ['kind' => 'object', 'fields' => array_map(static fn (array $field): array => $field + ['name' => 'a', 'type' => $text, 'presence' => 'required'], $fields)];
    $values = static fn (array $values, array $more = []): array => ['constraints' => [['is' => 'oneOf', 'values' => $values, 'closed' => true, ...$more]]];
    $limit = static fn (int $value): array => ['constraints' => [['is' => 'maxLength', 'value' => $value]]];
    $union = static fn (array ...$members): array => ['kind' => 'union', 'members' => $members];

    foreach ([
        'its description' => [['description' => 'One.'], []],
        'its examples' => [['examples' => ['a']], []],
        'its default' => [['default' => 'a'], []],
        'whether it is deprecated' => [['deprecated' => true], []],
        'where it is written' => [['source' => ['file' => 'a.go']], []],
        'a note' => [['constraints' => [['is' => 'note', 'note' => 'One.']]], []],
        'a note on each in a list' => [['type' => ['kind' => 'list', 'items' => $text, 'itemConstraints' => [['is' => 'note', 'note' => 'One.']]]], ['type' => ['kind' => 'list', 'items' => $text]]],
        'a blank that is null' => [['nullable' => true, 'blankAsNull' => true], ['nullable' => true]],
        'the names of its values' => [$values(['a', 'b'], ['names' => ['A', 'B']]), $values(['a', 'b'])],
        'the order of its values' => [$values(['a', 'b']), $values(['b', 'a'])],
        'the spelling of null' => [['nullable' => true], ['type' => $union($text, $null)]],
    ] as $case => [$one, $other]) {
        yield "not {$case}" => [$object($one), $object($other), true];
    }
    // These are reported, and only say less of the field than it takes.
    foreach ([
        'a second example' => ['examples' => ['a', 'b']],
        'a default it refuses' => ['default' => 1],
        'some of its values' => ['constraints' => [['is' => 'oneOf', 'values' => ['a'], 'closed' => false]]],
    ] as $case => $said) {
        yield "not {$case}" => [$object($said), $object([]), true, 1];
    }
    yield 'not the order of fields' => [$object(['name' => 'a'], ['name' => 'b']), $object(['name' => 'b'], ['name' => 'a']), true];
    yield 'not the order of a union' => [$union($text, $null, $ref('User')), $union($ref('User'), $null, $text), true];
    yield 'not a union in a union' => [$union($ref('User'), $union($text, $null)), $union($ref('User'), $text, $null), true];
    yield 'not a union of one' => [$union($text), $text, true];
    yield 'not one twice' => [$union($text, $text, $null), $union($text, $null), true];
    yield 'not the order of both' => [['kind' => 'intersection', 'members' => [$ref('User'), $ref('a/Post')]], ['kind' => 'intersection', 'members' => [$ref('a/Post'), $ref('User')]], true];
    yield 'not on which side null is' => [$union($text, $null), $union($null, $text), true];

    foreach ([
        'its name' => [['name' => 'b'], []],
        'its kind' => [['type' => ['kind' => 'scalar', 'scalar' => 'int']], []],
        'its format' => [['type' => [...$text, 'format' => 'uuid']], []],
        'whether it has to be sent' => [['presence' => 'optional'], []],
        'whether it may be null' => [['nullable' => true], []],
        'a limit' => [$limit(1), $limit(2)],
        'its values' => [$values(['a']), $values(['b'])],
        'whether null is one of its values' => [$values(['a']) + ['nullable' => true], $values(['a']) + ['type' => $union($text, $null)]],
    ] as $case => [$one, $other]) {
        yield $case => [$object($one), $object($other), false];
    }
    yield 'which of two types with one name' => [$ref('a/Post'), $ref('b/Post'), false];
    yield 'a value' => [['kind' => 'literal', 'value' => false], ['kind' => 'literal', 'value' => true], false];
    yield 'false or any yes or no' => [['kind' => 'literal', 'value' => false], ['kind' => 'scalar', 'scalar' => 'bool'], false];
    yield 'one or a list of them' => [$text, ['kind' => 'list', 'items' => $text], false];
    yield 'any of two or both' => [$union($ref('User'), $ref('a/Post')), ['kind' => 'intersection', 'members' => [$ref('User'), $ref('a/Post')]], false];
});

it('tells contested names apart by the namespaces of the arguments first', function (array $instances, array $names) use ($types, $published): void {
    $sent = $types($instances);
    [$ids, $problems] = $published($sent);

    expect($problems)->toBe([])
        ->and(array_values(array_filter(array_keys($ids), static fn (string $name): bool => str_contains($name, 'Page'))))->toBe($names)
        ->and($published(array_reverse($sent, true))[0])->toBe($ids);
})->with(static fn (): iterable => [
    'two arguments of one name' => [['p' => $page([$ref('a/Post')]), 'q' => $page([$ref('b/Post')])], ['BlogPostPage', 'ShopPostPage']],
    'inside a list' => [['p' => $page([['kind' => 'list', 'items' => $ref('a/Post')]]), 'q' => $page([['kind' => 'list', 'items' => $ref('b/Post')]])], ['BlogPostListPage', 'ShopPostListPage']],
    'one instance inside another' => [
        ['p' => $page([$ref('a/Post')]), 'q' => $page([$ref('b/Post')]), 'pp' => $page([$ref('p')]), 'qq' => $page([$ref('q')])],
        ['BlogPostPage', 'BlogPostPagePage', 'ShopPostPage', 'ShopPostPagePage'],
    ],
    'an instance of either of two generic types inside another' => [
        ['p' => $page([$ref('User')], ['name' => 'Row']), 'q' => $page([$ref('User')], ['name' => 'Row', 'identity' => 'go:Other', 'namespace' => ['Other']]), 'pp' => $page([$ref('p')]), 'qq' => $page([$ref('q')])],
        ['OtherAcmeUserRowPage', 'PagingAcmeUserRowPage'],
    ],
    // Their arguments say the same, so only the types themselves can tell them apart.
    'two generic types of one name' => [['p' => $page([$ref('User')]), 'q' => $page([$ref('User')], ['identity' => 'go:Other', 'namespace' => ['Other']])], ['OtherUserPage', 'PagingUserPage']],
    'one that nobody else asks for' => [['p' => $page([$ref('a/Post')]), 'q' => $page([$ref('User')])], ['PostPage', 'UserPage']],
]);

it('takes two that say the same for one, whichever refers to it', function () use ($types, $ref, $page): void {
    $holds = static fn (string $key): array => ['identity' => 'go:Of'.$key, 'name' => 'Of'.$key, 'namespace' => ['Acme'], 'fields' => [['name' => 'page', 'type' => $ref($key), 'presence' => 'required']]];
    $row = static fn (string $about, array $members): array => ['fields' => [['name' => 'row', 'type' => ['kind' => 'union', 'members' => $members], 'presence' => 'required', 'description' => $about]]];
    $sent = $types([
        'p' => $page([['kind' => 'union', 'members' => [$ref('User'), $ref('a/Post')]]], $row('One.', [$ref('User'), $ref('a/Post')])),
        'q' => $page([['kind' => 'union', 'members' => [$ref('a/Post'), $ref('User')]]], $row('Another.', [$ref('a/Post'), $ref('User')])),
        'Op' => $holds('p'), 'Oq' => $holds('q'),
    ]);
    $filed = static function (array $types): array {
        $bundle = FactsBundle::read((string) json_encode(['facts' => '0.1',  'adapter' => [], 'packages' => [], 'types' => $types, 'operations' => []]));
        $slots = $bundle->fileTypes($components = new ComponentRegistry);

        return [$bundle->problems(), $slots['p'] === $slots['q'], $components->schemas()[$slots['p']]['properties']['row']['description'], $components->schemas()[$slots['Oq']]['properties']['page'] === ['$ref' => '#/components/schemas/'.$slots['p']]];
    };

    // The first by key stands, and not the first that was sent.
    expect($filed($sent))->toBe([[], true, 'One.', true])->and($filed(array_reverse($sent, true)))->toBe($filed($sent));
});

it('takes two for one whatever order their fields and limits came in', function () use ($types, $ref, $page, $published): void {
    $text = ['kind' => 'scalar', 'scalar' => 'string'];
    $a = ['name' => 'a', 'type' => $text, 'presence' => 'optional', 'constraints' => [['is' => 'minLength', 'value' => 1], ['is' => 'maxLength', 'value' => 9]]];
    $b = ['name' => 'b', 'type' => $text, 'presence' => 'optional'];
    $other = [...$a, 'constraints' => array_reverse($a['constraints'])];

    expect($published($types(['p' => $page([$ref('User')], ['fields' => [$a, $b]]), 'q' => $page([$ref('User')], ['fields' => [$b, $a]])]))[1])->toBe([])
        ->and($published($types(['p' => $page([$ref('User')], ['fields' => [$a]]), 'q' => $page([$ref('User')], ['fields' => [$other]])]))[1])->toBe([]);
});

it('names an instance after the first by key of the types that have the id of its argument', function () use ($types, $ref, $page, $published): void {
    $person = ['identity' => 'go:User', 'name' => 'Person', 'namespace' => ['Acme'], 'fields' => []];

    expect($published($types(['Z' => $person, 'p' => $page([$ref('Z')])]))[0])->toHaveKey('UserPage')->not->toHaveKey('PersonPage');
});

it('takes two that refer to two of one id for one, with an instance beside them or not', function (bool $isBeside) use ($types, $ref, $page, $published): void {
    $of = static fn (string $name, ?string $key = null): array => ['identity' => 'go:'.$name, 'name' => $name, 'namespace' => ['Acme'], 'fields' => $key === null ? [] : [['name' => 'a', 'type' => $ref($key), 'presence' => 'required']]];
    [$ids, $problems] = $published($types(['A1' => $of('A'), 'A2' => $of('A'), 'B1' => $of('B', 'A1'), 'B2' => $of('B', 'A2'), 'C' => $of('C', 'B2'), ...($isBeside ? ['p' => $page([$ref('User')])] : [])]));

    expect($problems)->toBe([])->and($ids)->toHaveKeys(['A', 'B', 'C'])->toHaveCount($isBeside ? 7 : 6);
})->with(['alone' => false, 'beside one' => true]);

it('reports the name that one of two for one type does not get', function () use ($types, $published): void {
    $user = static fn (string $component): array => ['identity' => 'go:Account', 'name' => 'Account', 'namespace' => ['Acme'], 'component' => $component, 'fields' => []];
    [$ids, $problems] = $published($types(['x' => $user('Member'), 'y' => $user('Owner'), 'z' => $user('Member')]));

    expect($ids)->toHaveKey('Member')->toHaveCount(4)
        ->and($problems)->toBe(['types.y asks for the name `Owner`, and is one type with types.x, which has the name `Member`.']);
});

it('leaves out an instance with an argument that is only read in part', function (array $argument, string $problem) use ($types, $page, $published): void {
    [$ids, $problems] = $published($types(['p' => $page([$argument])]));

    expect($ids)->toHaveCount(3)->and($problems)->toBe(["types.p.arguments[0]{$problem}."]);
})->with([
    'a member nobody reads' => [['kind' => 'scalar', 'scalar' => 'string', 'nullable' => true], ' has a `nullable`, which is not read'],
    'a limit nobody knows' => [['kind' => 'list', 'items' => ['kind' => 'scalar', 'scalar' => 'string'], 'itemConstraints' => [['is' => 'prime']]], '.itemConstraints[0] is not a constraint this reads'],
]);

it('leaves out an instance that has the arguments of another and says something else', function () use ($types, $ref, $page, $published): void {
    $field = ['name' => 'a', 'type' => ['kind' => 'null'], 'presence' => 'required'];
    [, $problems] = $published($types(['p' => $page([$ref('User')]), 'q' => $page([$ref('User')], ['fields' => [$field]])]));

    expect($problems)->toBe(['types.q has the identity, arguments and view of types.p, which stands.']);
});

it('takes the name of an instance from its arguments alone', function () use ($types, $ref, $page, $published): void {
    expect($published($types(['p' => $page([$ref('User')], ['component' => 'Users'])])))
        ->toBe([$published($types(['p' => $page([$ref('User')])]))[0], ['types.p.component is not read beside `arguments`, which make the name.']]);
});

it('reads a type with an empty list of arguments as one that is not generic', function () use ($types, $page, $published): void {
    [$ids, $problems] = $published($types(['p' => $page([])]));

    expect($ids['Page'])->toBe((new IdentityGenerator)->namedSchemaId('go:Page'))
        ->and($problems)->toBe(['types.p.arguments is empty, so the type is read as one that has none.']);
});

/** Each doubles the name of the one before it, so without a limit thirty would not fit in memory. */
it('stays small however many instances are inside one another', function () use ($ref, $page, $types, $published): void {
    $nested = ['p0' => $page([$ref('User')])];
    foreach (range(1, 60) as $n) {
        $nested["p{$n}"] = $page([$ref('p'.($n - 1)), $ref('p'.($n - 1))]);
    }
    [$ids, $problems] = $published($types($nested));

    expect($problems)->toBe([])
        ->and(array_unique($ids))->toHaveCount(64)
        ->and(max(array_map(strlen(...), array_keys($ids))))->toBeLessThan(600);
});

it('leaves out every instance that waits for one that never ends', function () use ($types, $ref, $page, $published): void {
    [$ids, $problems] = $published($types(['p' => $page([$ref('q')]), 'q' => $page([$ref('p')]), 'r' => $page([$ref('p')]), 's' => $page([$ref('User')])]));

    expect(array_keys($ids))->toBe(['BlogPost', 'ShopPost', 'User', 'UserPage'])
        ->and($problems)->toBe(array_map(static fn (string $key): string => "types.{$key} has `arguments` that never end, so the type is left out.", ['p', 'q', 'r']));
});
