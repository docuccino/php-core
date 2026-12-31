<?php

declare(strict_types=1);

use Docuccino\Core\Diagnostics\DiagnosticCollector;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Context\DocumentContext;
use Docuccino\Core\Extensions\Document\UirDocumentDraft;
use Docuccino\Core\Lint\SensitiveFieldLint;
use Docuccino\Core\Lint\SensitiveFieldLintOptions;
use Docuccino\Core\SpecValidation\OpenApiMetaSchema;

/**
 * The data-leakage lint is core + framework-agnostic. Dataset coverage over EVERY heuristic entry,
 * plus the non-sensitive no-match contract, the per-property safelist (name + pointer), the
 * off-switch, and table extensibility — the binding coverage standard for a mapping table.
 */
function lintFindings(array $document, ?SensitiveFieldLintOptions $options = null): array
{
    $collector = new DiagnosticCollector;
    $context = new DocumentContext(new DocumentConfig(key: 'd', info: ['title' => 'T', 'version' => '1']), 'doc:d', $collector);

    (new SensitiveFieldLint($options ?? new SensitiveFieldLintOptions))->transform(new UirDocumentDraft($document), $context);

    return $collector->all();
}

function schemaWith(string $property): array
{
    return ['components' => ['schemas' => ['Model' => ['type' => 'object', 'properties' => [$property => ['type' => 'string']]]]]];
}

it('warns on each sensitive property-name shape with its label and pointer', function (string $name, string $label): void {
    $findings = lintFindings(schemaWith($name));

    expect($findings)->toHaveCount(1);
    expect($findings[0]->severity)->toBe(Severity::Warning)
        ->and($findings[0]->code)->toBe('lint.data-leakage')
        ->and($findings[0]->message)->toContain($label)
        ->and($findings[0]->message)->toContain('/components/schemas/Model/properties/'.$name);
})->with([
    'password' => ['password', 'a password'],
    'passwd' => ['passwd', 'a password'],
    'camel password' => ['userPassword', 'a password'],
    'secret' => ['secret', 'a secret'],
    'api_key' => ['api_key', 'an API key'],
    'api_secret' => ['api_secret', 'an API secret'],
    'client_secret' => ['client_secret', 'a client secret'],
    'private_key' => ['private_key', 'a private key'],
    'access_token' => ['access_token', 'an access token'],
    'refresh_token' => ['refresh_token', 'a refresh token'],
    'remember_token' => ['remember_token', 'a remember-me token'],
    'token' => ['token', 'a token'],
    'internal_id' => ['internal_id', 'an internal identifier'],
    'ssn' => ['ssn', 'a social-security number'],
    'credit_card' => ['credit_card', 'a credit-card number'],
    'card_number' => ['card_number', 'a card number'],
    'cvv' => ['cvv', 'a card verification value'],
]);

it('does not warn on ordinary property names', function (string $name): void {
    expect(lintFindings(schemaWith($name)))->toBe([]);
})->with(['id', 'name', 'email', 'title', 'status', 'created_at', 'internal']);

it('prints the bare RFC 6901 pointer, the one spelling every message uses', function (): void {
    // `#` is URI-fragment syntax rather than pointer syntax, and nothing ever resolves a safelist entry
    // as a `$ref`, so one fact gets one spelling across every producer of one.
    $name = lintFindings(schemaWith('password'))[0];
    $value = lintFindings(schemaWithExample('AKIAIOSFODNN7EXAMPLE'))[0];

    expect($name->message)->toContain('(/components/schemas/Model/properties/password)')
        ->and($name->message)->not->toContain('#/')
        ->and($value->message)->toContain('at /components/schemas/Model/example/type ')
        ->and($value->message)->not->toContain('#/');
});

