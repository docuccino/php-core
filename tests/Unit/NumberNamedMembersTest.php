<?php

declare(strict_types=1);

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diff\DocumentDiffer;
use Docuccino\Core\Document\UirDocument;
use Docuccino\Core\Draft\SchemaDraft;
use Docuccino\Core\Emit\EmitOptions;
use Docuccino\Core\Emit\Formats;
use Docuccino\Core\Emit\OpenApi30Upgrade;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Pipeline\SecurityAudit;

/*
 * JSON names every member with text, and PHP keeps a key like "7" as the number 7. A name is the author's choice, so
 * nothing may depend on which it is: a document that calls a thing `7` is written and compared as one that calls it `n7`.
 */

/**
 * Documents with one thing named NAME, each with a second version for the differ.
 *
 * @return array<string, array{string, string}>
 */
dataset('a thing named by a number', function (): array {
    $open = '{"openapi":"3.2.0","info":{"title":"T","version":"1"},';
    $response = static fn (string $schema): string => '{"200":{"description":"d","content":{"application/json":{"schema":'.$schema.'}}}}';
    $sends = static fn (string $schema, string $more = ''): string => $open.'"paths":{"/a":{"get":{"operationId":"a","responses":'.$response($schema).'}}}'.$more.'}';
    $takes = static fn (string $operation, string $more = ''): string => $open.'"paths":{"/a":{"post":{"operationId":"a",'.$operation.',"responses":{"204":{"description":"d"}}}}}'.$more.'}';
    $schemas = static fn (string $schemas): string => ',"components":{"schemas":'.$schemas.'}';
    $tags = static fn (string $about): string => $takes('"tags":["NAME"]', ',"tags":[{"name":"NAME"'.$about.'},{"name":"child","parent":"NAME"}]');
    $schemes = static fn (string $scheme): string => $takes('"security":[{"NAME":[]}]', ',"components":{"securitySchemes":{"NAME":'.$scheme.'}}');

    return [
        'a property' => [
            $sends('{"type":"object","properties":{"NAME":{"type":"string"}},"required":["NAME"]}'),
            $sends('{"type":"object","properties":{"NAME":{"type":"integer"}}}'),
        ],
        'a property of a merged example' => [
            $sends('{"allOf":[{"type":"object","properties":{"NAME":{"type":"string"}}},{"type":"object","properties":{"b":{"type":"string"}}}]}'),
            $sends('{"allOf":[{"type":"object","properties":{"b":{"type":"string"}}}]}'),
        ],
        'a schema' => [
            $sends('{"$ref":"#/components/schemas/NAME"}', $schemas('{"NAME":{"type":"object","properties":{"b":{"type":"string"}}}}')),
            $sends('{"$ref":"#/components/schemas/NAME"}', $schemas('{"NAME":{"type":"object"}}')),
        ],
        'the value a discriminator maps' => [
            $sends('{"oneOf":[{"$ref":"#/components/schemas/A"}],"discriminator":{"propertyName":"k","mapping":{"NAME":"#/components/schemas/A"}}}', $schemas('{"A":{"type":"object"}}')),
            $sends('{"oneOf":[{"$ref":"#/components/schemas/A"}],"discriminator":{"propertyName":"k","mapping":{}}}', $schemas('{"A":{"type":"object"}}')),
        ],
        'the property others depend on' => [
            $sends('{"type":"object","dependentRequired":{"NAME":["b"]}}'),
            $sends('{"type":"object","dependentRequired":{}}'),
        ],
        'a keyword nobody knows' => [$sends('{"type":"string","NAME":1}'), $sends('{"type":"string","NAME":2}')],
        'a keyword nobody knows, in several types' => [$sends('{"type":["string","integer"],"NAME":1}'), $sends('{"type":["string","null"],"NAME":1}')],
        'a keyword nobody knows, beside a union with null' => [
            $sends('{"NAME":1,"anyOf":[{"type":"null"},{"$ref":"#/components/schemas/A"}]}', $schemas('{"A":{"type":"string"}}')),
            $sends('{"NAME":1,"anyOf":[{"type":"null"},{"type":"string"}]}', $schemas('{"A":{"type":"string"}}')),
        ],
        'a keyword nobody knows, beside a reference' => [
            $sends('{"$ref":"#/components/schemas/A","NAME":1}', $schemas('{"A":{"type":"string"}}')),
            $sends('{"$ref":"#/components/schemas/A"}', $schemas('{"A":{"type":"string"}}')),
        ],
        'a keyword nobody knows, in a `not`' => [$sends('{"type":"string","not":{"NAME":1}}'), $sends('{"type":"string"}')],
        'a keyword nobody knows, in a `contains`' => [$sends('{"type":"array","contains":{"NAME":1}}'), $sends('{"type":"array"}')],
        'a tag' => [$tags(''), $tags(',"description":"d"')],
        'a tag above others' => [$tags(',"parent":"top"},{"name":"top"'), $tags('')],
        'a bearer scheme' => [$schemes('{"type":"http","scheme":"bearer"}'), $schemes('{"type":"http","scheme":"basic"}')],
        'an API key scheme' => [$schemes('{"type":"apiKey","in":"header","name":"X"}'), $schemes('{"type":"apiKey","in":"query","name":"X"}')],
        'a scope' => [
            $schemes('{"type":"oauth2","flows":{"clientCredentials":{"tokenUrl":"/t","scopes":{"NAME":"s"}}}}'),
            $schemes('{"type":"oauth2","flows":{"clientCredentials":{"tokenUrl":"/t","scopes":{}}}}'),
        ],
        'a parameter' => [
            $takes('"parameters":[{"name":"NAME","in":"query","schema":{"type":"string"}}]'),
            $takes('"parameters":[{"name":"NAME","in":"query","required":true,"schema":{"type":"string"}}]'),
        ],
        'a form field' => [
            $takes('"requestBody":{"content":{"multipart/form-data":{"schema":{"type":"object","properties":{"NAME":{"type":"string"}},"required":["NAME"]}}}}'),
            $takes('"requestBody":{"content":{"multipart/form-data":{"schema":{"type":"object","properties":{}}}}}'),
        ],
        'a shared response' => [
            $open.'"paths":{"/a":{"get":{"responses":{"200":{"$ref":"#/components/responses/NAME"}}}}},"components":{"responses":{"NAME":{"description":"d"}}}}',
            $open.'"paths":{"/a":{"get":{"responses":{"200":{"$ref":"#/components/responses/NAME"}}}}},"components":{"responses":{"NAME":{"description":"d","headers":{"X":{"required":true,"schema":{"type":"string"}}}}}}}',
        ],
        'a response header' => [
            $open.'"paths":{"/a":{"get":{"responses":{"200":{"description":"d","headers":{"NAME":{"required":true,"schema":{"type":"string"}}}}}}}}}',
            $open.'"paths":{"/a":{"get":{"responses":{"200":{"description":"d","headers":{"NAME":{"schema":{"type":"string"}}}}}}}}}',
        ],
        'a webhook' => [
            $open.'"paths":{},"webhooks":{"NAME":{"post":{"responses":{"200":{"description":"d"}}}}}}',
            $open.'"paths":{},"webhooks":{}}',
        ],
    ];
});

