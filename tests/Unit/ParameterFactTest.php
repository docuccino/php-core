<?php

declare(strict_types=1);

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Extensions\Validation\DeepObjectMembers;
use Docuccino\Core\Facts\ParameterFact;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Patch\Layer;
use Docuccino\Core\Provenance\Source;
use Docuccino\Core\Support\Arr;

/*
 * What each member of a parameter fact publishes. A member that stopped being written would still leave a
 * valid document, so each has a row that names the part of the parameter it answers for.
 */

/** @param  array<string, mixed>  $members */
$fact = static fn (array $members = []): ParameterFact => new ParameterFact(...[
    'in' => 'query',
    'name' => 'token',
    'schema' => ['type' => 'string'],
    'required' => true,
    'by' => Contribution::integration('links'),
    ...$members,
]);

$published = static function (ParameterFact $fact, ?Closure $also = null): array {
    $operation = new OperationDraft;
    $operation->state($fact);
    if ($also !== null) {
        $also($operation);
    }

    return $operation->freeze()->toArray()['parameters'][0];
};

it('publishes each member where a reader of the document looks for it', function (array $members, array $path, mixed $expected) use ($fact, $published): void {
    expect(Arr::valueAt($published($fact($members)), $path))->toBe($expected);
})->with([
    'its location' => [[], ['in'], 'query'],
    'its name' => [['name' => 'filter[a]'], ['name'], 'filter[a]'],
    'a required one' => [['required' => true], ['required'], true],
    'one that may be left out' => [['required' => false], ['required'], false],
    'text' => [['schema' => ['type' => 'string']], ['schema', 'type'], 'string'],
    'a whole number' => [['schema' => ['type' => 'integer']], ['schema', 'type'], 'integer'],
    'a description' => [['description' => 'The token.'], ['description'], 'The token.'],
    'no description' => [[], ['description'], null],
    'a default' => [['schema' => ['type' => 'integer'], 'default' => 30], ['schema', 'default'], 30],
    'a default of 0' => [['schema' => ['type' => 'integer'], 'default' => 0], ['schema', 'default'], 0],
    'no default' => [['schema' => ['type' => 'integer', 'minimum' => 1]], ['schema', 'default'], null],
    'a lower bound' => [['schema' => ['type' => 'integer', 'minimum' => 1]], ['schema', 'minimum'], 1],
    'a lower bound of 0' => [['schema' => ['type' => 'integer', 'minimum' => 0]], ['schema', 'minimum'], 0],
    'no lower bound' => [['schema' => ['type' => 'integer', 'maximum' => 5]], ['schema', 'minimum'], null],
    'an upper bound' => [['schema' => ['type' => 'integer', 'maximum' => 100]], ['schema', 'maximum'], 100],
    'an upper bound of 0' => [['schema' => ['type' => 'integer', 'maximum' => 0]], ['schema', 'maximum'], 0],
    'no upper bound' => [['schema' => ['type' => 'integer', 'minimum' => 1]], ['schema', 'maximum'], null],
    'values with a comma between them' => [['schema' => ['type' => 'array'], 'commaSeparated' => true], ['style'], 'form'],
    'and those in one value, not one each' => [['schema' => ['type' => 'array'], 'commaSeparated' => true], ['explode'], false],
    'a note and no description' => [['notes' => ['Send it whole.']], ['description'], 'Send it whole.'],
]);

it('records who said it, at which layer and where', function () use ($fact, $published): void {
    $by = new Contribution(Layer::Docblock, 'docblock', new Source('app/Links.php', 12, 'App\Links::show'));
    $record = $published($fact(['by' => $by, 'description' => 'The token.']))['x-docuccino']['provenance'][0];

    expect($record['producer'])->toBe('docblock')
        ->and($record['layer'])->toBe('docblock')
        ->and($record['fields'])->toBe(['description', 'required'])
        ->and($record['source'])->toBe(['file' => 'app/Links.php', 'line' => 12, 'symbol' => 'App\Links::show']);
});

