<?php

declare(strict_types=1);

use Docuccino\Core\Packs\EcmaPattern;
use Docuccino\Core\Packs\Pack;
use Docuccino\Core\Packs\PackFile;
use Docuccino\Core\Packs\PackOrigin;
use Docuccino\Core\Packs\PackReader;
use Docuccino\Core\Packs\PackSchema;

/*
 * A pack is data from someone else: what is wrong in one is said by file, line and key, and nothing in it is
 * run, fetched or half used.
 */
beforeEach(function (): void {
    $this->directory = temporaryDirectory('pack-reader');
    $this->read = function (string $text, string $name = 'pack.yaml'): array {
        file_put_contents($this->directory.'/'.$name, $text);
        [$pack, $diagnostics] = (new PackReader)->read(new PackFile($this->directory.'/'.$name, 'docs/'.$name, PackOrigin::Project));

        return [$pack, array_map(static fn ($d): array => [$d->source?->line, $d->message], $diagnostics), $diagnostics];
    };
});

afterEach(fn () => removeTemporaryDirectory($this->directory));

it('reads a whole pack', function (): void {
    [$pack, $problems] = ($this->read)(<<<'YAML'
        pack: 1
        name: acme-iban
        when: { package: acme/iban, from: "2.0", below: "3.0" }
        constraints:
          \Acme\Iban\Rules\Iban:
            description: An IBAN.
            schema: { type: string, minLength: 15 }
          words:
            schema: { maxLength: { $arg: 0 } }
        errors:
          Acme\Iban\Unreachable:
            status: 503
            component: BankUnreachable
            schema:
              type: object
              required: [message]
              properties: { message: { type: string } }
        YAML);

    expect($problems)->toBe([])
        ->and($pack)->toBeInstanceOf(Pack::class)
        ->and($pack->name)->toBe('acme-iban')
        ->and($pack->when)->toBe(['package' => 'acme/iban', 'from' => '2.0', 'below' => '3.0'])
        // The backslash some write in front of a class is not part of its name.
        ->and(array_keys($pack->constraints))->toBe(['Acme\Iban\Rules\Iban', 'words'])
        ->and($pack->constraints['words'])->toBe(['schema' => ['maxLength' => ['$arg' => 0]]])
        ->and($pack->errors['Acme\Iban\Unreachable']['status'])->toBe(503)
        ->and($pack->lines['/errors/Acme\Iban\Unreachable'])->toBe(11);
});

it('reads the same pack from JSON', function (): void {
    [$pack, $problems] = ($this->read)('{"pack": 1, "name": "a", "constraints": {"App\\\\Iban": {"schema": {"type": "string"}}}}', 'pack.json');

    expect($problems)->toBe([])->and($pack->constraints)->toBe(['App\Iban' => ['schema' => ['type' => 'string']]]);
});

/** The keywords a constraint may use, off the schema itself, so a keyword added there needs a row here. */
it('accepts a value for every keyword a constraint may use', function (string $keyword, mixed $value): void {
    [$pack, $problems] = ($this->read)(json_encode(['pack' => 1, 'name' => 'a', 'constraints' => ['App\Rule' => ['schema' => [$keyword => $value]]]], JSON_THROW_ON_ERROR), 'pack.json');

    expect($problems)->toBe([])->and($pack->constraints['App\Rule']['schema'])->toBe([$keyword => $value]);
})->with('pack constraint keywords');

dataset('pack constraint keywords', [
    'type' => ['type', 'string'],
    'format' => ['format', 'iban'],
    'pattern' => ['pattern', '^[A-Z?+]{2}$'],
    'enum' => ['enum', ['a', 1, true]],
    'minLength' => ['minLength', 1],
    'maxLength' => ['maxLength', 1],
    'minItems' => ['minItems', 1],
    'maxItems' => ['maxItems', 1],
    'minimum' => ['minimum', -1.5],
    'maximum' => ['maximum', 1],
    'exclusiveMinimum' => ['exclusiveMinimum', 0],
    'exclusiveMaximum' => ['exclusiveMaximum', 1],
]);

