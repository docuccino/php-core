<?php

declare(strict_types=1);

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Facts\ApiVersionsReader;
use Docuccino\Core\Facts\ValueReader;
use Docuccino\Core\Pipeline\Assembler;
use Docuccino\Core\Pipeline\DocumentCompiler;
use Docuccino\Core\Pipeline\GenerationResult;
use Docuccino\Core\SpecValidation\Validator;
use Docuccino\Core\Versioning\VersionEdit;

/*
 * An older version of an API is today's document with every later change undone. An adapter in any language says what
 * the changes are, and the core undoes them: here those of the Go example, which has no PHP to ask.
 */

/** @param  array<string, mixed>|null  $versions  the `apiVersions` of the bundle, or none */
$compile = static function (?array $versions, string $version = '2026-01-01'): GenerationResult {
    $bundle = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/docs/design/multi-language/examples/go.json'));
    if ($versions !== null) {
        $bundle->apiVersions = $versions;
    }

    return (new DocumentCompiler(new Assembler('docuccino/go'), new Validator, '0.0.0'))->compileBundle(
        (string) json_encode($bundle, JSON_PRESERVE_ZERO_FRACTION),
        new DocumentConfig('default', $info = ['title' => 'Helpdesk', 'version' => $version], versioning: 'date', raw: ['info' => $info, 'api_version' => []]),
    );
};

/** @return list<string> */
$said = static fn (GenerationResult $result, string $code): array => array_values(array_map(
    static fn (Diagnostic $diagnostic): string => $diagnostic->message,
    array_filter($result->diagnostics, static fn (Diagnostic $diagnostic): bool => $diagnostic->code === $code),
));

/** @param  list<array<string, mixed>>  $edits */
$change = static fn (array $edits, string $since = '2026-06-01', mixed ...$more): array => ['name' => 'changes.RenameSubject', 'since' => $since, ...$more, 'edits' => $edits];

/** What the document publishes of a type of the example. */
$shape = static fn (GenerationResult $result, string $name): array => $result->document->toArray()['components']['schemas'][$name];

$ticket = ['schema' => 'example.com/helpdesk/tickets.Ticket', 'schemaId' => 'go:example.com/helpdesk/tickets.Ticket'];

it('undoes what a Go application says changed since the version of the document', function () use ($compile, $change, $shape, $ticket): void {
    $versions = ['published' => ['2026-01-01', '2026-06-01'], 'changes' => [$change([
        ['edit' => 'responseField.renamed', ...$ticket, 'from' => 'title', 'to' => 'subject'],
        ['edit' => 'responseField.removed', ...$ticket, 'field' => 'state', 'type' => 'tickets.Status', 'typeId' => 'go:example.com/helpdesk/tickets.Status', 'required' => true, 'description' => 'Where it stands.'],
        ['edit' => 'enumValue.added', 'schema' => 'tickets.Status', 'schemaId' => 'go:example.com/helpdesk/tickets.Status', 'value' => 'closed'],
    ], description: 'The title became the subject.')]];

    $older = $compile($versions);
    $newer = $compile($versions, '2026-06-01');

    expect(array_keys($shape($older, 'Ticket')['properties']))->toContain('title', 'state')->not->toContain('subject')
        ->and($shape($older, 'Ticket')['properties']['state'])->toBe(['$ref' => '#/components/schemas/Status', 'description' => 'Where it stands.'])
        ->and($shape($older, 'Ticket')['required'])->toContain('title', 'state')
        ->and($shape($older, 'Status')['enum'])->toBe(['open'])
        ->and($shape($newer, 'Ticket'))->toBe($shape($compile(null, '2026-06-01'), 'Ticket'))
        ->and(json_encode($older->document->toArray()['components']['parameters']))->toContain('"2026-06-01"', 'The title became the subject.')
        ->and(array_filter($older->diagnostics, static fn (Diagnostic $diagnostic): bool => preg_match('/^(versioning|facts|document)\./', $diagnostic->code) === 1))->toBe([]);
});

it('gives a client the links and the header of the older version', function () use ($compile, $change, $ticket): void {
    // The join reads names, so it has to run over the ones this version has.
    $renamed = $change([['edit' => 'responseField.renamed', ...$ticket, 'from' => 'number', 'to' => 'id']]);
    $links = static fn (GenerationResult $result): string => (string) json_encode(array_column(array_merge(...array_map(array_values(...), array_column($result->document->toArray()['paths'], 'post'))), 'links'));
    $header = $compile(null)->document->toArray()['components']['parameters'];

    expect($links($compile(['changes' => [$renamed]])))->not->toContain('$response.body#/id')
        ->and(array_column($header, 'name'))->toBe(['X-Api-Version']);
});