it('silences a property by name and by JSON pointer via the safelist', function (string $allowEntry): void {
    $options = new SensitiveFieldLintOptions(allow: [$allowEntry]);

    expect(lintFindings(schemaWith('password'), $options))->toBe([]);
})->with([
    'by name' => ['password'],
    'by pointer' => ['/components/schemas/Model/properties/password'],
    // Every message prints the bare pointer, but a `$ref` in the emitted document spells the same path
    // as a URI fragment, so that is the form an author reaches for as often as not.
    'by pointer written as a fragment' => ['#/components/schemas/Model/properties/password'],
]);

it('reports nothing when disabled', function (): void {
    expect(lintFindings(schemaWith('password'), new SensitiveFieldLintOptions(enabled: false)))->toBe([]);
});

it('honours an extended heuristics table', function (): void {
    $options = (new SensitiveFieldLintOptions)->withPatterns(['pincode' => 'a PIN']);

    $findings = lintFindings(schemaWith('pin_code'), $options);
    expect($findings)->toHaveCount(1)
        ->and($findings[0]->message)->toContain('a PIN');
});

it('scans inline schemas, not only components', function (): void {
    $document = ['paths' => ['/x' => ['post' => ['requestBody' => ['content' => ['application/json' => [
        'schema' => ['type' => 'object', 'properties' => ['api_key' => ['type' => 'string']]],
    ]]]]]]];

    $findings = lintFindings($document);
    expect($findings)->toHaveCount(1)
        ->and($findings[0]->message)->toContain('an API key');
});

/** A workflow that takes a password and sends an API key in the query, beside $paths. */
function workflowTaking(array $password, array $paths = []): array
{
    return ['paths' => $paths, 'x-docuccino' => ['workflows' => [[
        'id' => 'sign-in',
        'inputs' => ['type' => 'object', 'properties' => ['password' => $password, 'account' => ['type' => 'object', 'properties' => ['token' => ['type' => 'string']]]]],
        'steps' => [['id' => 'open', 'parameters' => [['name' => 'api_key', 'in' => 'query', 'value' => '$inputs.account']]]],
    ]]]];
}

/*
 * An input is what the client sends to start, and no server answers with it, so nobody can leak one. A step's parameter
 * is the operation's, which is where it is reported.
 */
it('says nothing about the names in a workflow', function (): void {
    expect(lintFindings(workflowTaking(['type' => 'string'])))->toBe([])
        ->and(lintFindings(workflowTaking(['type' => 'string', 'default' => ''])))->toBe([]);
});

// With a value beside the name it is no longer something the client brings: the document holds a password.
it('reports an input that comes with a password of its own', function (string $member, mixed $value): void {
    $findings = lintFindings(workflowTaking(['type' => 'string', $member => $value]));

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->message)->toContain('/x-docuccino/workflows/0/inputs/properties/password/'.$member.' looks like a password');
})->with([
    'a default' => ['default', 'hunter2'],
    'an example' => ['example', 'hunter2'],
    'examples' => ['examples', ['hunter2']],
    'a constant' => ['const', 'hunter2'],
    'a choice' => ['enum', ['hunter2', 'hunter3']],
]);

it('reads the values in a workflow, and the operation a step sends to', function (): void {
    $operation = ['/x' => ['get' => ['parameters' => [['name' => 'api_key', 'in' => 'query']]]]];
    $messages = array_column(lintFindings(workflowTaking(['type' => 'string', 'default' => 'AKIA'.'IOSFODNN7EXAMPLE'], $operation)), 'message');

    expect($messages)->toHaveCount(2)
        ->and($messages[0])->toContain('/paths/~1x/get/parameters/query:api_key/name')
        ->and($messages[1])->toContain('/x-docuccino/workflows/0/inputs/properties/password/default');
});

