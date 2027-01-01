<?php

declare(strict_types=1);

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Facts\FactsBundle;

/*
 * What an adapter reports is printed in a terminal and can be published, and it comes from another program. So each
 * part is read or named as unread, and none of them can throw, forge a line or fill the build's memory.
 */

/** @param  list<mixed>  $sent */
$read = static fn (mixed $sent): FactsBundle => FactsBundle::read((string) json_encode(['facts' => '0.1',  'adapter' => [], 'packages' => [], 'types' => new stdClass, 'operations' => [], 'diagnostics' => $sent]));

$whole = [
    'severity' => 'warning',
    'code' => 'route.unread',
    'message' => 'The route was not read.',
    'source' => ['file' => 'app/Http/A.go', 'line' => 3, 'symbol' => 'A.show'],
    'routeSignature' => 'GET /links/{link}',
    'help' => "Do this.\nThen that.",
];

it('reads back every part of a diagnostic', function () use ($read, $whole): void {
    $bundle = $read([$whole, ['severity' => 'error', 'code' => 'b', 'message' => 'c']]);

    expect(array_map(static fn (Diagnostic $diagnostic): array => $diagnostic->toArray(), $bundle->diagnostics()))
        ->toBe([$whole, ['severity' => 'error', 'code' => 'b', 'message' => 'c']])
        ->and($bundle->problems())->toBe([]);
});

it('leaves out a diagnostic that says too little, and keeps the one beside it', function (mixed $sent, string $problem) use ($read, $whole): void {
    $bundle = $read([is_array($sent) ? [...$whole, ...$sent] : $sent, $whole]);

    expect($bundle->diagnostics())->toHaveCount(1)
        ->and($bundle->problems())->toBe([$problem]);
})->with([
    'no object' => ['oops', 'diagnostics[0] is not an object.'],
    'another severity' => [['severity' => 'fatal'], 'diagnostics[0].severity is not one this reads, which is error or warning or info or hint.'],
    'an empty code' => [['code' => ''], 'diagnostics[0].code is not text of 1 to 512 characters, none of them a control character.'],
    'a message of nothing' => [['message' => " \n"], 'diagnostics[0].message is not text of 1 to 65536 characters.'],
    'a message of a space that does not break' => [['message' => "\u{A0}"], 'diagnostics[0].message is not text of 1 to 65536 characters.'],
    'a message too long' => [['message' => str_repeat('é', 65_537)], 'diagnostics[0].message is not text of 1 to 65536 characters.'],
]);

it('reads a diagnostic without the part of it that cannot be trusted', function (array $sent, string $lost, string $problem) use ($read, $whole): void {
    $bundle = $read([[...$whole, ...$sent]]);

    expect($bundle->diagnostics()[0]->toArray())->toBe(array_diff_key($whole, [$lost => true]))
        ->and($bundle->problems())->toBe([$problem]);
})->with([
    'a source on this machine' => [['source' => ['file' => '/srv/app/A.go']], 'source', 'diagnostics[0].source.file is not a path inside the project.'],
    'a source that climbs' => [['source' => ['file' => 'app/../../A.go']], 'source', 'diagnostics[0].source.file is not a path inside the project.'],
    'a signature that forges a line' => [['routeSignature' => "GET /a\nok"], 'routeSignature', 'diagnostics[0].routeSignature is not text of 1 to 512 characters, none of them a control character.'],
    'a signature that turns its line around' => [['routeSignature' => "GET /a\u{202E}b"], 'routeSignature', 'diagnostics[0].routeSignature holds characters that change how a line reads.'],
    'help that is no text' => [['help' => 3], 'help', 'diagnostics[0].help is not text of 1 to 65536 characters.'],
    'a member nobody defined' => [['fix' => 'x'], '', 'diagnostics[0] has a `fix`, which is not read.'],
]);

it('prints nothing of a message as it was sent', function () use ($read, $whole): void {
    expect($read([[...$whole, 'message' => "a\x1b[31m\nb"]])->diagnostics()[0]->message)->toBe('a\x1B[31m\x0Ab');
});

it('reads only so many, and says so', function () use ($read, $whole): void {
    $bundle = $read(array_fill(0, 10_002, $whole));

    expect($bundle->diagnostics())->toHaveCount(10_000)
        ->and($bundle->problems())->toBe(['diagnostics has more than 10000, so the rest are not read.'])
        ->and($read('none')->problems())->toBe(['diagnostics is not a list.']);
});