it('has a row for every constraint keyword the schema admits', function (): void {
    $schema = json_decode((string) file_get_contents(PackSchema::path()), true, flags: JSON_THROW_ON_ERROR);
    $rows = ['type', 'format', 'pattern', 'enum', 'minLength', 'maxLength', 'minItems', 'maxItems', 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum'];

    expect($schema['$id'])->toBe(PackSchema::ID)
        ->and(array_keys($schema['$defs']['constraint']['properties']))->toEqualCanonicalizing($rows);
});

it('names the line and the key of what is wrong', function (string $body, int $line, string $says): void {
    [$pack, $problems] = ($this->read)("pack: 1\nname: a\n".$body);

    expect($pack)->toBeNull()
        ->and($problems)->toHaveCount(1)
        ->and($problems[0][0])->toBe($line)
        ->and($problems[0][1])->toStartWith('Skipped pack docs/pack.yaml: ')
        ->and($problems[0][1])->toContain($says);
})->with([
    'a part packs cannot describe yet, types' => ["types:\n  App\\Money: {}\n", 3, 'types: packs cannot describe types yet'],
    'middleware by a name no class could have' => ["middleware:\n  role.admin: { denied: App\\No }\n", 4, 'not by its alias'],
    'middleware that says nothing' => ["middleware:\n  App\\Role: {}\n", 4, 'middleware > App\Role: '],
    'a grant there is no word for' => ["middleware:\n  App\\Role:\n    requires: { grant: permision, match: any, values: \$args }\n", 5, 'requires > grant: write permission, role'],
    'a misspelled $args' => ["middleware:\n  App\\Role:\n    requires: { grant: role, match: any, values: \$arg }\n", 5, 'values: write $args for every argument'],
    'an argument by name' => ["middleware:\n  App\\Role:\n    requires: { grant: role, match: any, values: { \$arg: role } }\n", 5, 'give the position of the argument'],
    'all of several roles' => ["middleware:\n  App\\Role:\n    requires: { grant: role, match: all, values: \$args }\n", 5, 'match: write any'],
    'a realm for a token ability' => ["middleware:\n  App\\Role:\n    requires: { grant: tokenAbility, match: all, values: \$args, realm: web }\n", 5, 'a tokenAbility has no realm'],
    'a guest error alone' => ["middleware:\n  App\\Role:\n    requires: { grant: role, match: any, values: \$args }\n    guest: App\\No\n", 4, "'denied' property is required"],
    'an alias of its own' => ["middleware:\n  App\\Role:\n    alias: role\n    denied: 403\n", 5, 'alias: packs have no such key here'],
    'a value of two lines' => ["middleware:\n  App\\Role:\n    requires: { grant: role, match: any, values: [\"a\\nb\"] }\n    denied: 403\n", 5, 'values > 0: write one line of text, at most 200 characters'],
    'a value that turns the text around' => ["middleware:\n  App\\Role:\n    requires: { grant: role, match: any, values: [\"a\\u202Eb\"] }\n    denied: 403\n", 5, 'values > 0: write one line of text'],
    'a value with space around it' => ["middleware:\n  App\\Role:\n    requires: { grant: role, match: any, values: [' a'] }\n    denied: 403\n", 5, 'values > 0: write one line of text'],
    'a realm of two lines' => ["middleware:\n  App\\Role:\n    requires: { grant: role, match: any, values: [a], realm: \"a\\nb\" }\n    denied: 403\n", 5, 'realm: write one line of text'],
    'a realm far too long' => ["middleware:\n  App\\Role:\n    requires: { grant: role, match: any, values: [a], realm: ".str_repeat('x', 201)." }\n    denied: 403\n", 5, 'realm: write one line of text'],
    'a status that is no refusal' => ["middleware:\n  App\\Role:\n    denied: 200\n", 5, 'denied: write a status from 400 to 599'],
    'an error that is no class name' => ["middleware:\n  App\\Role:\n    denied: not a class\n", 5, 'denied: write a status from 400 to 599'],
    'one middleware written twice' => ["middleware:\n  App\\Role: { denied: 403 }\n  \\app\\role: { denied: 403 }\n", 5, 'written twice'],
    'an unknown key' => ["rules: {}\n", 3, 'rules: packs have no such key here'],
    'a version YAML read as a number' => ["when: { package: a/b, from: 1.10 }\n", 3, 'when > from: write a version in quotes'],
    'a package composer could not name' => ["when: { package: iban }\n", 3, 'when > package: write a package as composer names it'],
    'a misspelled type' => ["constraints:\n  App\\Iban:\n    schema:\n      type: strin\n", 6, 'constraints > App\Iban > schema > type: write string'],
    'a keyword no constraint has' => ["constraints:\n  App\\Iban:\n    schema:\n      properties: {}\n", 6, 'schema > properties: packs have no such key here'],
    'a remote reference' => ["errors:\n  App\\Gone:\n    status: 410\n    schema:\n      \$ref: https://example.com/x.json\n", 7, 'schema > $ref: packs have no such key here'],
    'a remote reference further down' => ["errors:\n  App\\Gone:\n    status: 410\n    schema:\n      properties:\n        a: { \$ref: file.json }\n", 8, '$ref: packs have no such key here'],
    'an impossible status' => ["errors:\n  App\\Gone:\n    status: 700\n", 5, 'status: '],
    'a component with no body to name' => ["errors:\n  App\\Gone: { status: 410, component: Gone }\n", 4, "'schema' property is required"],
    'a component no key could carry' => ["errors:\n  App\\Gone: { status: 410, component: 'a b', schema: { type: object } }\n", 4, 'component: '],
    'a class with no namespace' => ["constraints:\n  Iban: { schema: { type: string } }\n", 4, 'names no rule'],
    'an error that is no class' => ["errors:\n  not a class: { status: 410 }\n", 4, 'no class name'],
    'one class written twice' => ["constraints:\n  App\\Iban: { schema: { type: string } }\n  \\App\\Iban: { schema: { type: string } }\n", 5, 'written twice'],
    'limits the wrong way round' => ["constraints:\n  App\\Iban: { schema: { minLength: 5, maxLength: 3 } }\n", 4, 'above maxLength'],
    'a position for a class' => ["constraints:\n  App\\Iban: { schema: { maxLength: { \$arg: 0 } } }\n", 4, 'name a constructor parameter'],
    'a name for a rule string' => ["constraints:\n  words: { schema: { maxLength: { \$arg: max } } }\n", 4, 'give the position'],
    'a negative position' => ["constraints:\n  words: { schema: { maxLength: { \$arg: -1 } } }\n", 4, 'give the position'],
    'a list from a rule string' => ["constraints:\n  words: { schema: { enum: { \$arg: 0 } } }\n", 4, 'never a list'],
    'an argument for a keyword that takes none' => ["constraints:\n  App\\Iban: { schema: { pattern: { \$arg: regex } } }\n", 4, 'pattern: '],
    'a pattern in PHP delimiters' => ["constraints:\n  App\\Iban: { schema: { pattern: '/^[A-Z]+$/i' } }\n", 4, 'without the slashes'],
    'a pattern that does not compile' => ["constraints:\n  App\\Iban: { schema: { pattern: '(' } }\n", 4, 'no regular expression'],
    'a pattern only PHP reads' => ["constraints:\n  App\\Iban: { schema: { pattern: '\\A[a-z]++\\z' } }\n", 4, 'no regular expression'],
    'a possessive count' => ["constraints:\n  App\\Iban: { schema: { pattern: '^\\p{L}{2}+$' } }\n", 4, 'no regular expression'],
    'a POSIX class' => ["constraints:\n  App\\Iban: { schema: { pattern: '^[[:alpha:]]+$' } }\n", 4, 'no regular expression'],
    'a pattern deep in an error body' => ["errors:\n  App\\Gone:\n    status: 410\n    schema: { properties: { a: { items: { pattern: '(?i)a' } } } }\n", 6, 'no regular expression'],
]);

it('publishes a pattern as it was written', function (string $written): void {
    [$pack, $problems] = ($this->read)(json_encode(['pack' => 1, 'name' => 'a',
        'constraints' => ['App\Rule' => ['schema' => ['pattern' => $written]]],
        // `pattern` as the name of a property is no expression.
        'errors' => ['App\Gone' => ['status' => 410, 'schema' => ['properties' => ['pattern' => ['pattern' => $written]]]]],
    ], JSON_THROW_ON_ERROR), 'pack.json');

    expect($problems)->toBe([])
        ->and($pack->constraints['App\Rule']['schema']['pattern'])->toBe($written)
        ->and($pack->errors['App\Gone']['schema']['properties']['pattern']['pattern'])->toBe($written);
})->with([['^.+@.+$'], ['^\p{L}+$'], ['^(?=.*\d)(?<code>[A-Z]+)$'], ['cost\$/']]);

it('refuses a pattern over the length it may have before reading it', function (string $slot): void {
    $schema = ['pattern' => str_repeat('(', 100_000)];
    $entry = $slot === 'errors' ? ['status' => 410, 'schema' => $schema] : ['schema' => $schema];
    [$pack, $problems] = ($this->read)(json_encode(['pack' => 1, 'name' => 'a', $slot => ['App\Gone' => $entry]], JSON_THROW_ON_ERROR), 'pack.json');

    // One problem, the length: had the pattern been read, its open groups would be another.
    expect($pack)->toBeNull()
        ->and($problems)->toHaveCount(1)
        ->and($problems[0][1])->toContain('1000')->not->toContain('close every group')
        // Its reader is a loop, so the length is no danger to it either.
        ->and(EcmaPattern::advice($schema['pattern']))->toContain('close every group');
})->with(['constraints', 'errors']);

/**
 * An editor checks a pack by the published schema, so what the two make of a file has to be the same. Each
 * row states the answer itself, and the last list is all the reader refuses that JSON Schema cannot state.
 */
it('agrees with the published schema about names and arguments', function (string $slot, string $key, mixed $argument, bool $reads, string $keyword = 'maxLength'): void {
    $entry = $slot === 'errors' ? ['status' => 410] : ['schema' => [$keyword => $argument === null ? 5 : ['$arg' => $argument]]];
    $text = json_encode(['pack' => 1, 'name' => 'a', $slot => [$key => $entry]], JSON_THROW_ON_ERROR);

    expect(PackSchema::findings(json_decode($text)) === [])->toBe($reads)
        ->and(($this->read)($text, 'pack.json')[0] !== null)->toBe($reads);
})->with([
    'a class' => ['constraints', 'App\Iban', null, true],
    'a class from the root' => ['constraints', '\App\Iban', null, true],
    'a class with no namespace, from the root' => ['constraints', '\Iban', null, true],
    'a class in another script' => ['constraints', 'App\Überweisung', null, true],
    'a rule string' => ['constraints', 'iban_code', null, true],
    'a bare class' => ['constraints', 'Iban', null, false],
    'a class ending in a backslash' => ['constraints', 'App\\', null, false],
    'an empty segment' => ['constraints', 'App\\\\Iban', null, false],
    'a segment that starts with a digit' => ['constraints', 'App\1ban', null, false],
    'a name with a space' => ['constraints', 'iban code', null, false],
    'an empty name' => ['constraints', '', null, false],
    'a parameter by name' => ['constraints', 'App\Iban', 'max', true],
    'a parameter with its dollar sign' => ['constraints', 'App\Iban', '$max', false],
    'a class, by position' => ['constraints', 'App\Iban', 0, false],
    'a class, by nothing' => ['constraints', 'App\Iban', '', false],
    'a class, by yes or no' => ['constraints', 'App\Iban', true, false],
    'a list by name' => ['constraints', 'App\Iban', 'allowed', true, 'enum'],
    'a parameter by position' => ['constraints', 'iban', 0, true],
    'before the first position' => ['constraints', 'iban', -1, false],
    'between two positions' => ['constraints', 'iban', 0.5, false],
    'a rule string, by name' => ['constraints', 'iban', 'max', false],
    'a list by position' => ['constraints', 'iban', 0, false, 'enum'],
    'an exception' => ['errors', 'App\Gone', null, true],
    'an exception with no namespace' => ['errors', 'Exception', null, true],
    'an exception that is no name' => ['errors', 'not a class', null, false],
    'an exception ending in a backslash' => ['errors', 'App\\', null, false],
]);

it('refuses beyond the schema only what no schema can state', function (array $schemas): void {
    $text = json_encode(['pack' => 1, 'name' => 'a', 'constraints' => $schemas], JSON_THROW_ON_ERROR);

    expect(PackSchema::findings(json_decode($text)))->toBe([])->and(($this->read)($text, 'pack.json')[0])->toBeNull();
})->with([
    'one class in two spellings' => [['App\Iban' => ['schema' => ['minLength' => 1]], '\app\iban' => ['schema' => ['minLength' => 1]]]],
    'limits the wrong way round' => [['App\Iban' => ['schema' => ['minimum' => 5, 'maximum' => 3]]]],
    'a pattern ECMA-262 has no reading for' => [['App\Iban' => ['schema' => ['pattern' => '^[[:alpha:]]+$']]]],
]);

it('says which formats it reads when the version is another', function (): void {
    [$pack, $problems] = ($this->read)("pack: 2\nname: a\n");

    expect($pack)->toBeNull()->and($problems)->toBe([[1, 'Skipped pack docs/pack.yaml: pack: this version reads format 1, written pack: 1.']]);
});

it('refuses a file that is no plain data, and says no path of this machine', function (string $text, string $name): void {
    [$pack, , $diagnostics] = ($this->read)($text, $name);

    expect($pack)->toBeNull()
        ->and($diagnostics)->toHaveCount(1)
        ->and($diagnostics[0]->code)->toBe('pack.invalid')
        ->and($diagnostics[0]->message.$diagnostics[0]->help)->not->toContain($this->directory);
})->with([
    'a PHP object' => ["pack: 1\nname: !php/object 'O:8:\"stdClass\":0:{}'\n", 'pack.yaml'],
    'a PHP constant' => ["pack: 1\nname: !php/const PHP_VERSION\n", 'pack.yaml'],
    'an unknown tag' => ["pack: 1\nname: !include other.yaml\n", 'pack.yaml'],
    'a list' => ['- 1', 'pack.yaml'],
    'nothing' => ['', 'pack.yaml'],
    'bytes that are no text' => ["pack: 1\nname: \xff\n", 'pack.yaml'],
    'a key twice' => ["pack: 1\nname: a\nname: b\n", 'pack.yaml'],
    'broken JSON' => ['{"pack": 1,', 'pack.json'],
    'PHP by its extension' => ['<?php return [];', 'pack.php'],
    'nesting without end' => ['{"a":'.str_repeat('[', 400).str_repeat(']', 400).'}', 'pack.json'],
    'aliases that multiply' => ["a: &a [x,x,x,x,x,x,x,x,x]\nb: &b [*a,*a,*a,*a,*a,*a,*a,*a,*a]\nc: &c [*b,*b,*b,*b,*b,*b,*b,*b,*b]\nd: &d [*c,*c,*c,*c,*c,*c,*c,*c,*c]\ne: [*d,*d,*d,*d,*d,*d,*d,*d,*d]\n", 'pack.yaml'],
    'more bytes than a pack has' => ["pack: 1\nname: a\n#".str_repeat('x', PackReader::MAX_BYTES), 'pack.yaml'],
]);

it('says so when the file cannot be read', function (): void {
    [$pack, $diagnostics] = (new PackReader)->read(new PackFile($this->directory, 'docs/pack.yaml', PackOrigin::Project));
    [$gone] = (new PackReader)->read(new PackFile($this->directory.'/gone.yaml', 'docs/gone.yaml', PackOrigin::Project));

    expect($pack)->toBeNull()->and($gone)->toBeNull()->and($diagnostics)->toHaveCount(1);
});
