<?php

declare(strict_types=1);

use Docuccino\Core\Diff\Change;
use Docuccino\Core\Diff\DocumentDiffer;
use Docuccino\Core\Diff\SchemaPolarity;
use Docuccino\Core\Document\UirDocument;

/**
 * What every change to a schema is worth, to the client that sends it and to the client that reads it.
 * Each answer is the contract's: a request change breaks when something a client may send today is refused
 * tomorrow, and a response change breaks when a client may receive tomorrow what it was promised it would
 * not. Where a response only promises more, the row says breaking if a generated type may lose something
 * it had, which is caution and not contract.
 *
 * @return array<string, array{string, bool, bool, array<string, mixed>, array<string, mixed>}> change => code, breaks a request, breaks a response, old, new
 */
function schemaVerdictTable(): array
{
    return [
        'A `type` arrives where there was none' => [
            'schema.type-added', true, true,
            [],
            ['type' => 'string'],
        ],
        'The `type` leaves' => [
            'schema.type-removed', false, true,
            ['type' => 'string'],
            [],
        ],
        'A type joins' => [
            'schema.type-widened', false, true,
            ['type' => 'string'],
            ['type' => ['string', 'boolean']],
        ],
        '`integer` becomes `number`' => [
            'schema.type-widened', false, true,
            ['type' => 'integer'],
            ['type' => 'number'],
        ],
        'A type goes' => [
            'schema.type-narrowed', true, true,
            ['type' => ['string', 'boolean']],
            ['type' => 'string'],
        ],
        '`number` becomes `integer`' => [
            'schema.type-narrowed', true, true,
            ['type' => 'number'],
            ['type' => 'integer'],
        ],
        'One type replaces another' => [
            'schema.type-changed', true, true,
            ['type' => 'string'],
            ['type' => 'boolean'],
        ],
        '`null` is admitted' => [
            'schema.nullable-widened', false, true,
            ['type' => 'string'],
            ['type' => ['string', 'null']],
        ],
        '`null` is withdrawn' => [
            'schema.nullable-narrowed', true, true,
            ['type' => ['string', 'null']],
            ['type' => 'string'],
        ],
        '`nullable` becomes something that is no boolean' => [
            'schema.nullable-changed', true, true,
            ['type' => 'string'],
            ['type' => 'string', 'nullable' => 'yes'],
        ],
        'A `format` arrives' => [
            'schema.format-changed', true, false,
            ['type' => 'string'],
            ['type' => 'string', 'format' => 'date'],
        ],
        'The `format` leaves' => [
            'schema.format-changed', false, true,
            ['type' => 'string', 'format' => 'date'],
            ['type' => 'string'],
        ],
        'One `format` replaces another' => [
            'schema.format-changed', true, true,
            ['type' => 'string', 'format' => 'date'],
            ['type' => 'string', 'format' => 'date-time'],
        ],
        'An `enum` arrives' => [
            'schema.enum-added', true, true,
            ['type' => 'string'],
            ['type' => 'string', 'enum' => ['a']],
        ],
        'The `enum` leaves' => [
            'schema.enum-removed', false, true,
            ['type' => 'string', 'enum' => ['a']],
            ['type' => 'string'],
        ],
        'A value joins an `enum`' => [
            'schema.enum-value-added', false, true,
            ['type' => 'string', 'enum' => ['a']],
            ['type' => 'string', 'enum' => ['a', 'b']],
        ],
        'A value leaves an `enum`' => [
            'schema.enum-value-removed', true, true,
            ['type' => 'string', 'enum' => ['a', 'b']],
            ['type' => 'string', 'enum' => ['a']],
        ],
        'A limit is added or tightened' => [
            'schema.refinement-narrowed', true, true,
            ['type' => 'string', 'maxLength' => 9],
            ['type' => 'string', 'maxLength' => 5],
        ],
        'A limit is relaxed or removed' => [
            'schema.refinement-widened', false, true,
            ['type' => 'string', 'maxLength' => 5],
            ['type' => 'string', 'maxLength' => 9],
        ],
        'A `pattern` or a `const` is rewritten' => [
            'schema.refinement-changed', true, true,
            ['type' => 'string', 'pattern' => '^a'],
            ['type' => 'string', 'pattern' => '^b'],
        ],
        'A member becomes `required`' => [
            'schema.required-added', true, false,
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]],
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'required' => ['a']],
        ],
        'A `readOnly` member becomes `required`' => [
            'schema.required-added', false, false,
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'readOnly' => true]]],
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'readOnly' => true]], 'required' => ['a']],
        ],
        'A member is no longer `required`' => [
            'schema.required-removed', false, true,
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'required' => ['a']],
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]],
        ],
        'A `writeOnly` member is no longer `required`' => [
            'schema.required-removed', false, false,
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'writeOnly' => true]], 'required' => ['a']],
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'writeOnly' => true]]],
        ],
        'A member becomes `required` beside another' => [
            'schema.dependent-required-added', true, false,
            ['type' => 'object', 'dependentRequired' => ['a' => ['b']]],
            ['type' => 'object', 'dependentRequired' => ['a' => ['b', 'c']]],
        ],
        'A member is no longer `required` beside another' => [
            'schema.dependent-required-removed', false, true,
            ['type' => 'object', 'dependentRequired' => ['a' => ['b', 'c']]],
            ['type' => 'object', 'dependentRequired' => ['a' => ['b']]],
        ],
        'A property is added' => [
            'schema.property-added', false, false,
            ['type' => 'object'],
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]],
        ],
        'A property is removed' => [
            'schema.property-removed', false, true,
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]],
            ['type' => 'object'],
        ],
        'A property is removed where undeclared ones are refused' => [
            'schema.property-removed', true, true,
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'additionalProperties' => false],
            ['type' => 'object', 'additionalProperties' => false],
        ],
        'A property is forbidden' => [
            'schema.always-invalid-added', true, true,
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]],
            ['type' => 'object', 'properties' => ['a' => false]],
        ],
        'A forbidden property is allowed' => [
            'schema.always-invalid-removed', false, false,
            ['type' => 'object', 'properties' => ['a' => false]],
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]],
        ],
        'Undeclared properties are refused' => [
            'schema.always-invalid-added', true, true,
            ['type' => 'object'],
            ['type' => 'object', 'additionalProperties' => false],
        ],
        'Undeclared properties are allowed' => [
            'schema.always-invalid-removed', false, false,
            ['type' => 'object', 'additionalProperties' => false],
            ['type' => 'object'],
        ],
        'Undeclared properties get a `type`' => [
            'schema.type-added', true, true,
            ['type' => 'object'],
            ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
        ],
        'Undeclared properties lose their `type`' => [
            'schema.type-removed', false, true,
            ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
            ['type' => 'object'],
        ],
        'Anything else stops admitting any value' => [
            'schema.always-invalid-added', true, true,
            ['type' => 'array', 'items' => ['type' => 'string']],
            ['type' => 'array', 'items' => false],
        ],
        'Anything else starts admitting a value' => [
            'schema.always-invalid-removed', false, true,
            ['type' => 'array', 'items' => false],
            ['type' => 'array', 'items' => ['type' => 'string']],
        ],
        'An `allOf` arrives' => [
            'schema.all-of-branch-added', true, true,
            [],
            ['allOf' => [['type' => 'string'], ['minLength' => 1]]],
        ],
        'The `allOf` leaves' => [
            'schema.all-of-branch-removed', false, true,
            ['allOf' => [['type' => 'string'], ['minLength' => 1]]],
            [],
        ],
        'A branch joins an `allOf`' => [
            'schema.all-of-branch-added', true, true,
            ['allOf' => [['type' => 'string'], ['minLength' => 1]]],
            ['allOf' => [['type' => 'string'], ['minLength' => 1], ['maxLength' => 5]]],
        ],
        'A branch leaves an `allOf`' => [
            'schema.all-of-branch-removed', false, true,
            ['allOf' => [['type' => 'string'], ['minLength' => 1], ['maxLength' => 5]]],
            ['allOf' => [['type' => 'string'], ['minLength' => 1]]],
        ],
        'An `anyOf` arrives' => [
            'schema.any-of-branch-added', true, true,
            [],
            ['anyOf' => [['type' => 'string'], ['type' => 'boolean']]],
        ],
        'The `anyOf` leaves' => [
            'schema.any-of-branch-removed', false, true,
            ['anyOf' => [['type' => 'string'], ['type' => 'boolean']]],
            [],
        ],
        'A branch joins an `anyOf`' => [
            'schema.any-of-branch-added', false, true,
            ['anyOf' => [['type' => 'string'], ['type' => 'boolean']]],
            ['anyOf' => [['type' => 'string'], ['type' => 'boolean'], ['type' => 'array']]],
        ],
        'A branch leaves an `anyOf`' => [
            'schema.any-of-branch-removed', true, true,
            ['anyOf' => [['type' => 'string'], ['type' => 'boolean'], ['type' => 'array']]],
            ['anyOf' => [['type' => 'string'], ['type' => 'boolean']]],
        ],
        'A `oneOf` arrives' => [
            'schema.one-of-branch-added', true, true,
            [],
            ['oneOf' => [['type' => 'string'], ['type' => 'boolean']]],
        ],
        'The `oneOf` leaves' => [
            'schema.one-of-branch-removed', false, true,
            ['oneOf' => [['type' => 'string'], ['type' => 'boolean']]],
            [],
        ],
        'A branch joins a `oneOf`' => [
            'schema.one-of-branch-added', false, true,
            ['oneOf' => [['type' => 'string'], ['type' => 'boolean']]],
            ['oneOf' => [['type' => 'string'], ['type' => 'boolean'], ['type' => 'array']]],
        ],
        'A branch leaves a `oneOf`' => [
            'schema.one-of-branch-removed', true, true,
            ['oneOf' => [['type' => 'string'], ['type' => 'boolean'], ['type' => 'array']]],
            ['oneOf' => [['type' => 'string'], ['type' => 'boolean']]],
        ],
        'A `not` arrives' => [
            'schema.not-added', true, true,
            ['type' => 'string'],
            ['type' => 'string', 'not' => ['minLength' => 5]],
        ],
        'The `not` leaves' => [
            'schema.not-removed', false, true,
            ['type' => 'string', 'not' => ['minLength' => 5]],
            ['type' => 'string'],
        ],
        'Anything changes inside a `not` or an `if`' => [
            'schema.type-widened', true, true,
            ['not' => ['type' => 'string']],
            ['not' => ['type' => ['string', 'boolean']]],
        ],
        'A `contains` arrives' => [
            'schema.contains-added', true, true,
            ['type' => 'array'],
            ['type' => 'array', 'contains' => ['type' => 'string']],
        ],
        'The `contains` leaves' => [
            'schema.contains-removed', false, true,
            ['type' => 'array', 'contains' => ['type' => 'string']],
            ['type' => 'array'],
        ],
        'The count of a `contains` is tightened' => [
            'schema.contains-bound-narrowed', true, true,
            ['type' => 'array', 'contains' => ['type' => 'string']],
            ['type' => 'array', 'contains' => ['type' => 'string'], 'maxContains' => 3],
        ],
        'The count of a `contains` is relaxed' => [
            'schema.contains-bound-widened', false, true,
            ['type' => 'array', 'contains' => ['type' => 'string'], 'maxContains' => 3],
            ['type' => 'array', 'contains' => ['type' => 'string']],
        ],
        'A `discriminator` arrives' => [
            'schema.discriminator-added', true, true,
            ['oneOf' => [['type' => 'string'], ['type' => 'boolean']]],
            ['oneOf' => [['type' => 'string'], ['type' => 'boolean']], 'discriminator' => ['propertyName' => 't', 'mapping' => ['a' => 'A']]],
        ],
        'The `discriminator` leaves' => [
            'schema.discriminator-removed', false, true,
            ['oneOf' => [['type' => 'string'], ['type' => 'boolean']], 'discriminator' => ['propertyName' => 't', 'mapping' => ['a' => 'A']]],
            ['oneOf' => [['type' => 'string'], ['type' => 'boolean']]],
        ],
        'A tag joins a `discriminator`' => [
            'schema.discriminator-widened', false, true,
            ['oneOf' => [['type' => 'string'], ['type' => 'boolean']], 'discriminator' => ['propertyName' => 't', 'mapping' => ['a' => 'A']]],
            ['oneOf' => [['type' => 'string'], ['type' => 'boolean']], 'discriminator' => ['propertyName' => 't', 'mapping' => ['a' => 'A', 'b' => 'B']]],
        ],
        'A tag leaves a `discriminator`' => [
            'schema.discriminator-narrowed', true, true,
            ['oneOf' => [['type' => 'string'], ['type' => 'boolean']], 'discriminator' => ['propertyName' => 't', 'mapping' => ['a' => 'A', 'b' => 'B']]],
            ['oneOf' => [['type' => 'string'], ['type' => 'boolean']], 'discriminator' => ['propertyName' => 't', 'mapping' => ['a' => 'A']]],
        ],
        'A tag names another schema, or the tag property is renamed' => [
            'schema.discriminator-changed', true, true,
            ['oneOf' => [['type' => 'string'], ['type' => 'boolean']], 'discriminator' => ['propertyName' => 't', 'mapping' => ['a' => 'A']]],
            ['oneOf' => [['type' => 'string'], ['type' => 'boolean']], 'discriminator' => ['propertyName' => 't', 'mapping' => ['a' => 'B']]],
        ],
        'A definition joins `$defs`' => [
            'schema.definition-added', false, false,
            ['type' => 'object', '$defs' => ['A' => ['type' => 'string']]],
            ['type' => 'object', '$defs' => ['A' => ['type' => 'string'], 'B' => ['type' => 'string']]],
        ],
        'A definition leaves `$defs`' => [
            'schema.definition-removed', true, true,
            ['type' => 'object', '$defs' => ['A' => ['type' => 'string'], 'B' => ['type' => 'string']]],
            ['type' => 'object', '$defs' => ['A' => ['type' => 'string']]],
        ],
        'An `$anchor` arrives' => [
            'schema.identity-changed', false, false,
            ['type' => 'string'],
            ['type' => 'string', '$anchor' => 'a'],
        ],
        'An `$id` arrives, or either is changed or removed' => [
            'schema.identity-changed', true, true,
            ['type' => 'string'],
            ['type' => 'string', '$id' => 'https://example.com/a'],
        ],
        'The `$schema` changes' => [
            'schema.dialect-changed', true, true,
            ['type' => 'string'],
            ['type' => 'string', '$schema' => 'https://json-schema.org/draft/2019-09/schema'],
        ],
        'A `title`, a `description` or an example changes' => [
            'schema.annotation-changed', false, false,
            ['type' => 'string'],
            ['type' => 'string', 'title' => 'Now'],
        ],
        'A `$ref` names another component that says the same' => [
            'schema.ref-changed', false, false,
            ['$ref' => '#/components/schemas/Tag'],
            ['$ref' => '#/components/schemas/Label'],
        ],
        'A `$ref` names something the diff cannot read' => [
            'schema.ref-changed', true, true,
            ['$ref' => 'https://example.com/tag.json'],
            ['$ref' => 'https://example.com/label.json'],
        ],
        'A schema gives way to a `$ref` the diff cannot read' => [
            'schema.ref-changed', true, true,
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'required' => ['a']],
            ['$ref' => '#/components/schemas/Gone'],
        ],
    ];
}

