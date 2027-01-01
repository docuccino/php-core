<?php

declare(strict_types=1);

use Docuccino\Core\Canonical\CanonicalJsonSerializer;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Facts\FactsBundle;
use Docuccino\Core\Facts\TypeDeclaration;
use Docuccino\Core\Facts\TypeReader;
use Docuccino\Core\Facts\TypeReferences;
use Docuccino\Core\Facts\UnreadableBundleException;
use Docuccino\Core\Facts\ValueReader;
use Docuccino\Core\Identity\IdentityGenerator;

/*
 * A type of a bundle becomes a component with the id and the name its adapter asked for, and what cannot be
 * read leaves nothing pointing at it and nothing said that is not true.
 */

/** @param  array<string, mixed>  $types */
$bundle = static fn (array $types): string => (string) json_encode(['facts' => '0.1',  'adapter' => [], 'packages' => [], 'types' => (object) $types, 'operations' => []], JSON_PRESERVE_ZERO_FRACTION);

/** What a bundle's types are published as: name => schema, and name => node id. */
$published = static function (string $json): array {
    $components = new ComponentRegistry;
    FactsBundle::read($json)->fileTypes($components);
    $renames = $components->schemaRenames();
    $schemas = array_map(static fn (array $schema): array => ComponentNames::rename($schema, $renames), ComponentNames::rekey($components->schemas(), $renames));
    ksort($schemas);

    return [$schemas, ComponentNames::rekey($components->schemaNodeIds(new IdentityGenerator), $renames)];
};

/** One type, bar the members a case is about. */
$type = static fn (string $identity, array $members = []): array => [
    'identity' => $identity, 'name' => 'Post', 'namespace' => ['App', 'Models'], 'schema' => ['type' => 'object'], ...$members,
];

it('publishes a type under its own name, with the id its identity and view hash to', function () use ($bundle, $published, $type): void {
    [$schemas, $ids] = $published($bundle([
        'app/models/Post' => $type('go:app/models/Post'),
        'store' => $type('go:app/models/Post', ['view' => 'request', 'schema' => ['type' => 'object', 'properties' => ['post' => ['$ref' => '#/components/schemas/app~1models~1Post'], 'parent' => ['$ref' => '#/components/schemas/store']]]]),
    ]));

    expect($schemas)->toBe([
        'Post' => ['type' => 'object'],
        'PostRequest' => ['type' => 'object', 'properties' => ['post' => ['$ref' => '#/components/schemas/Post'], 'parent' => ['$ref' => '#/components/schemas/PostRequest']]],
    ])->and($ids)->toBe([
        'Post' => (new IdentityGenerator)->namedSchemaId('go:app/models/Post'),
        'PostRequest' => (new IdentityGenerator)->namedSchemaId('go:app/models/Post#request'),
    ]);
});

it('reads a type that says where it is written', function (array $said) use ($bundle, $published): void {
    $type = static fn (array $more): string => $bundle(['a' => ['name' => 'A', ...$said, ...$more]]);
    $sent = $type(['source' => ['file' => 'app/a.go', 'line' => 3]]);

    expect(FactsBundle::read($sent)->problems())->toBe([])->and($published($sent))->toBe($published($type([])));
})->with([
    'a literal' => [['schema' => ['type' => 'null']]],
    'fields' => [['fields' => [['name' => 'a', 'type' => ['kind' => 'null'], 'presence' => 'required', 'source' => ['file' => 'app/a.go']]]]],
    'cases' => [['cases' => [['name' => 'A', 'value' => 'a']]]],
    'another type' => [['type' => ['kind' => 'null']]],
]);

it('keeps a type written nowhere in the project, and says so', function () use ($bundle, $published): void {
    $sent = $bundle(['a' => ['name' => 'A', 'fields' => [], 'source' => ['file' => '/abs']]]);

    expect(FactsBundle::read($sent)->problems())->toBe(['types.a.source.file is not a path inside the project.'])->and($published($sent)[0])->toBe(['A' => ['type' => 'object']]);
});

it('tells contested names apart by the segments an adapter sent, and never by its identity', function (string $one, string $other) use ($bundle, $published, $type): void {
    [$schemas] = $published($bundle([
        'a' => $type($one, ['namespace' => ['App', 'Models']]),
        'b' => $type($other, ['namespace' => ['App', 'Shop']]),
    ]));

    expect(array_keys($schemas))->toBe(['ModelsPost', 'ShopPost']);
})->with([
    'Go' => ['go:app/models/Post', 'go:app/shop/Post'],
    'Rust' => ['rust:app::models::Post', 'rust:app::shop::Post'],
    // Read as class names these would answer `Wrong` and `Other`.
    'an identity spelled like a PHP class' => ['Wrong\Post', 'Other\Post'],
]);