it('reads a real key wherever a workflow writes one', function (array $workflow, string $pointer): void {
    $findings = lintFindings(['x-docuccino' => ['workflows' => [['id' => 'pay'] + $workflow]]]);

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->message)->toContain('/x-docuccino/workflows/0/'.$pointer.' looks like an AWS access key id');
})->with([
    'a parameter of a step' => [['steps' => [['parameters' => [['name' => 'page', 'in' => 'query', 'value' => 'AKIAIOSFODNN7EXAMPLE']]]]], 'steps/0/parameters/query:page/value'],
    'a value with members' => [['steps' => [['parameters' => [['name' => 'page', 'in' => 'query', 'value' => ['id' => 'AKIAIOSFODNN7EXAMPLE']]]]]], 'steps/0/parameters/query:page/value/id'],
    'the body of a step' => [['steps' => [['body' => ['contentType' => 'application/json', 'payload' => ['default' => ['id' => 'AKIAIOSFODNN7EXAMPLE']]]]]], 'steps/0/body/payload/default/id'],
    'a body that is text' => [['steps' => [['body' => ['contentType' => 'text/plain', 'payload' => 'AKIAIOSFODNN7EXAMPLE']]]], 'steps/0/body/payload'],
    'what is put into that body' => [['steps' => [['body' => ['contentType' => 'application/json', 'payload' => [], 'replacements' => [['target' => '/id', 'value' => 'AKIAIOSFODNN7EXAMPLE']]]]]], 'steps/0/body/replacements/0/value'],
    'an output of a step' => [['steps' => [['outputs' => ['id' => 'AKIAIOSFODNN7EXAMPLE']]]], 'steps/0/outputs/id'],
    'an output of the workflow' => [['outputs' => ['id' => 'AKIAIOSFODNN7EXAMPLE']], 'outputs/id'],
    'what a step compares with' => [['steps' => [['successCriteria' => [['condition' => '$response.body#/id == AKIAIOSFODNN7EXAMPLE']]]]], 'steps/0/successCriteria/0/condition'],
]);

it('takes no runtime expression for a value', function (): void {
    expect(lintFindings(['x-docuccino' => ['workflows' => [['id' => 'pay', 'steps' => [[
        'parameters' => [['name' => 'to', 'in' => 'query', 'value' => 'https://{$inputs.user}:{$inputs.password}@example.com']],
        'body' => ['contentType' => 'application/json', 'payload' => ['token' => '$steps.open.outputs.token']],
        'outputs' => ['token' => '$response.body#/token'],
    ]]]]]]))->toBe([]);
});

it('reads braces as text anywhere else', function (): void {
    expect(lintFindings(['components' => ['schemas' => ['A' => ['example' => '{$AKIAIOSFODNN7EXAMPLE}']]]]))->toHaveCount(1);
});

// What a workflow calls a value is a member like any other elsewhere.
it('reads those members in a workflow alone', function (): void {
    expect(lintFindings(['paths' => ['/x' => ['get' => ['x-note' => ['payload' => 'AKIAIOSFODNN7EXAMPLE']]]]]))->toBe([]);
});

// --- Value scan (known credential shapes) -----------------------------------

/**
 * A schema whose published example carries `$value` under an innocent member name — the case a
 * name-only heuristic cannot see.
 */
function schemaWithExample(mixed $value): array
{
    return ['components' => ['schemas' => ['Model' => [
        'type' => 'object',
        'properties' => ['type' => ['type' => 'string']],
        'example' => ['type' => $value],
    ]]]];
}