/** A note is true whatever the description says: said once where the fact's own prose says it, kept where that is replaced. */
it('keeps a note under a description written over the fact\'s own', function (string $own, ?string $over, string $expected) use ($fact, $published): void {
    $description = $published(
        $fact(['description' => $own, 'notes' => ['Send it whole.']]),
        $over === null ? null : static fn (OperationDraft $operation) => $operation->parameter('query', 'token')->setDescription($over, Contribution::attribute()),
    )['description'];

    expect(preg_replace('/\s+/', ' ', $description))->toBe($expected);
})->with([
    'its own description, which says it' => ['The token. Send it whole.', null, 'The token. Send it whole.'],
    'its own description, which does not' => ['The token.', null, 'The token. Send it whole.'],
    'an author\'s description' => ['The token. Send it whole.', 'My token.', 'My token. Send it whole.'],
]);

/** What was found adds up, and what an author declares takes the place of it. */
it('adds what is found, and replaces it with what is declared', function (Contribution $by, array $schema): void {
    $operation = new OperationDraft;
    $operation->state(new ParameterFact('query', 'a', ['type' => 'object', 'additionalProperties' => ['type' => 'string']], null, Contribution::fallback()));
    $operation->state(new ParameterFact('query', 'a', ['type' => 'string'], null, $by));
    $published = $operation->freeze()->toArray()['parameters'][0]['schema'];
    unset($published['x-docuccino']);

    expect($published)->toBe($schema);
})->with([
    'found' => [Contribution::integration('links'), ['type' => 'string', 'additionalProperties' => ['type' => 'string']]],
    'declared' => [Contribution::attribute(), ['type' => 'string']],
]);

/**
 * One set of facts and both ways to publish it. On the wire a key is `filter[a]=…` in either; OpenAPI says that of
 * the whole object and never of the key, which is why an object has no place for a separator.
 */
$grouped = static function (string $filters) use ($fact): array {
    $operation = new OperationDraft(new RepresentationPolicy(filterStyle: $filters));
    foreach ([
        $fact(['name' => 'filter', 'schema' => null, 'required' => false, 'description' => 'Filters.', 'group' => true]),
        $fact(['name' => 'a', 'required' => false, 'description' => 'Of a. Once.', 'notes' => ['Once.'], 'example' => 'x', 'default' => 'y', 'format' => 'uuid', 'memberOf' => 'filter']),
        $fact(['name' => 'b', 'schema' => ['type' => 'array', 'items' => ['type' => 'string']], 'commaSeparated' => true, 'memberOf' => 'filter']),
        $fact(['name' => '_', 'required' => false, 'memberOf' => 'fields', 'keyOptional' => true]),
        $fact(['name' => 'posts', 'required' => false, 'memberOf' => 'fields', 'keyOptional' => false]),
        new ParameterFact('query', 'filter[a]', null, null, Contribution::attribute(), 'Of the author.'),
    ] as $each) {
        $operation->state($each);
    }
    $strip = static function (array $node) use (&$strip): array {
        unset($node['x-docuccino']);

        return array_map(static fn (mixed $value): mixed => is_array($value) ? $strip($value) : $value, $node);
    };
    $byName = [];
    foreach (json_decode((string) json_encode($operation->freeze()->toArray()['parameters']), true) as $parameter) {
        $byName[$parameter['name']] = $strip($parameter);
    }

    return $byName;
};

it('publishes each key as a parameter of its own', function () use ($grouped): void {
    $text = ['type' => 'string'];

    expect($grouped('bracketed'))->toEqual([
        'filter[a]' => ['name' => 'filter[a]', 'in' => 'query', 'description' => "Of the author.\n\nOnce.", 'required' => false, 'example' => 'x', 'schema' => [...$text, 'format' => 'uuid', 'default' => 'y']],
        'filter[b]' => ['name' => 'filter[b]', 'in' => 'query', 'required' => true, 'style' => 'form', 'explode' => false, 'schema' => ['type' => 'array', 'items' => $text]],
        // The key may be left out, and this is the shorter way to send it.
        'fields' => ['name' => 'fields', 'in' => 'query', 'required' => false, 'schema' => $text],
        'fields[posts]' => ['name' => 'fields[posts]', 'in' => 'query', 'required' => false, 'schema' => $text],
    ]);
});