/** Casing is the adapter's to decide, so a segment it sent badly is published as sent. */
it('joins segments as they arrive', function () use ($bundle, $published, $type): void {
    [$schemas] = $published($bundle(['a' => $type('a', ['namespace' => ['shop-api']]), 'b' => $type('b', ['namespace' => ['SSO']])]));

    expect(array_keys($schemas))->toBe(['SSOPost', 'shop-apiPost']);
});

it('publishes the same whatever order the types arrive in', function () use ($bundle, $published, $type): void {
    $types = [
        'a' => $type('a'), 'b' => $type('b', ['namespace' => ['App', 'Shop']]),
        'c' => $type('b', ['schema' => ['type' => 'string']]),
        'd' => ['name' => 'Post', 'schema' => ['$ref' => '#/components/schemas/a']],
    ];

    expect($published($bundle(array_reverse($types, true))))->toEqual($published($bundle($types)))
        ->and(FactsBundle::read($bundle(array_reverse($types, true)))->problems())->toBe(['types.c has the identity and view of types.b, which stands.']);
});

it('files beside what a registry already holds, under slots of its own', function () use ($bundle, $type): void {
    $components = new ComponentRegistry;
    $held = $components->registerSchema('Post', ['type' => 'integer'], 'held');
    $slots = FactsBundle::read($bundle(['Post' => $type('new'), 'again' => $type('held')]))->fileTypes($components);

    expect($slots)->toBe(['Post' => 'Post_2', 'again' => $held])
        ->and($components->schemas())->toBe(['Post' => ['type' => 'integer'], 'Post_2' => ['type' => 'object']]);
});

it('gives keys that spell one slot the first suffix that is free', function () use ($bundle): void {
    $types = array_map(static fn (int $n): array => ['name' => 'Post', 'schema' => ['const' => $n]], ['a b' => 1, 'a/b' => 2, 'a:b' => 3, 'ab_2' => 4, 'a|b' => 5]);

    expect(array_values(FactsBundle::read($bundle($types))->fileTypes(new ComponentRegistry)))->toBe(['ab', 'ab_2', 'ab_3', 'ab_2_2', 'ab_4']);
});

it('keeps an empty object, a whole float and an object keyed by numbers', function () use ($bundle): void {
    $schema = ['type' => 'object', 'additionalProperties' => new stdClass, 'example' => new stdClass, 'default' => [], 'properties' => (object) ['0' => ['$ref' => '#/components/schemas/a'], '1' => ['multipleOf' => 1.0]]];
    $components = new ComponentRegistry;
    $slots = FactsBundle::read($bundle(['a' => ['name' => 'Row', 'schema' => $schema]]))->fileTypes($components);
    $filed = $components->schemas()[$slots['a']];

    // A structural `{}` is held as every other component holds one; one that is data stays an object.
    expect($filed['additionalProperties'])->toBe([])
        ->and($filed['example'])->toEqual(new stdClass)
        ->and($filed['default'])->toBe([])
        ->and($filed['properties'])->toBe(['0' => ['$ref' => '#/components/schemas/a'], '1' => ['multipleOf' => 1.0]])
        ->and((new TypeDeclaration('Row', $filed))->toArray()['schema'])->toEqual((object) $schema);
});

/** With no identity the id is hashed from the schema as a component holds it, so it has to come back as it was. */
it('keeps the id of a shape that stands for no type', function (array $held, string $sent) use ($bundle): void {
    $id = static fn (ComponentRegistry $components): array => array_values($components->schemaNodeIds(new IdentityGenerator));
    $components = new ComponentRegistry;
    // In the slot its key has in the bundle, so that the row referring to `a` refers to itself on both sides.
    $components->declareSchema('a', 'Row', $held, null, []);
    $read = new ComponentRegistry;
    $type = (new TypeDeclaration('Row', $held))->toArray();
    FactsBundle::read($bundle(['a' => $type]))->fileTypes($read);

    expect(json_encode($type['schema']))->toBe($sent)
        ->and($id($read))->toBe($id($components));
})->with([
    // What a rule that allows nothing publishes.
    'not anything' => [['type' => 'string', 'not' => new stdClass], '{"type":"string","not":{}}'],
    'a list of anything' => [['items' => []], '{"items":{}}'],
    'members named by number' => [['properties' => [['type' => 'string'], ['not' => new stdClass]]], '{"properties":{"0":{"type":"string"},"1":{"not":{}}}}'],
    'a property named not' => [['properties' => ['not' => []]], '{"properties":{"not":{}}}'],
    'a mapping by number' => [['discriminator' => ['propertyName' => 'a', 'mapping' => ['#/components/schemas/a']]], '{"discriminator":{"propertyName":"a","mapping":{"0":"#\/components\/schemas\/a"}}}'],
    'lists that are data' => [['default' => [], 'enum' => [['a'], new stdClass]], '{"default":[],"enum":[["a"],{}]}'],
]);