it('warns on each known credential shape appearing in a published value', function (string $value, string $label): void {
    $findings = lintFindings(schemaWithExample($value));

    expect($findings)->toHaveCount(1);
    expect($findings[0]->severity)->toBe(Severity::Warning)
        ->and($findings[0]->code)->toBe('lint.data-leakage')
        ->and($findings[0]->message)->toContain($label)
        ->and($findings[0]->message)->toContain('/components/schemas/Model/example/type')
        // The diagnostic must never echo the secret — that just moves it into the build log.
        ->and($findings[0]->message)->not->toContain($value);
})->with([
    // The Stripe samples are assembled rather than written out: a literal of that shape trips
    // GitHub's push protection, which cannot tell a fixture from a live key — and shouldn't try.
    'PEM private key' => ["-----BEGIN RSA PRIVATE KEY-----\nMIIB\n-----END RSA PRIVATE KEY-----", 'a PEM private key'],
    'bare PEM private key' => ['-----BEGIN PRIVATE KEY-----MIIB', 'a PEM private key'],
    'AWS long-term key id' => ['AKIAIOSFODNN7EXAMPLE', 'an AWS access key id'],
    'AWS session key id' => ['ASIAIOSFODNN7EXAMPLE', 'an AWS access key id'],
    'GitHub PAT (classic)' => ['ghp_16C7e42F292c6912E7710c838347Ae178B4a', 'a GitHub token'],
    'GitHub fine-grained PAT' => ['github_pat_11ABCDEFG0abcdefghijkl_mnopqrstuvwxyz', 'a GitHub token'],
    'Stripe live secret key' => ['sk_live_'.str_repeat('A', 24), 'a live Stripe secret key'],
    'Stripe live restricted key' => ['rk_live_'.str_repeat('B', 24), 'a live Stripe secret key'],
    'Slack bot token' => ['xoxb-123456789012-abcdefghijkl', 'a Slack token'],
    'Slack user token' => ['xoxp-123456789012-abcdefghijkl', 'a Slack token'],
    'JWT' => ['eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.dBjftJeZ4CVPmB92K27uhbUJU1p1r_wW1gFWFOEjXk', 'a JWT'],
    'URL userinfo' => ['https://svc:s3cr3t@db.example.com/reports', 'a URL with embedded credentials'],
]);

it('does not warn on ordinary published values', function (mixed $value): void {
    expect(lintFindings(schemaWithExample($value)))->toBe([]);
})->with([
    'uuid' => ['9b2e4f7c-1d3a-4b5c-8e6f-0a1b2c3d4e5f'],
    'ulid' => ['01ARZ3NDEKTSV4RRFFQ69G5FAV'],
    'sha256' => ['e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855'],
    'base64 sample payload' => ['aGVsbG8gd29ybGQgdGhpcyBpcyBhIHNhbXBsZSBwYXlsb2Fk'],
    'problem type url' => ['https://httpstatuses.io/403'],
    'url with port' => ['https://api.example.com:8443/v1/forms'],
    'stripe test key' => ['sk_test_'.str_repeat('C', 24)],
    'bearer prose' => ['Bearer <token>'],
    'integer' => [42],
    'null' => [null],
]);

it('scans every published-value member, not only example', function (string $key): void {
    $document = ['components' => ['schemas' => ['Model' => [$key => 'AKIAIOSFODNN7EXAMPLE']]]];

    $findings = lintFindings($document);
    expect($findings)->toHaveCount(1)
        ->and($findings[0]->message)->toContain('/components/schemas/Model/'.$key);
})->with(['example', 'const', 'default']);

it('points at the exact leaf inside a nested examples map or enum list', function (): void {
    $document = ['components' => ['schemas' => ['Model' => [
        'examples' => ['first' => ['value' => ['token' => 'AKIAIOSFODNN7EXAMPLE']]],
        'enum' => ['ok', 'xoxb-123456789012-abcdefghijkl'],
    ]]]];

    $pointers = array_map(static fn (object $d): string => (string) $d->message, lintFindings($document));

    expect($pointers)->toHaveCount(2);
    expect($pointers[0])->toContain('/components/schemas/Model/examples/first/value/token');
    expect($pointers[1])->toContain('/components/schemas/Model/enum/1');
});

it('reads a property by what it holds, whatever it is named', function (string $name): void {
    // Inside `properties` every key is a name: a property called `example` or `default` holds a schema,
    // so its own example is scanned once, where it is written, and the schema is not read as a value.
    $document = ['components' => ['schemas' => ['Model' => ['type' => 'object', 'properties' => [
        $name => ['type' => 'string', 'description' => 'AKIAIOSFODNN7EXAMPLE', 'example' => 'xoxb-123456789012-abcdefghijkl'],
    ]]]]];

    $messages = array_map(static fn (object $d): string => (string) $d->message, lintFindings($document));

    expect($messages)->toHaveCount(1)
        ->and($messages[0])->toContain('/components/schemas/Model/properties/'.$name.'/example ');
})->with(['example', 'examples', 'default', 'const', 'enum', 'other']);

