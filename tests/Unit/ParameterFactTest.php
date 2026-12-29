<?php

declare(strict_types=1);

use Docuccino\Core\Draft\OperationDraft;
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