it('leaves out a type it cannot read, and publishes one that refers to it as accepting anything', function (array $change, string $problem) use ($bundle, $published, $type): void {
    $json = $bundle(['a' => array_filter([...$type('a'), ...$change], static fn (mixed $member): bool => $member !== null), 'b' => ['name' => 'User', 'schema' => ['type' => 'object', 'properties' => ['post' => ['$ref' => '#/components/schemas/a']]]]]);

    expect(FactsBundle::read($json)->problems())->toBe([$problem, 'types.b leads to `#/components/schemas/a`, which is no type that was read, so the type accepts anything.'])
        ->and($published($json)[0])->toBe(['User' => []]);
})->with(static function (): iterable {
    $not = ' is not text of 1 to 512 characters, none of them a control character.';
    $unresolved = static fn (string $what): string => "types.a.schema has `{$what}`, which this cannot resolve: a reference has to be `#/components/schemas/` and the key of a type.";

    yield 'no name' => [['name' => null], 'types.a.name'.$not];
    yield 'a name that is not text' => [['name' => 1], 'types.a.name'.$not];
    yield 'an empty identity' => [['identity' => ''], 'types.a.identity'.$not];
    yield 'an identity with a path of this machine in it' => [['identity' => "class@anonymous\0/srv/app/a.php:5$0"], 'types.a.identity'.$not];
    yield 'an identity that spells a view' => [['identity' => 'a#b'], 'types.a.identity has a `#`, which starts a view.'];
    yield 'a segment that is not text' => [['namespace' => [1]], 'types.a.namespace[0]'.$not];
    yield 'no namespace' => [['namespace' => null], 'types.a.namespace is not a list.'];
    yield 'no schema' => [['schema' => null], 'types.a.schema is not an object.'];
    yield 'a schema that is a list' => [['schema' => ['a']], 'types.a.schema is not an object.'];
    yield 'a literal and fields' => [['fields' => []], 'types.a has `fields` and `schema`, which may say different things, so the type is left out.'];
    yield 'a type and cases' => [['schema' => null, 'cases' => [], 'type' => ['kind' => 'null']], 'types.a has `cases` and `type`, which may say different things, so the type is left out.'];

    $field = ['name' => 'a', 'type' => ['kind' => 'null'], 'presence' => 'required'];
    $fields = static fn (mixed $fields): array => ['schema' => null, 'fields' => $fields];
    yield 'fields that are no list' => [$fields('a'), 'types.a.fields is not a list.'];
    yield 'a field that is no object' => [$fields(['a']), 'types.a.fields[0] is not an object.'];
    yield 'a field with no name' => [$fields([['name' => null] + $field]), 'types.a.fields[0].name is not text without control characters.'];
    yield 'a field of no type' => [$fields([['type' => null] + $field]), 'types.a.fields[0].type is not an object.'];
    yield 'a field that may be sent or not' => [$fields([['presence' => 'maybe'] + $field]), 'types.a.fields[0].presence is not one this reads, which is required or optional or unknown.'];
    yield 'a field with a member nobody reads' => [$fields([[...$field, 'aliases' => ['b']]]), 'types.a.fields[0] has a `aliases`, which is not read.'];
    yield 'a field that may also be null, or not' => [$fields([[...$field, 'nullable' => 1]]), 'types.a.fields[0].nullable is not true or false.'];
    yield 'one field twice' => [$fields([$field, $field]), 'types.a.fields[1].name is the name of a second field.'];

    $cases = static fn (mixed $cases): array => ['schema' => null, 'cases' => $cases];
    yield 'cases that are no list' => [$cases('a'), 'types.a.cases is not a list.'];
    yield 'no cases' => [$cases([]), 'types.a.cases are not some text, or some whole numbers, and only that.'];
    yield 'text and numbers' => [$cases([['name' => 'A', 'value' => 'a'], ['name' => 'B', 'value' => 1]]), 'types.a.cases are not some text, or some whole numbers, and only that.'];
    yield 'a case that is no object' => [$cases([['name' => 'A', 'value' => 'a'], 'b']), 'types.a.cases[1] is not an object.'];
    yield 'a case with no value' => [$cases([['name' => 'A', 'value' => 'a'], ['name' => 'B']]), 'types.a.cases[1].value is not text or a whole number.'];
    yield 'a case of a fraction' => [$cases([['name' => 'A', 'value' => 1.5]]), 'types.a.cases[0].value is not text or a whole number.'];
    yield 'a case that says more' => [$cases([['name' => 'A', 'value' => 'a', 'aliases' => ['b']]]), 'types.a.cases[0] has a `aliases`, which is not read.'];

    $of = static fn (mixed $type): array => ['schema' => null, 'type' => $type];
    yield 'a type that is no object' => [$of('string'), 'types.a.type is not an object.'];
    yield 'half a union' => [$of(['kind' => 'union', 'members' => [['kind' => 'null'], 'a']]), 'types.a.type.members[1] is not an object.'];
    yield 'a type with a member nobody reads' => [$of(['kind' => 'null', 'also' => 'text']), 'types.a.type has a `also`, which is not read.'];
    yield 'cases that are said to take null too' => [[...$cases([['name' => 'A', 'value' => 'a']]), 'nullable' => true], 'types.a has a `nullable`, which is not read.'];
    yield 'another type that is said to take null too' => [[...$of(['kind' => 'scalar', 'scalar' => 'int']), 'nullable' => true], 'types.a has a `nullable`, which is not read.'];
    foreach (['no list of arguments' => ['a', '.arguments is not a list.'], 'an argument that is no type' => [['a'], '.arguments[0] is not an object.'], 'an argument with a limit nobody reads' => [
        [['kind' => 'list', 'items' => ['kind' => 'null'], 'itemConstraints' => [['is' => 'even']]]], '.arguments[0].itemConstraints[0] is not a constraint this reads.',
    ]] as $case => [$arguments, $problem]) {
        yield $case => [['arguments' => $arguments], 'types.a'.$problem];
    }
    $unknown = ' has `arguments[0]`, which is not known all the way down or nests too deep, so the type is left out.';
    yield 'an argument that is not known' => [['arguments' => [['kind' => 'unknown', 'reason' => 'It is made at run time.']]], 'types.a'.$unknown];
    yield 'an argument not known all the way down' => [['arguments' => [['kind' => 'map', 'key' => ['kind' => 'scalar', 'scalar' => 'string'], 'value' => ['kind' => 'unknown', 'reason' => 'It is made at run time.']]]], 'types.a'.$unknown];
    yield 'an argument that is no type of the bundle' => [['arguments' => [['kind' => 'ref', 'type' => 'c']]], 'types.a'.$unknown];
    yield 'an argument that stands for no type' => [['arguments' => [['kind' => 'ref', 'type' => 'b']]], 'types.a'.$unknown];
    yield 'an argument nested too deep' => [['arguments' => [array_reduce(range(1, 31), static fn (array $type): array => ['kind' => 'union', 'members' => [['kind' => 'list', 'items' => $type], ['kind' => 'null']]], ['kind' => 'null'])]], 'types.a'.$unknown];

    foreach (['https://example.test/a.json', '#/components/schemas/b/properties/post', '#/paths', '#', 'b'] as $reference) {
        yield "a reference to {$reference}" => [['schema' => ['items' => ['$ref' => $reference]]], $unresolved($reference)];
    }
    yield 'a mapping by bare name' => [['schema' => ['discriminator' => ['propertyName' => 'a', 'mapping' => ['x' => 'b']]]], $unresolved('b')];
    yield 'a default mapping' => [['schema' => ['discriminator' => ['propertyName' => 'a', 'defaultMapping' => 'b']]], $unresolved('defaultMapping')];
    yield 'a reference that is not text' => [['schema' => ['$ref' => 1]], $unresolved('$ref')];
    yield 'dependencies' => [['schema' => ['dependencies' => ['a' => ['$ref' => '#/components/schemas/b']]]], $unresolved('dependencies')];
    foreach (['$id', '$anchor', '$dynamicAnchor', '$dynamicRef', '$recursiveAnchor', '$recursiveRef'] as $keyword) {
        yield $keyword => [['schema' => ['properties' => ['a' => [$keyword => '#/components/schemas/b']]]], $unresolved($keyword)];
    }
});