it('says which change it could not read, and leaves the others', function (array $sent, string $problem, int $changes, int $edits) use ($change): void {
    $good = ['edit' => 'operation.added', 'operation' => 'GET /tickets'];
    $sent = ['changes' => [$sent['change'] ?? $change([$sent['edit'], $good]), $change([$good])]];
    $reader = new ValueReader;
    $read = ApiVersionsReader::read(json_decode((string) json_encode($sent)), 'apiVersions', $reader);

    expect($reader->problems()[0] ?? '')->toBe($problem)
        ->and(count($read->changes))->toBe($changes)
        ->and(array_sum(array_map(static fn ($change): int => count($change->edits), $read->changes)))->toBe($edits);
})->with([
    'an edit of no kind' => [['edit' => ['edit' => 'field.moved']], 'apiVersions.changes[0].edits[0].edit is not one this reads, which is '.implode(' or ', array_keys(VersionEdit::KINDS)).'.', 2, 2],
    'an edit that lacks a member' => [['edit' => ['edit' => 'responseField.renamed', 'schema' => 'T', 'from' => 'a']], 'apiVersions.changes[0].edits[0].to is missing.', 2, 2],
    'an edit with a member of another' => [['edit' => ['edit' => 'operation.added', 'operation' => 'GET /a', 'field' => 'a']], 'apiVersions.changes[0].edits[0] has a `field`, which is not read.', 2, 2],
    'a value that is none' => [['edit' => ['edit' => 'enumValue.added', 'schema' => 'T', 'value' => 1.5]], 'apiVersions.changes[0].edits[0].value is not text or a whole number.', 2, 2],
    'a switch that is none' => [['edit' => ['edit' => 'responseField.removed', 'schema' => 'T', 'field' => 'a', 'required' => 'yes']], 'apiVersions.changes[0].edits[0].required is not true or false.', 2, 2],
    'an edit that is no object' => [['edit' => 'operation.added'], 'apiVersions.changes[0].edits[0] is not an object.', 2, 2],
    // Whatever the change says of its scope, more operations than the author meant would be rewritten.
    'a scope it cannot read' => [['change' => ['name' => 'A', 'since' => '1', 'appliesTo' => 'GET /a', 'edits' => []]], 'apiVersions.changes[0].appliesTo is not a list.', 1, 1],
    'a member it does not know' => [['change' => ['name' => 'A', 'since' => '1', 'unless' => 'GET /a', 'edits' => []]], 'apiVersions.changes[0] has a `unless`, which is not read.', 1, 1],
    'no version' => [['change' => ['name' => 'A', 'edits' => []]], 'apiVersions.changes[0].since is missing.', 1, 1],
    'no name' => [['change' => ['since' => '1', 'edits' => []]], 'apiVersions.changes[0].name is not text without control characters.', 1, 1],
    'a change that is no object' => [['change' => 'A'], 'apiVersions.changes[0] is not an object.', 1, 1],
]);

it('reads back every kind of edit as it was written', function (string $kind): void {
    [$required, $optional] = VersionEdit::KINDS[$kind];
    $edit = new VersionEdit($kind, ...array_map(
        static fn (string $member): int|bool|string => match ($member) {
            'value' => 3, 'required' => true, default => "a {$member}"
        },
        array_combine([...$required, ...$optional], [...$required, ...$optional]),
    ));
    $reader = new ValueReader;
    $read = ApiVersionsReader::read(json_decode((string) json_encode(['changes' => [['name' => 'A', 'since' => '1', 'edits' => [$edit->toArray()]]]])), 'apiVersions', $reader);

    expect(array_keys($edit->toArray()))->toBe(['edit', ...$required, ...$optional])
        ->and($reader->problems())->toBe([])
        ->and($read->changes[0]->edits)->toEqual([$edit]);
})->with(array_keys(VersionEdit::KINDS));

it('lists the kinds of edit that the schema of a bundle has', function (): void {
    $schema = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/docs/design/multi-language/facts.schema.json'), true);
    $kinds = [];
    foreach ($schema['$defs']['versionEdit']['oneOf'] as $edit) {
        $members = array_keys($edit['properties']);
        $required = array_slice($edit['required'], 1);
        $kinds[$edit['properties']['edit']['const']] = [$required, array_values(array_diff($members, ['edit', ...$required]))];
    }

    expect($kinds)->toHaveCount(10)->toEqualCanonicalizing(VersionEdit::KINDS)
        ->and(array_map(static fn (string $kind): bool => $kinds[$kind] === VersionEdit::KINDS[$kind], array_keys($kinds)))->not->toContain(false);
});

it('reads no list past its limit', function () use ($change): void {
    $reader = new ValueReader;
    $read = ApiVersionsReader::read(json_decode((string) json_encode(['changes' => array_fill(0, 10_001, $change([]))])), 'apiVersions', $reader);

    expect($read->changes)->toBe([])
        ->and($reader->problems())->toBe(['apiVersions.changes has more than 10000 of them, so none is read.']);
});
