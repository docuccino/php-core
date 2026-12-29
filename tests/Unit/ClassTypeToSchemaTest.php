<?php

declare(strict_types=1);

use Docuccino\Core\Extensions\BuiltIn\DefaultTypeMappers;
use Docuccino\Core\Extensions\Context\RouteDependencies;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Extensions\Schema\SchemaConverter;
use Docuccino\Core\Inference\ClassMetadata;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\PropertyMetadata;
use Docuccino\Core\Tests\Fixtures\FiledNode;
use Docuccino\Core\Tests\Fixtures\FullyHiddenNode;
use Docuccino\Core\Tests\Fixtures\LayeredNode;
use Docuccino\Core\Tests\Fixtures\StaleHiddenNode;
use Docuccino\Core\Tests\Fixtures\Tagged\Leaf;
use Docuccino\Core\Tests\Fixtures\UnreadableHiddenNode;
use Docuccino\Core\Tests\Fixtures\UnreadableMockNode;
use Docuccino\Core\Tests\Fixtures\WidgetStock;
use Docuccino\Core\Tests\Support\StubTypeEngine;

/*
 * The order a plain class is built in. Later layers win, reports are read in the order they are made, and a file is
 * a cache key whether or not anything was published from it.
 */
beforeEach(function (): void {
    /** Every metadata answer names `shape` as its file, so the recorded files also count the questions put to the engine. */
    $this->converted = static function (string $fqcn, array $properties, bool $request = false): array {
        $components = new ComponentRegistry;
        $dependencies = new RouteDependencies;
        $engine = new StubTypeEngine(classes: [$fqcn => new ClassMetadata($fqcn, $properties, dependencyFiles: ['shape'])]);
        $converter = new SchemaConverter(DefaultTypeMappers::all(), $engine, $components, dependencies: $dependencies, request: $request);

        $thrown = null;
        try {
            $schema = $converter->toSchema(new ClassT($fqcn))->schema;
        } catch (TypeError $thrown) {
            $schema = null;
        }

        return [
            'schema' => $schema,
            'components' => $components->schemas(),
            'codes' => array_column($components->diagnostics(), 'code'),
            'files' => array_map(static fn (string $file): string => basename($file, '.php'), $dependencies->files()),
            'thrown' => $thrown?->getMessage(),
        ];
    };

    $this->layered = [
        new PropertyMetadata('sort', ScalarT::string()),
        new PropertyMetadata('renewals', ScalarT::int(), example: 'n/a'),
        new PropertyMetadata('title', ScalarT::string(), summary: 'From the docblock.', example: 'docblock'),
        new PropertyMetadata('filed', new ClassT(FiledNode::class)),
    ];
});

it('publishes properties as the engine orders them, each written by docblock, then attribute, then mock hint', function (): void {
    $component = ($this->converted)(LayeredNode::class, $this->layered)['components']['LayeredNode'];

    // `toBe` holds the order of the keys as well as their values.
    expect($component)->toBe([
        'type' => 'object',
        'properties' => [
            'sort' => ['type' => 'string'],
            'renewals' => ['type' => 'integer'],
            'title' => ['type' => 'string', 'description' => 'From the attribute.', 'example' => 'attribute', 'x-docuccino' => ['mock' => ['faker' => 'slug']]],
            'filed' => ['type' => 'object'],
        ],
        'required' => ['sort', 'renewals', 'title', 'filed'],
    ]);
});

it('reports what a property holds first, then the deny-list, docblocks, attributes, mock hints and the class itself', function (): void {
    expect(($this->converted)(LayeredNode::class, $this->layered)['codes'])->toBe([
        'attribute.property-unsupported', // the class `$filed` is typed by
        'attribute.hidden-unmatched',
        'docblock.example-untypable',
        'attribute.example-unusable',
        'attribute.mock-unknown-property',
        'attribute.mock-invalid',
        'attribute.property-unsupported', // LayeredNode's own sentence
    ]);
});

it('reports a hidden name matching nothing on a class that hides everything else', function (): void {
    $converted = ($this->converted)(StaleHiddenNode::class, [new PropertyMetadata('secret', ScalarT::string())]);

    expect($converted['schema'])->toBe(['type' => 'object'])
        ->and($converted['codes'])->toBe(['attribute.hidden-unmatched']);
});

it('records what a schema was read from, whatever came of it', function (string $fqcn, array $properties, bool $request, array $files, ?array $schema): void {
    $converted = ($this->converted)($fqcn, $properties, $request);

    expect($converted['files'])->toBe($files)
        ->and($converted['schema'])->toBe($schema);
})->with([
    'read by a client' => [WidgetStock::class, [new PropertyMetadata('quantity', ScalarT::int())], false, ['WidgetStock', 'shape'], ['$ref' => '#/components/schemas/WidgetStock']],
    'no properties at all' => [WidgetStock::class, [], false, ['WidgetStock', 'shape'], ['type' => 'object']],
    'every property hidden' => [FullyHiddenNode::class, [new PropertyMetadata('secret', ScalarT::string())], false, ['FullyHiddenNode', 'shape'], ['type' => 'object']],
    // Sent, its keys are weighed first, and where they settle the question nothing it reaches is.
    'sent, and different for it' => [WidgetStock::class, [new PropertyMetadata('quantity', ScalarT::int())], true, ['shape', 'WidgetStock', 'shape'], ['$ref' => '#/components/schemas/WidgetStock']],
    'sent, and no different' => [Leaf::class, [new PropertyMetadata('value', ScalarT::int())], true, ['shape', 'Leaf', 'shape', 'Leaf', 'shape'], ['$ref' => '#/components/schemas/Leaf']],
    'sent, with no properties at all' => [WidgetStock::class, [], true, ['shape', 'WidgetStock', 'shape', 'WidgetStock', 'shape'], ['type' => 'object']],
]);

it('publishes nothing of a class whose deny-list cannot be read, having recorded the file to correct', function (bool $request, array $files): void {
    $converted = ($this->converted)(UnreadableHiddenNode::class, [new PropertyMetadata('secret', ScalarT::string())], $request);

    expect($converted['thrown'])->toContain('Hidden::__construct()')
        ->and($converted['files'])->toBe($files)
        ->and($converted['components'])->toBe([])
        ->and($converted['codes'])->toBe([]);
})->with([
    'read by a client' => [false, ['UnreadableHiddenNode', 'shape']],
    'sent by one' => [true, ['shape']],
]);

it('reads mock hints last, so one that cannot be read loses no report before it', function (): void {
    $properties = [new PropertyMetadata('label', ScalarT::string()), new PropertyMetadata('slug', ScalarT::string())];
    $converted = ($this->converted)(UnreadableMockNode::class, $properties);

    expect($converted['thrown'])->toContain('Mock::__construct()')
        ->and($converted['codes'])->toBe(['attribute.example-unusable'])
        ->and($converted['components'])->toBe([]);

    // Its reader looks at every property, published or not.
    expect(($this->converted)(UnreadableMockNode::class, [$properties[0]])['thrown'])->toContain('Mock::__construct()');
});