/** Each way a type may be said: its schema, the same as a bundle says it, and how the document spells names. */
dataset('said types', static function (): iterable {
    $text = ['kind' => 'scalar', 'scalar' => 'string'];
    $names = ['x-enum-varnames' => ['Bee', 'Ay'], 'x-enumNames' => ['Bee', 'Ay']];
    $cases = [['name' => 'Bee', 'value' => 'b'], ['name' => 'Ay', 'value' => 'a']];

    yield 'a class with no fields' => [['type' => 'object'], ['fields' => []]];
    yield 'a class' => [
        ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'description' => 'One.'], '0' => ['type' => ['string', 'null']], 'c' => ['$ref' => '#/components/schemas/a']], 'required' => ['a', 'c']],
        ['fields' => [
            ['name' => 'a', 'type' => $text, 'presence' => 'required', 'description' => 'One.'],
            ['name' => '0', 'type' => ['kind' => 'union', 'members' => [$text, ['kind' => 'null']]], 'presence' => 'optional'],
            ['name' => 'c', 'type' => ['kind' => 'ref', 'type' => 'a'], 'presence' => 'required'],
        ]],
    ];
    yield 'a class with a description, wherever that stands' => [['description' => 'A page.', 'type' => 'object'], ['description' => 'A page.', 'fields' => []]];
    yield 'an enum' => [['type' => 'string', 'enum' => ['b', 'a'], ...$names], ['cases' => $cases]];
    yield 'an enum of numbers, each described' => [
        ['type' => 'integer', 'enum' => [0, 1], 'x-enumDescriptions' => (object) ['None.', 'One.'], 'x-enum-descriptions' => ['None.', 'One.'], ...$names, 'description' => 'How many.'],
        ['description' => 'How many.', 'cases' => [['name' => 'Bee', 'value' => 0, 'description' => 'None.'], ['name' => 'Ay', 'value' => 1, 'description' => 'One.']]],
    ];
    yield 'an enum with one case described' => [
        ['type' => 'string', 'enum' => ['b', 'a'], 'x-enum-descriptions' => ['', 'An ay.'], ...$names],
        ['cases' => [$cases[0], [...$cases[1], 'description' => 'An ay.']]],
    ];
    foreach (['x-enum-varnames', 'x-enumNames'] as $naming) {
        yield "an enum named by {$naming}" => [['type' => 'string', 'enum' => ['b', 'a'], $naming => ['Bee', 'Ay']], ['cases' => $cases], $naming];
        yield "a field that lists values named by {$naming}" => [
            ['type' => 'object', 'properties' => ['a' => ['anyOf' => [['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['b']]], ['type' => 'integer']]]]],
            ['fields' => [['name' => 'a', 'type' => ['kind' => 'union', 'members' => [
                ['kind' => 'list', 'items' => $text, 'itemConstraints' => [['is' => 'oneOf', 'values' => ['b'], 'closed' => true]]],
                ['kind' => 'scalar', 'scalar' => 'int'],
            ]], 'presence' => 'optional']]],
            $naming,
        ];
    }
    yield 'text' => [['type' => 'string', 'format' => 'uuid'], ['type' => [...$text, 'format' => 'uuid']]];
    yield 'null' => [['type' => 'null'], ['type' => ['kind' => 'null']]];
    yield 'one value' => [['type' => 'string', 'const' => 'a'], ['type' => ['kind' => 'literal', 'value' => 'a']]];
    yield 'another type' => [['$ref' => '#/components/schemas/a'], ['type' => ['kind' => 'ref', 'type' => 'a']]];
    yield 'a list' => [['type' => 'array', 'items' => ['type' => 'string']], ['type' => ['kind' => 'list', 'items' => $text]]];
    yield 'a map' => [['type' => 'object', 'additionalProperties' => ['type' => 'string']], ['type' => ['kind' => 'map', 'key' => $text, 'value' => $text]]];
    yield 'one of two' => [['anyOf' => [['type' => 'string'], ['type' => 'integer']]], ['type' => ['kind' => 'union', 'members' => [$text, ['kind' => 'scalar', 'scalar' => 'int']]]]];
    yield 'both of two' => [['allOf' => [['$ref' => '#/components/schemas/a'], ['type' => 'object']]], ['type' => ['kind' => 'intersection', 'members' => [['kind' => 'ref', 'type' => 'a'], ['kind' => 'object', 'fields' => []]]]]];
    yield 'anything' => [[], ['type' => ['kind' => 'unknown', 'reason' => 'Nothing is known of its shape.']]];
});

it('says a type in the words any language has, and reads back the schema and the id it had', function (array $schema, array $said, string $naming = 'names') use ($bundle): void {
    $components = new ComponentRegistry;
    $components->declareSchema('a', 'A', $schema, null, []);
    $sent = (new TypeDeclaration('A', $schema))->toArray($naming);
    $read = FactsBundle::read($bundle(['a' => $sent]), new DocumentConfig('default', ['title' => 'A', 'version' => '1'], representation: ['enums' => ['naming' => $naming]]));
    $filed = new ComponentRegistry;
    $read->fileTypes($filed);

    expect($sent)->toBe(['name' => 'A', ...$said])
        ->and($read->problems())->toBe([])
        ->and($filed->schemas()['a'])->toEqual($schema)
        ->and(array_keys($filed->schemas()['a']['properties'] ?? []))->toBe(array_keys($schema['properties'] ?? []))
        ->and($filed->schemaNodeIds(new IdentityGenerator))->toBe($components->schemaNodeIds(new IdentityGenerator));
})->with('said types');

it('sends whole a type that no words publish the same', function (array $schema, string $naming = 'names') use ($bundle): void {
    $sent = (new TypeDeclaration('A', $schema))->toArray($naming);
    $filed = new ComponentRegistry;
    FactsBundle::read($bundle(['a' => $sent]), new DocumentConfig('default', ['title' => 'A', 'version' => '1'], representation: ['enums' => ['naming' => $naming]]))->fileTypes($filed);

    expect(array_keys($sent))->toBe(['name', 'schema'])
        ->and($filed->schemas()['a'])->toEqual($schema);
})->with([
    'a limit' => [['type' => 'string', 'maxLength' => 5]],
    'a limit on a field' => [['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'maxLength' => 5]]]],
    'an example of a field' => [['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'example' => 'a']]]],
    'a closed object' => [['type' => 'object', 'additionalProperties' => false]],
    'values with no names' => [['type' => 'string', 'enum' => ['a']]],
    'values with a limit' => [['type' => 'string', 'enum' => ['a'], 'x-enum-varnames' => ['A'], 'x-enumNames' => ['A'], 'maxLength' => 5]],
    'values that are fractions' => [['type' => 'number', 'enum' => [1.5], 'x-enum-varnames' => ['A'], 'x-enumNames' => ['A']]],
    // Read back, these would be spelled as the document spells every other.
    'names spelled as the document does not' => [['type' => 'string', 'enum' => ['a'], 'x-enumNames' => ['A']]],
    'names in a document that has none' => [['type' => 'string', 'enum' => ['a'], 'x-enum-varnames' => ['A'], 'x-enumNames' => ['A']], 'none'],
    'a description that is not text' => [['type' => 'object', 'description' => ['a']]],
]);

it('spells the names of an enum as the document does, however deep they are', function (string $naming, array $names) use ($bundle): void {
    $values = [['is' => 'oneOf', 'values' => ['a'], 'closed' => true, 'names' => ['Ay']]];
    $list = ['kind' => 'list', 'items' => ['kind' => 'scalar', 'scalar' => 'string'], 'itemConstraints' => $values];
    $map = ['kind' => 'map', 'key' => ['kind' => 'scalar', 'scalar' => 'string'], 'value' => $list];
    $filed = new ComponentRegistry;
    FactsBundle::read($bundle([
        'cases' => ['name' => 'Cases', 'cases' => [['name' => 'Ay', 'value' => 'a']]],
        'list' => ['name' => 'List', 'type' => $list],
        'object' => ['name' => 'Object', 'fields' => [['name' => 'a', 'type' => ['kind' => 'union', 'members' => [$map, ['kind' => 'null']]], 'presence' => 'required']]],
        'sent' => ['name' => 'Sent', 'schema' => ['enum' => ['a'], 'x-enumNames' => ['Ay']]],
    ]), new DocumentConfig('default', ['title' => 'A', 'version' => '1'], representation: ['enums' => ['naming' => $naming]]))->fileTypes($filed);

    $enum = ['type' => 'string', 'enum' => ['a'], ...$names];
    $listed = ['type' => 'array', 'items' => $enum];
    expect($filed->schemas())->toBe([
        'cases' => $enum,
        'list' => $listed,
        'object' => ['type' => 'object', 'properties' => ['a' => ['type' => ['object', 'null'], 'additionalProperties' => $listed]], 'required' => ['a']],
        'sent' => ['enum' => ['a'], 'x-enumNames' => ['Ay']],
    ]);
})->with([
    'names' => ['names', ['x-enum-varnames' => ['Ay'], 'x-enumNames' => ['Ay']]],
    'none' => ['none', []],
    'x-enum-varnames' => ['x-enum-varnames', ['x-enum-varnames' => ['Ay']]],
    'x-enumNames' => ['x-enumNames', ['x-enumNames' => ['Ay']]],
]);

/** None of these changes what is accepted, so losing one costs only what was said. */
it('keeps a type whose name for a case or whose prose cannot be read', function (array $sent, array $kept, string $problem) use ($bundle): void {
    $read = FactsBundle::read($bundle(['a' => ['name' => 'A', ...$sent]]));
    $filed = new ComponentRegistry;
    $read->fileTypes($filed);

    expect($filed->schemas()['a'])->toBe($kept)
        ->and($read->problems())->toBe([$problem]);
})->with([
    'a case with no name' => [['cases' => [['name' => 'A', 'value' => 'a'], ['value' => 'b']]], ['type' => 'string', 'enum' => ['a', 'b']], 'types.a.cases[1].name is not text without control characters.'],
    'prose of a case' => [['cases' => [['name' => 'A', 'value' => 'a', 'description' => 1]]], ['type' => 'string', 'enum' => ['a'], 'x-enum-varnames' => ['A'], 'x-enumNames' => ['A']], 'types.a.cases[0].description is not text.'],
    'prose of a type' => [['type' => ['kind' => 'null'], 'description' => 1], ['type' => 'null'], 'types.a.description is not text.'],
    'prose of a literal' => [['schema' => ['type' => 'null'], 'description' => 1], ['type' => 'null'], 'types.a.description is not text.'],
]);

/** Each object is two levels of the schema, and a document has a limit to those. */
it('limits how deep the schema of fields may nest', function () use ($bundle): void {
    $nested = static fn (int $objects): array => FactsBundle::read($bundle(['a' => ['name' => 'A', 'type' => array_reduce(
        range(1, $objects),
        static fn (array $type): array => ['kind' => 'object', 'fields' => [['name' => 'a', 'type' => $type, 'presence' => 'optional']]],
        ['kind' => 'null'],
    )]]))->problems();

    expect($nested(31))->toBe([])->and($nested(32))->toBe(['types.a nests more than 64 deep.']);
});

it('leaves alone what only looks like a reference', function () use ($bundle, $published): void {
    $schema = [
        'example' => ['$ref' => '#/components/schemas/gone', '$id' => 'a'],
        'properties' => ['$ref' => ['type' => 'string'], '$id' => ['type' => 'string'], 'dependencies' => ['const' => ['$anchor' => 'a']]],
        'discriminator' => ['propertyName' => '$id', 'mapping' => ['$id' => '#/components/schemas/A']],
    ];
    $json = $bundle(['A' => ['name' => 'A', 'schema' => $schema]]);

    expect($published($json)[0]['A'])->toBe($schema)
        ->and(FactsBundle::read($json)->problems())->toBe([]);
});

/*
 * Accepting more in one type refuses more in another that negates or counts it, so a type that leads to a lost
 * one accepts anything. In each of these, widening only `A` would refuse an instance that was valid.
 */
it('publishes whatever leads to a lost type as accepting anything', function (array $b, array $a = []) use ($bundle, $published): void {
    $a = $a ?: ['type' => 'object', 'properties' => ['k' => ['$ref' => '#/components/schemas/gone']], 'required' => ['k']];
    $json = $bundle([
        'a' => ['name' => 'A', 'schema' => $a], 'b' => ['name' => 'B', 'schema' => $b],
        'c' => ['name' => 'C', 'schema' => ['type' => 'null']], 'd' => ['name' => 'D', 'schema' => ['not' => ['$ref' => '#/components/schemas/c']]],
    ]);

    expect($published($json)[0])->toBe(['A' => [], 'B' => [], 'C' => ['type' => 'null'], 'D' => ['not' => ['$ref' => '#/components/schemas/C']]])
        ->and(FactsBundle::read($json)->problems())->toBe([
            'types.a leads to `#/components/schemas/gone`, which is no type that was read, so the type accepts anything.',
            'types.b leads to `#/components/schemas/gone`, which is no type that was read, so the type accepts anything.',
        ]);
})->with(static function (): iterable {
    $a = ['$ref' => '#/components/schemas/a'];

    yield 'not' => [['not' => $a]];
    yield 'oneOf' => [['oneOf' => [$a, ['type' => 'object']]]];
    yield 'if' => [['if' => $a, 'then' => false]];
    yield 'allOf beside unevaluatedProperties' => [['allOf' => [$a], 'unevaluatedProperties' => false]];
    yield 'a cycle' => [['not' => $a], ['anyOf' => [['$ref' => '#/components/schemas/b'], ['$ref' => '#/components/schemas/gone']]]];
    yield 'a mapping alone' => [['discriminator' => ['propertyName' => 'a', 'mapping' => ['x' => $a['$ref']]]]];
});

it('answers the same for a literal that is no type', function (): void {
    $types = [TypeReferences::to('a/b') => ['$ref' => TypeReferences::to('gone')], TypeReferences::to('c') => ['type' => 'null']];

    expect(TypeReferences::lost([...$types, 'lost' => ['not' => ['$ref' => '#/components/schemas/a~1b']], 'kept' => ['$ref' => '#/components/schemas/c']]))
        ->toBe(['#/components/schemas/a~1b' => '#/components/schemas/gone', 'lost' => '#/components/schemas/gone']);
});

it('reads everything right up to a limit, and nothing one past it', function (int $limit, Closure $sized, string $problem) use ($bundle, $published, $type): void {
    $json = static function (int $size) use ($sized, $bundle, $type): string {
        $sent = $sized($size);

        return $bundle(isset($sent['types']) ? $sent['types'] : ['a' => [...$type('a'), ...$sent]]);
    };
    $at = $json($limit);
    $past = $json($limit + 1);

    expect(FactsBundle::read($at)->problems())->toBe([])
        // A document has a limit of its own to how deep it nests, and has to hold whatever was read.
        ->and((new CanonicalJsonSerializer)->serialize(['components' => ['schemas' => $published($at)[0]]]))->not->toBe('')
        ->and($published($at)[0])->not->toBe([])
        ->and(FactsBundle::read($past)->problems())->toBe([$problem])
        ->and($published($past)[0])->toBe([]);
})->with(static function () use ($type): iterable {
    $not = ' is not text of 1 to 512 characters, none of them a control character.';

    foreach (['identity', 'name', 'view', 'component'] as $member) {
        yield "characters of the {$member}" => [512, static fn (int $size): array => [$member => str_repeat('é', $size)], "types.a.{$member}{$not}"];
    }
    yield 'characters of a segment' => [512, static fn (int $size): array => ['namespace' => [str_repeat('é', $size)]], 'types.a.namespace[0]'.$not];
    yield 'characters of a namespace' => [512, static fn (int $size): array => ['namespace' => [str_repeat('é', 256), str_repeat('é', $size - 256)]], 'types.a.namespace has more than 512 characters.'];
    yield 'segments' => [32, static fn (int $size): array => ['namespace' => array_fill(0, $size, 'App')], 'types.a.namespace has more than 32 segments.'];
    yield 'characters of a key' => [512, static fn (int $size): array => ['types' => [str_repeat('é', $size) => $type('a')]], 'types has a key that is not text of 1 to 512 characters, none of them a control character.'];
    yield 'nesting' => [64, static function (int $size): array {
        $schema = ['type' => 'string'];
        for ($level = 1; $level < $size; $level++) {
            $schema = $level % 2 === 1 ? ['properties' => $schema] : ['a' => $schema];
        }

        return ['schema' => $schema];
    }, 'types.a.schema nests more than 64 deep.'];
    // Each key spells the same slot, which is the slowest a bundle can make it to name them.
    yield 'types' => [20_000, static fn (int $size): array => ['types' => array_combine(
        array_map(static fn (int $n): string => mb_chr(0x4E00 + $n), range(1, $size)),
        array_map(static fn (int $n): array => $type("t{$n}"), range(1, $size)),
    )], 'types has more than 20000 of them, so none is read.'];
});

it('states the limits the format does', function (): void {
    $draft = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/docs/design/multi-language/facts.schema.json'), true);
    $type = $draft['$defs']['typeDeclaration']['properties'];

    expect(ValueReader::MAX_SPELLING)->toBe($draft['$defs']['spelling']['maxLength'])->toBe($type['component']['maxLength'])
        ->and(TypeReader::MAX_SEGMENTS)->toBe($type['namespace']['maxItems'])
        ->and($type['namespace']['description'])->toContain('at most '.TypeReader::MAX_NAMESPACE.' characters')
        ->and($type['schema']['description'])->toContain('at most '.TypeReader::MAX_NESTING.' deep')
        ->and(TypeReader::MAX_TYPES)->toBe($draft['properties']['types']['maxProperties'])
        ->and($draft['description'])->toContain('at most '.FactsBundle::MAX_BYTES.' bytes')->toContain('at most '.UnreadableBundleException::MAX_NESTING.' deep');
});

/** A bundle is another program's, so a huge one costs what decoding it costs and no more. */
it('refuses what is far past a limit without spending memory on it', function () use ($bundle, $type): void {
    $json = $bundle(['a' => $type('a', ['name' => str_repeat('a', 1_048_576)])]);
    json_decode($json, true);
    $before = memory_get_usage();
    memory_reset_peak_usage();

    expect(FactsBundle::read($json)->problems())->toHaveCount(1)
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(8 * 1024 * 1024);
});