it('reads no property names out of a published value', function (): void {
    // An example is what the server sends. A key in it named `properties` is data, so what sits under it
    // is not a property this document declares; the credential-shape scan still reads every leaf.
    $document = ['components' => ['schemas' => ['Model' => [
        'type' => 'object',
        'example' => ['properties' => ['password' => 'hunter2']],
    ]]]];

    expect(lintFindings($document))->toBe([]);
});

it('silences a leaked value by pointer via the safelist', function (): void {
    $options = new SensitiveFieldLintOptions(allow: ['/components/schemas/Model/example/type']);

    expect(lintFindings(schemaWithExample('AKIAIOSFODNN7EXAMPLE'), $options))->toBe([]);
});

it('names the hide for each side, since the two are not interchangeable', function (): void {
    // `#[Hidden]` is output-only, so at a request body it is the attribute that provably leaves the
    // finding standing — and a property already carrying it is exactly the shape this lint catches.
    // The help says which attribute removes the field from which side; the value branch names neither,
    // because an example is replaced rather than hidden.
    $name = lintFindings(schemaWith('password'))[0];
    $value = lintFindings(schemaWithExample('-----BEGIN PRIVATE KEY-----MIIB'))[0];

    expect($name->help)->toContain('#[Hidden]')
        ->and($name->help)->toContain('#[HiddenFromRequest]')
        ->and($value->help)->not->toContain('#[Hidden]')
        ->and($value->help)->toContain('placeholder');
});

it('reads a name that IS a heuristic apart from one that merely contains it', function (string $name, ?string $exact, ?string $contains): void {
    $options = new SensitiveFieldLintOptions;

    expect($options->matchExact($name))->toBe($exact)
        ->and($options->match($name))->toBe($contains);
})->with([
    'the token itself' => ['token', 'a token', 'a token'],
    'a spelling of it' => ['API-KEY', 'an API key', 'an API key'],
    'a name containing it' => ['token_count', null, 'a token'],
    'a name that is neither' => ['name', null, null],
    'a name that normalises to nothing' => ['--', null, null],
]);

it('takes an application\'s own heuristic as a name in its own right', function (): void {
    $options = (new SensitiveFieldLintOptions)->withPatterns(['sortcode' => 'a bank sort code']);

    expect($options->matchExact('sort_code'))->toBe('a bank sort code')
        ->and($options->matchExact('sort_code_prefix'))->toBeNull();
});

// --- Parameter names --------------------------------------------------------

/**
 * A document publishing one `query` parameter at the position `$at` names: an operation's own list, the
 * path item's shared list, or `components.parameters`. The three are the same subject in the emitted
 * document, so the lint owes the same answer at each.
 */
function documentWithParameter(string $at, string $name, string $in = 'query'): array
{
    $parameter = ['name' => $name, 'in' => $in, 'schema' => ['type' => 'string']];

    return match ($at) {
        'operation' => ['paths' => ['/x' => ['get' => ['parameters' => [$parameter]]]]],
        'path item' => ['paths' => ['/x' => ['parameters' => [$parameter]]]],
        'component' => ['components' => ['parameters' => ['ApiKey' => $parameter]]],
    };
}

/**
 * Every parameter location the OAS 3.2 meta-schema declares, and the answer the lint owes it: whether a
 * sensitive name there is the defect. Read by the behaviour dataset AND by the guard that holds this
 * list against the meta-schema, so a location the spec grows cannot arrive with no answer at all.
 *
 * @return array<string, array{0: string, 1: bool}>
 */
function parameterLocationExpectations(): array
{
    return [
        // The URL carries the value, and a URL is written down all along the request's path — access
        // logs, proxy logs, browser history, an outbound `Referer`.
        'query' => ['query', true],
        'path' => ['path', true],
        // A header is where a credential is SUPPOSED to travel, and so, most of the time, is a cookie:
        // firing here would fire on every correctly-secured API and take the actionable findings with it.
        'header' => ['header', false],
        'cookie' => ['cookie', false],
        // 3.2's whole-query-string parameter. Its `name` names no field, so there is nothing about the
        // name to read — the values inside it are not members this document spells.
        'querystring' => ['querystring', false],
    ];
}