/**
 * The changes one edit makes to a schema written at a request body, a response, or both through one
 * component they share.
 *
 * @param  array<string, mixed>  $old
 * @param  array<string, mixed>  $new
 * @return list<Change>
 */
function schemaVerdictChanges(array $old, array $new, bool $sent, bool $read, bool $shared, string $call = 'paths'): array
{
    $document = static function (array $schema) use ($sent, $read, $shared, $call): UirDocument {
        $tag = ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name']];
        $content = ['content' => ['application/json' => ['schema' => $shared ? ['$ref' => '#/components/schemas/Subject'] : $schema]]];

        // A webhook or a callback is a call the client answers, so it reads the body and sends the response.
        [$body, $answer] = $call === 'paths' ? [$sent, $read] : [$read, $sent];
        $item = ['post' => [
            'operationId' => 'things.store',
            ...($body ? ['requestBody' => $content] : []),
            'responses' => ['200' => ['description' => 'ok'] + ($answer ? $content : [])],
        ]];
        $inCallback = static fn (array $item): array => ['/things' => ['post' => ['operationId' => 'subscribe', 'callbacks' => ['stored' => ['{$request.body#/url}' => $item]], 'responses' => ['204' => ['description' => 'ok']]]]];

        return UirDocument::fromArray([
            'openapi' => '3.2.0',
            'info' => ['title' => 'API', 'version' => '1.0.0'],
            ...match ($call) {
                'webhooks' => ['webhooks' => ['thing.stored' => $item]],
                'pathItems' => ['webhooks' => ['thing.stored' => ['$ref' => '#/components/pathItems/Thing']]],
                'callbacks' => ['paths' => $inCallback($item)],
                default => ['paths' => ['/things' => $item]],
            },
            'components' => [
                'schemas' => ['Tag' => $tag, 'Label' => $tag] + ($shared ? ['Subject' => $schema] : []),
                ...($call === 'pathItems' ? ['pathItems' => ['Thing' => $item]] : []),
            ],
        ]);
    };

    return (new DocumentDiffer)->diff($document($old), $document($new))->changes;
}