it('publishes every key in one object', function () use ($grouped): void {
    $text = ['type' => 'string'];
    $sent = ['in' => 'query', 'style' => 'deepObject', 'explode' => true];

    expect($grouped('deepObject'))->toEqual([
        'filter' => [
            ...$sent,
            'name' => 'filter',
            'description' => 'Filters.',
            // Required, since a request has to send `b` in it.
            'required' => true,
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'a' => [...$text, 'format' => 'uuid', 'description' => "Of the author.\n\nOnce.", 'example' => 'x', 'default' => 'y'],
                    'b' => ['type' => 'array', 'items' => $text],
                ],
                'required' => ['b'],
            ],
        ],
        'fields' => [...$sent, 'name' => 'fields', 'schema' => ['type' => 'object', 'properties' => ['_' => $text, 'posts' => $text]]],
    ]);
});

/** A key is optional already, so finding that it is must not stand in the way of a rule that requires it. */
it('lets a rule require a key that was found to be optional', function () use ($fact): void {
    $operation = new OperationDraft(new RepresentationPolicy(filterStyle: 'deepObject'));
    $operation->state($fact(['name' => 'a', 'required' => false, 'memberOf' => 'filter']));
    $members = new DeepObjectMembers($operation);
    $members->stateRequired('filter[a]', true);
    $members->flush(Contribution::integration('rules'));

    expect($operation->freeze()->toArray()['parameters'][0]['schema']['required'])->toBe(['a']);
});

it('says where a key is published, in either layout', function (string $filters, string $parameter) use ($fact): void {
    $operation = new OperationDraft(new RepresentationPolicy(filterStyle: $filters));
    $operation->state($fact(['name' => 'a', 'memberOf' => 'filter']));

    expect($operation->memberSchema('filter', 'a')?->resolvedField('type'))->toBe('string')
        ->and($operation->memberSchema('filter', 'b'))->toBeNull()
        ->and($operation->memberSchema('other', 'a'))->toBeNull()
        ->and($operation->parameterKeys())->toBe(["query:{$parameter}"]);
})->with([
    'a parameter of its own' => ['bracketed', 'filter[a]'],
    'in one object' => ['deepObject', 'filter'],
]);

/** An SDK needs an identifier for `-a`. A fact need not know that, unless the application has a name for it already. */
it('names the values of a closed list as the document is set to', function (string $naming, array $schema, bool $declared, array $expected) use ($fact): void {
    $operation = new OperationDraft(new RepresentationPolicy(enumNaming: $naming));
    $operation->state($fact(['schema' => $schema, 'by' => $declared ? Contribution::attribute() : Contribution::integration('links')]));
    $published = $operation->freeze()->toArray()['parameters'][0]['schema'];

    expect(array_intersect_key($published['items'] ?? $published, ['x-enum-varnames' => 1, 'x-enumNames' => 1]))->toBe($expected);
})->with(static function (): array {
    $list = ['type' => 'string', 'enum' => ['a', '-a']];
    $own = [...$list, 'x-enum-varnames' => ['Up', 'Down'], 'x-enumNames' => ['Up', 'Down']];

    return [
        'both ways' => ['names', $list, false, ['x-enum-varnames' => ['A', 'ADesc'], 'x-enumNames' => ['A', 'ADesc']]],
        'the values in a list' => ['names', ['type' => 'array', 'items' => $list], false, ['x-enum-varnames' => ['A', 'ADesc'], 'x-enumNames' => ['A', 'ADesc']]],
        'one way' => ['x-enumNames', $list, false, ['x-enumNames' => ['A', 'ADesc']]],
        'no way' => ['none', $list, false, []],
        'by names the application has' => ['x-enum-varnames', $own, false, ['x-enum-varnames' => ['Up', 'Down']]],
        'by no name, though it has some' => ['none', $own, false, []],
        'numbers, which make no name' => ['names', ['type' => 'integer', 'enum' => [1, 2]], false, []],
        'as an author wrote it' => ['names', $list, true, []],
    ];
});

it('keeps everything it says when it is given another schema', function (): void {
    $fact = new ParameterFact('query', 'status', ['type' => 'string'], true, Contribution::integration('links'), 'Why', ['Note'], 'open', 'uuid', 'closed', ['min'], true, ['key' => 'slug'], true, true, 'filter', true, true);
    foreach ((new ReflectionMethod(ParameterFact::class, '__construct'))->getParameters() as $parameter) {
        // One left at its default here would be lost without this noticing.
        expect($fact->{$parameter->getName()})->not->toBe($parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null, $parameter->getName());
    }

    expect(get_object_vars($fact->withSchemas(['' => ['type' => 'integer']])))->toBe([...get_object_vars($fact), 'schema' => ['type' => 'integer']]);
});