it('warns on a sensitive parameter name at every position a document publishes one', function (string $at, string $pointer): void {
    $findings = lintFindings(documentWithParameter($at, 'api_key'));

    expect($findings)->toHaveCount(1);
    expect($findings[0]->severity)->toBe(Severity::Warning)
        ->and($findings[0]->code)->toBe('lint.data-leakage')
        ->and($findings[0]->message)->toBe(sprintf(
            'The query parameter "api_key" (%s) looks like an API key and may leak sensitive data.',
            $pointer,
        ));
})->with([
    // The pointer names the `name` member, the way a value finding points at the leaf it read: it is
    // the member the author has to change. A listed parameter is named by `in:name`, a component by
    // its name — neither by a position.
    'an operation' => ['operation', '/paths/~1x/get/parameters/query:api_key/name'],
    'a path item' => ['path item', '/paths/~1x/parameters/query:api_key/name'],
    'components.parameters' => ['component', '/components/parameters/ApiKey/name'],
]);

it('reads a parameter name only where the URL carries the value', function (string $in, bool $warns): void {
    expect(lintFindings(documentWithParameter('operation', 'api_key', $in)))->toHaveCount($warns ? 1 : 0);
})->with(parameterLocationExpectations());

/**
 * The union guard. Two answers over five locations means three the behaviour dataset could simply not
 * mention, and a location with no row is a location the lint decides about in silence — so the list is
 * held against the spec's own enum rather than against itself.
 */
it('answers for every parameter location the OAS meta-schema declares', function (): void {
    $schema = json_decode((string) file_get_contents(OpenApiMetaSchema::path('openapi-3.2')), true);
    $declared = $schema['$defs']['parameter']['properties']['in']['enum'];
    $answered = array_keys(parameterLocationExpectations());

    sort($declared);
    sort($answered);

    expect($declared)->not->toBeEmpty()
        ->and($answered)->toBe($declared);
});

it('leaves an unreadable parameter alone rather than guessing at its position', function (mixed $parameter): void {
    expect(lintFindings(['paths' => ['/x' => ['get' => ['parameters' => [$parameter]]]]]))->toBe([]);
})->with([
    // Which position exposes the value is the whole reason the rule fires, so nothing about a
    // parameter missing one can be widened into a finding.
    'no location' => [['name' => 'api_key']],
    'a location that is not a string' => [['name' => 'api_key', 'in' => ['query']]],
    'a name that is not a string' => [['name' => ['api_key'], 'in' => 'query']],
    'not an object at all' => ['api_key'],
]);

it('reports a $ref parameter once, at the component it names', function (): void {
    $document = [
        'paths' => ['/x' => ['get' => ['parameters' => [['$ref' => '#/components/parameters/ApiKey']]]]],
        'components' => ['parameters' => ['ApiKey' => ['name' => 'api_key', 'in' => 'query']]],
    ];

    // The use site carries no name, so nothing is invented there; the declaration it points at is
    // walked like any other node, which is where the author can act.
    $findings = lintFindings($document);

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->message)->toContain('/components/parameters/ApiKey/name');
});

it('does not warn on ordinary parameter names', function (string $name): void {
    expect(lintFindings(documentWithParameter('operation', $name)))->toBe([]);
})->with([
    // The names the workbench's own thirteen documents publish, which is the population this half of
    // the lint runs over: none of them may fire.
    'page', 'per_page', 'page[size]', 'cursor', 'limit', 'offset', 'sort', 'include',
    'fields[entries]', 'filter[status]', 'dry_run', 'session', 'trace', 'precision', 'form', 'id',
]);