it('gives every change to a schema the verdict its direction earns', function (string $code, bool $request, bool $response, array $old, array $new): void {
    $places = [
        'what a client sends' => [true, false, false, $request],
        'what a client reads' => [false, true, false, $response],
        'a component a client only sends' => [true, false, true, $request],
        'a component a client only reads' => [false, true, true, $response],
        // One schema, two audiences: it breaks where it breaks either.
        'a component it sends and reads' => [true, true, true, $request || $response],
    ];

    foreach (['paths', 'webhooks', 'pathItems', 'callbacks'] as $call) {
        foreach ($places as $place => [$sent, $read, $shared, $breaking]) {
            $changes = schemaVerdictChanges($old, $new, $sent, $read, $shared, $call);

            expect(array_map(static fn (Change $change): array => [$change->code, $change->breaking], $changes))
                ->toBe([[$code, $breaking]], "{$place}, in {$call}");
        }
    }
})->with(schemaVerdictTable());

it('publishes the same table in the command reference', function (): void {
    $page = (string) file_get_contents(dirname(__DIR__, 4).'/website/src/content/docs/laravel/reference/commands.md');
    preg_match_all('/^\| (.+?) \| `(schema\.[a-z-]+)` \| (safe|breaking) \| (safe|breaking) \|$/m', $page, $found, PREG_SET_ORDER);

    $published = [];
    foreach ($found as [, $change, $code, $request, $response]) {
        $published[$change] = [$code, $request === 'breaking', $response === 'breaking'];
    }

    expect($published)->toBe(array_map(static fn (array $row): array => array_slice($row, 0, 3), schemaVerdictTable()))
        ->and(count($published))->toBeGreaterThan(50);
});