it('writes every format the same', function (string $document): void {
    $written = static function (string $name) use ($document): array {
        $read = UirDocument::fromArray(json_decode(str_replace('NAME', $name, $document), true, flags: JSON_THROW_ON_ERROR));

        return array_map(static function (string $format) use ($read): array {
            $result = Formats::emit($format, $read, new EmitOptions);

            return [$format, $result->output, json_encode($result->report->toArray(), JSON_THROW_ON_ERROR)];
        }, Formats::ids());
    };
    $named = $written('n7');

    expect(count($named))->toBeGreaterThan(5)
        ->and($written('7'))->toBe(array_map(static fn (array $of): array => str_replace('n7', '7', $of), $named));
})->with('a thing named by a number');

it('compares two versions the same', function (string $document, string $next): void {
    $compared = static function (string $name) use ($document, $next): string {
        [$old, $new] = array_map(
            static fn (string $json): UirDocument => UirDocument::fromArray(json_decode(str_replace('NAME', $name, $json), true, flags: JSON_THROW_ON_ERROR)),
            [$document, $next],
        );
        $differ = new DocumentDiffer;

        return json_encode([$differ->diff($old, $new)->toArray(), $differ->diff($new, $old)->toArray()], JSON_THROW_ON_ERROR);
    };

    expect($compared('7'))->toBe(str_replace('n7', '7', $compared('n7')));
})->with('a thing named by a number');

it('keeps the name a 3.0 schema gives a member it takes null beside', function (): void {
    $diagnostics = [];
    $upgraded = OpenApi30Upgrade::upgrade(json_decode('{"openapi":"3.0.3","info":{"title":"T","version":"1"},"paths":{},"components":{"schemas":{"A":{"$ref":"#/components/schemas/B","nullable":true,"5":1},"B":{"type":"object","nullable":true,"allOf":[{"type":"object"}],"5":1}}}}', true, flags: JSON_THROW_ON_ERROR), $diagnostics);

    expect(json_encode($upgraded, JSON_THROW_ON_ERROR))->toContain('"5":1')->not->toContain('"0":1');
});

it('names a member by its text in the trail of a draft', function (): void {
    $draft = new SchemaDraft;
    $draft->declareShape(['type' => 'object', '5' => 1], Contribution::inference());

    expect($draft->freeze()->toArray()['x-docuccino']['provenance'][0]['fields'])->toBe(['5', 'type']);
});

it('holds a scheme named by a number to the same audit', function (): void {
    $codes = static fn (array $security, array $schemes): array => array_map(
        static fn (Diagnostic $found): string => $found->message,
        SecurityAudit::report(['security' => $security, 'paths' => [], 'components' => ['securitySchemes' => $schemes]]),
    );

    expect($codes([['7' => []]], ['7' => ['type' => 'http', 'scheme' => 'bearer']]))->toBe([])
        ->and($codes([['7' => []]], []))->toHaveCount(1)->{0}->toContain('"7"')
        // A scheme written where the scopes go names nothing.
        ->and($codes([['bearer']], []))->toBe([]);
});

it('takes a configured requirement whose scheme is named by a number', function (): void {
    $config = new DocumentConfig('default', [], security: ['default' => [['7' => ['read']]]]);

    expect($config->defaultSecurity())->toBe([[7 => ['read']]]);
});