it('silences a parameter by name and by pointer, the way a property is silenced', function (string $allowEntry): void {
    $options = new SensitiveFieldLintOptions(allow: [$allowEntry]);

    expect(lintFindings(documentWithParameter('operation', 'api_key'), $options))->toBe([]);
})->with([
    'by name' => ['api_key'],
    'by pointer' => ['/paths/~1x/get/parameters/query:api_key/name'],
    'by pointer written as a fragment' => ['#/paths/~1x/get/parameters/query:api_key/name'],
]);

// --- Pointers: escaped, and stable under a reordered parameter list --------

/**
 * The parameter list `$names` spells, all `in: query`, under a path template carrying both characters
 * RFC 6901 escapes. Every finding's pointer is under it, so a pointer joined unescaped names some
 * other node.
 *
 * @param  list<string>  $names
 */
function documentWithQueryParameters(array $names): array
{
    return ['paths' => ['/api/v1/{team~id}/users' => ['get' => ['parameters' => array_map(
        static fn (string $name): array => ['name' => $name, 'in' => 'query', 'schema' => ['type' => 'string']],
        $names,
    )]]]];
}

/**
 * The node a lint pointer names, read the way the contract states it rather than the way the lint
 * builds it: RFC 6901 tokens, `~1` → `/` before `~0` → `~`, except that a token under a parameter
 * list is the `in:name` OpenAPI tells a parameter apart by, and so names the entry holding that pair.
 */
function nodeAtLintPointer(array $document, string $pointer): mixed
{
    $node = $document;

    foreach (array_slice(explode('/', $pointer), 1) as $token) {
        $token = str_replace(['~1', '~0'], ['/', '~'], $token);

        if (is_array($node) && array_is_list($node) && str_contains($token, ':')) {
            [$in, $name] = explode(':', $token, 2);
            $matches = array_values(array_filter($node, static fn (mixed $p): bool => is_array($p) && ($p['in'] ?? null) === $in && ($p['name'] ?? null) === $name));
            $node = count($matches) === 1 ? $matches[0] : null;

            continue;
        }

        $node = is_array($node) && array_key_exists($token, $node) ? $node[$token] : null;
    }

    return $node;
}

/** @return list<string> the pointer each finding names, in the order they were reported */
function findingPointers(array $findings): array
{
    return array_map(static function (object $finding): string {
        preg_match('/\((\/[^)]*)\)|at (\/\S+)/', (string) $finding->message, $match);

        return ($match[1] ?? '') !== '' ? $match[1] : $match[2];
    }, $findings);
}

it('escapes every token RFC 6901 escapes, so a pointer names the node it was minted for', function (): void {
    // A path template always holds a `/`, a media type does too, and `~` is legal in both: joined
    // unescaped, the first finding read `/paths//api/v1/{team~id}/users/…`, which names no node at all.
    $document = documentWithQueryParameters(['api_key']);
    $document['paths']['/api/v1/{team~id}/users']['post'] = ['requestBody' => ['content' => ['application/vnd.api+json' => [
        'schema' => ['type' => 'object', 'properties' => ['pass/word' => ['type' => 'string']], 'example' => ['a~b' => 'AKIAIOSFODNN7EXAMPLE']],
    ]]]];

    $pointers = findingPointers(lintFindings($document));

    expect($pointers)->toBe([
        '/paths/~1api~1v1~1{team~0id}~1users/get/parameters/query:api_key/name',
        '/paths/~1api~1v1~1{team~0id}~1users/post/requestBody/content/application~1vnd.api+json/schema/properties/pass~1word',
        '/paths/~1api~1v1~1{team~0id}~1users/post/requestBody/content/application~1vnd.api+json/schema/example/a~0b',
    ]);

    // Each one lands on what it says it found, read independently of how the lint spelled it.
    expect(nodeAtLintPointer($document, $pointers[0]))->toBe('api_key')
        ->and(nodeAtLintPointer($document, $pointers[1]))->toBe(['type' => 'string'])
        ->and(nodeAtLintPointer($document, $pointers[2]))->toBe('AKIAIOSFODNN7EXAMPLE');
});