it('has a row for every code a schema comparison can publish', function (): void {
    $source = (string) file_get_contents(dirname(__DIR__, 2).'/src/Diff/SchemaComparator.php');
    preg_match_all("/'schema\\.([a-z-]+)'/", $source, $literals);

    $stems = array_map(static fn (string $literal): string => 'schema.'.$literal, $literals[1]);

    foreach (SchemaPolarity::decided() as $keyword) {
        $code = SchemaPolarity::rule($keyword)['code'];
        array_push($stems, ...($code === null ? [] : ['schema.'.$code.'-']));
    }

    $listed = array_column(schemaVerdictTable(), 0);
    // A keyword the draft model knows and nobody has decided, which another guard keeps from existing.
    $unlisted = array_filter(array_unique($stems), static fn (string $stem): bool => $stem !== 'schema.keyword-changed'
        && array_filter($listed, static fn (string $code): bool => str_ends_with($stem, '-') ? str_starts_with($code, $stem) : $code === $stem) === []);

    expect(array_values($unlisted))->toBe([])
        ->and(count(array_unique($stems)))->toBeGreaterThan(25);
});

it('breaks a response whose reference now names a type that requires less', function (bool $sent, bool $read, bool $breaking): void {
    $tag = ['$ref' => '#/components/schemas/Tag'];
    $sparse = ['$ref' => '#/components/schemas/TagSparse'];

    $document = static fn (array $schema): UirDocument => UirDocument::fromArray([
        'openapi' => '3.2.0',
        'info' => ['title' => 'API', 'version' => '1.0.0'],
        'paths' => ['/tags' => ['post' => [
            'operationId' => 'tags.store',
            ...($sent ? ['requestBody' => ['content' => ['application/json' => ['schema' => $schema]]]] : []),
            'responses' => ['200' => ['description' => 'ok'] + ($read ? ['content' => ['application/json' => ['schema' => $schema]]] : [])],
        ]]],
        'components' => ['schemas' => [
            'Tag' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name']],
            'TagSparse' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
        ]],
    ]);

    $codes = array_map(
        static fn (Change $change): string => $change->code.($change->breaking ? '!' : ''),
        (new DocumentDiffer)->diff($document($tag), $document($sparse))->changes,
    );
    sort($codes);

    // The name moving is never the break. What the new type stopped promising is.
    expect($codes)->toBe(['schema.ref-changed', 'schema.required-removed'.($breaking ? '!' : '')]);
})->with([
    'read' => [false, true, true],
    'sent' => [true, false, false],
]);

it('does not call a broken reference repaired a break', function (): void {
    $changes = schemaVerdictChanges(['$ref' => '#/components/schemas/Gone'], ['$ref' => '#/components/schemas/Tag'], sent: true, read: false, shared: false);

    expect(array_filter($changes, static fn (Change $change): bool => $change->code === 'schema.ref-changed' && $change->breaking))->toBe([]);
});