it('names a parameter by in and name, so reordering the list moves no pointer', function (): void {
    $before = findingPointers(lintFindings(documentWithQueryParameters(['page', 'api_key', 'access_token'])));
    $after = findingPointers(lintFindings(documentWithQueryParameters(['access_token', 'api_key', 'page'])));

    sort($before);
    sort($after);

    expect($before)->toHaveCount(2)
        ->and($after)->toBe($before);
});

it('keeps a safelisted parameter silenced, and only that one, however the list is reordered', function (array $names): void {
    // Keyed by position, the entry written for `api_key` went on to silence whichever sensitive
    // parameter took its place, and to stop silencing `api_key` itself.
    $options = new SensitiveFieldLintOptions(allow: ['/paths/~1api~1v1~1{team~0id}~1users/get/parameters/query:api_key/name']);

    $messages = array_map(static fn (object $d): string => (string) $d->message, lintFindings(documentWithQueryParameters($names), $options));

    expect($messages)->toHaveCount(1)
        ->and($messages[0])->toContain('"access_token"');
})->with([
    'as written' => [['page', 'api_key', 'access_token']],
    'reordered' => [['access_token', 'page', 'api_key']],
    'reversed' => [['access_token', 'api_key', 'page']],
]);

it('names what sits below a parameter by the same key, not only its name', function (): void {
    // A property of a deepObject parameter, and a value in its example, move with the list as readily
    // as the name does.
    $document = ['paths' => ['/x' => ['get' => ['parameters' => [
        ['name' => 'page', 'in' => 'query'],
        ['name' => 'filter', 'in' => 'query', 'style' => 'deepObject', 'schema' => [
            'type' => 'object',
            'properties' => ['token' => ['type' => 'string']],
        ], 'example' => ['owner' => 'AKIAIOSFODNN7EXAMPLE']],
    ]]]]];

    expect(findingPointers(lintFindings($document)))->toBe([
        '/paths/~1x/get/parameters/query:filter/example/owner',
        '/paths/~1x/get/parameters/query:filter/schema/properties/token',
    ]);
});

it('escapes a parameter name the way it escapes any other token', function (): void {
    $document = ['paths' => ['/x' => ['get' => ['parameters' => [['name' => 'api/key~1', 'in' => 'path', 'required' => true]]]]]];

    expect(findingPointers(lintFindings($document)))->toBe(['/paths/~1x/get/parameters/path:api~1key~01/name']);
});

it('keys components.parameters by the component name it already has', function (): void {
    // A map entry's key is stable, so it stays what the document spells.
    $document = ['components' => ['parameters' => ['0' => ['name' => 'api_key', 'in' => 'query']]]];

    expect(findingPointers(lintFindings($document)))->toBe(['/components/parameters/0/name']);
});

it('names the entry to write when the safelist still spells a pointer the old way', function (): void {
    // The position-keyed, unescaped spelling no longer silences: it was the defect. The finding says
    // which entry stopped matching and what to write, rather than coming back unexplained.
    $legacy = '/paths//api/v1/{team~id}/users/get/parameters/1/name';
    $options = new SensitiveFieldLintOptions(allow: [$legacy]);

    $findings = lintFindings(documentWithQueryParameters(['page', 'api_key']), $options);

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->help)->toContain('"'.$legacy.'"')
        ->and($findings[0]->help)->toContain('write "/paths/~1api~1v1~1{team~0id}~1users/get/parameters/query:api_key/name"');

    // And says nothing of the kind to a finding no entry spells.
    expect(lintFindings(documentWithQueryParameters(['page', 'api_key']))[0]->help)->not->toContain('no longer matches');
});

it('names the move that would actually remove a parameter finding', function (): void {
    // Neither hide reaches a parameter — a parameter is not a property of anything — so the help says
    // where the value belongs instead, and why the URL is the wrong place for it.
    $help = (string) lintFindings(documentWithParameter('operation', 'api_key'))[0]->help;

    expect($help)->toContain('header')
        ->and($help)->toContain('access logs')
        ->and($help)->toContain('lint.leakage.allow')
        ->and($help)->not->toContain('#[Hidden]');
});
