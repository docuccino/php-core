<?php

declare(strict_types=1);

use Docuccino\Core\Extensions\BuiltIn\DefaultTypeMappers;
use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Extensions\Context\RouteDependencies;
use Docuccino\Core\Extensions\Schema\ClassAnnotations;
use Docuccino\Core\Extensions\Schema\ComponentHoist;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Extensions\Schema\SchemaConverter;
use Docuccino\Core\Inference\ClassMetadata;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\NullTypeEngine;
use Docuccino\Core\Inference\PropertyMetadata;
use Docuccino\Core\Tests\Fixtures\DescribedNode;
use Docuccino\Core\Tests\Fixtures\FiledNode;
use Docuccino\Core\Tests\Fixtures\PinnedRequestClass;
use Docuccino\Core\Tests\Fixtures\UnreadableIdentityRequestClass;
use Docuccino\Core\Tests\Fixtures\WidgetStock;
use Docuccino\Core\Tests\Support\StubTypeEngine;

/**
 * The dance every class-hoisting mapper delegates: name, cycle-break, publish. What these pin is the
 * bookkeeping either side of the builder — a name is only ever taken for a `$ref` that has already
 * gone out, and the expansion state is unwound whatever the builder does. One mapper is resolved once
 * and sees every route in the build, so anything it leaks it leaks for the rest of the run.
 */
it('publishes a class body under its own name and points a $ref at it', function (): void {
    $components = new ComponentRegistry;
    $context = new SchemaConverter(DefaultTypeMappers::all(), new NullTypeEngine, $components, new RepresentationPolicy);

    $result = (new ComponentHoist)->hoist($context, 'App\\Data\\Widget', static fn (): array => ['type' => 'object']);

    expect($result->schema)->toBe(['$ref' => '#/components/schemas/Widget'])
        ->and($components->schemas())->toBe(['Widget' => ['type' => 'object']])
        ->and($components->schemaIds())->toBe(['Widget' => 'App\\Data\\Widget']);
});

it('breaks a self-reference with a $ref to the name the body will land on', function (): void {
    $components = new ComponentRegistry;
    $context = new SchemaConverter(DefaultTypeMappers::all(), new NullTypeEngine, $components, new RepresentationPolicy);
    $hoist = new ComponentHoist;

    // The nested call is the same class again, exactly as a `parent: ?Node` property reaches it.
    $result = $hoist->hoist($context, 'App\\Data\\Node', static function () use ($hoist, $context): array {
        return ['type' => 'object', 'properties' => ['parent' => $hoist->hoist($context, 'App\\Data\\Node', static fn (): array => ['type' => 'object'])->schema]];
    });

    expect($result->schema)->toBe(['$ref' => '#/components/schemas/Node'])
        ->and($components->schemas()['Node']['properties']['parent'] ?? null)->toBe(['$ref' => '#/components/schemas/Node']);
});

it('takes no name at all for a class it cannot expand', function (): void {
    // Reserving up front and never releasing holds `Widget` against a component that never arrives, so
    // an unrelated class of the same name is pushed onto `Widget_2` — renamed by a route that
    // contributed nothing, with no collision to warn about.
    $components = new ComponentRegistry;
    $context = new SchemaConverter(DefaultTypeMappers::all(), new NullTypeEngine, $components, new RepresentationPolicy);
    $hoist = new ComponentHoist;

    $degraded = $hoist->hoist($context, 'App\\Broken\\Widget', static fn (): ?array => null);
    $working = $hoist->hoist($context, 'App\\Data\\Widget', static fn (): array => ['type' => 'object', 'properties' => []]);

    expect($degraded->schema)->toBe(['type' => 'object'])
        ->and($degraded->confidence)->toBe(0.4)
        ->and($working->schema)->toBe(['$ref' => '#/components/schemas/Widget'])
        ->and(array_keys($components->schemas()))->toBe(['Widget'])
        ->and($components->diagnostics())->toBe([]);
});

it('publishes the degraded object under a name a self-reference already took', function (): void {
    // The other half: if a `$ref` to that name has gone out, dropping the name would leave the
    // document pointing at a component that does not exist. A vague shape beats a broken pointer.
    $components = new ComponentRegistry;
    $context = new SchemaConverter(DefaultTypeMappers::all(), new NullTypeEngine, $components, new RepresentationPolicy);
    $hoist = new ComponentHoist;

    $inner = null;
    $result = $hoist->hoist($context, 'App\\Data\\Node', static function () use ($hoist, $context, &$inner): ?array {
        $inner = $hoist->hoist($context, 'App\\Data\\Node', static fn (): array => ['type' => 'object'])->schema;

        return null;
    });

    expect($inner)->toBe(['$ref' => '#/components/schemas/Node'])
        ->and($result->schema)->toBe(['$ref' => '#/components/schemas/Node'])
        ->and($components->schemas())->toHaveKey('Node')
        ->and($components->schemas()['Node'])->toBe(['type' => 'object']);
});

it('unwinds the class it was expanding when the builder throws', function (): void {
    // A mapper is resolved once per build, so a class left marked expanding stays marked for every
    // route after it — and the next route to reach it gets a `$ref` to a component nobody will hoist.
    $components = new ComponentRegistry;
    $context = new SchemaConverter(DefaultTypeMappers::all(), new NullTypeEngine, $components, new RepresentationPolicy);
    $hoist = new ComponentHoist;

    expect(static fn () => $hoist->hoist($context, 'App\\Data\\Widget', static fn (): array => throw new RuntimeException('engine died')))
        ->toThrow(RuntimeException::class, 'engine died');

    // The route after it expands the same class from scratch, and gets a real component.
    $result = $hoist->hoist($context, 'App\\Data\\Widget', static fn (): array => ['type' => 'object']);

    expect($result->schema)->toBe(['$ref' => '#/components/schemas/Widget'])
        ->and($components->schemas())->toHaveKey('Widget');
});

it('reserves one name however many times a class refers back to itself', function (): void {
    $components = new ComponentRegistry;
    $context = new SchemaConverter(DefaultTypeMappers::all(), new NullTypeEngine, $components, new RepresentationPolicy);
    $hoist = new ComponentHoist;

    $hoist->hoist($context, 'App\\Data\\Node', static function () use ($hoist, $context): array {
        return ['type' => 'object', 'properties' => [
            'parent' => $hoist->hoist($context, 'App\\Data\\Node', static fn (): array => [])->schema,
            'root' => $hoist->hoist($context, 'App\\Data\\Node', static fn (): array => [])->schema,
        ]];
    });

    expect(array_keys($components->schemas()))->toBe(['Node'])
        ->and($components->schemas()['Node']['properties'])->toBe([
            'parent' => ['$ref' => '#/components/schemas/Node'],
            'root' => ['$ref' => '#/components/schemas/Node'],
        ]);
});

it('keys a fragment on the class before expanding it, and where it only points back at it', function (): void {
    // Each route keeps its own dependencies, so one that publishes nothing but the `$ref` still has to be
    // rebuilt when the class it names changes.
    $file = (new ReflectionClass(DescribedNode::class))->getFileName();
    $route = static fn (RouteDependencies $files): SchemaConverter => new SchemaConverter([], new NullTypeEngine, new ComponentRegistry, new RepresentationPolicy, $files);
    [$outer, $inner, $hoist] = [new RouteDependencies, new RouteDependencies, new ComponentHoist];
    $before = null;

    $hoist->hoist($route($outer), DescribedNode::class, static function () use ($hoist, $route, $outer, $inner, &$before): array {
        $before = $outer->files();

        return $hoist->hoist($route($inner), DescribedNode::class, static fn (): array => [])->schema;
    });

    expect($before)->toBe([$file])
        ->and($inner->files())->toBe([$file]);
});

it('is sure of a component it published or points at, and unsure of one it could not expand', function (): void {
    $context = new SchemaConverter([], new NullTypeEngine, new ComponentRegistry);
    $hoist = new ComponentHoist;
    $around = static function (?array $body) use ($hoist, $context): array {
        $inner = null;
        $outer = $hoist->hoist($context, DescribedNode::class, static function () use ($hoist, $context, $body, &$inner): ?array {
            $inner = $hoist->hoist($context, DescribedNode::class, static fn (): array => [])->confidence;

            return $body;
        });

        return [$inner, $outer->confidence];
    };

    expect($around(['type' => 'object']))->toBe([0.9, 0.9])
        ->and($around(null))->toBe([0.9, 0.4]);
});

it('fails on an identity or a name that cannot be read before anything is built or recorded', function (?string $name, ?string $id, string $expected): void {
    $components = new ComponentRegistry;
    $files = new RouteDependencies;
    $context = new SchemaConverter([], new NullTypeEngine, $components, new RepresentationPolicy, $files);
    $built = false;

    expect(static function () use ($context, $name, $id, &$built): void {
        (new ComponentHoist)->hoist($context, UnreadableIdentityRequestClass::class, static function () use (&$built): array {
            $built = true;

            return ['type' => 'object'];
        }, $name, $id);
    })->toThrow(TypeError::class, $expected);

    expect($built)->toBeFalse()
        ->and($files->files())->toBe([])
        ->and($components->schemas())->toBe([])
        ->and($components->diagnostics())->toBe([]);
})->with([
    'both, where the identity is read first' => [null, null, 'SchemaId::__construct()'],
    'the identity, under a name the mapper read' => ['Thing', null, 'SchemaId::__construct()'],
    'the name, under an identity the mapper read' => [null, 'thing.v1', 'SchemaName::__construct()'],
]);

it('never reads a declared name or identity the mapper has already answered', function (): void {
    $components = new ComponentRegistry;

    (new ComponentHoist)->hoist(new SchemaConverter([], new NullTypeEngine, $components), UnreadableIdentityRequestClass::class, static fn (): array => ['type' => 'object'], 'Thing', 'thing.v1');

    expect($components->schemaIds())->toBe(['Thing' => 'thing.v1'])
        ->and($components->diagnostics())->toBe([]);
});

it('qualifies a pinned identity where a class reaches something a client sends differently', function (bool $request, string $expected): void {
    $components = new ComponentRegistry;
    $engine = new StubTypeEngine(classes: [
        PinnedRequestClass::class => new ClassMetadata(PinnedRequestClass::class, [new PropertyMetadata('stock', new ClassT(WidgetStock::class))]),
        // A default fills this in: a client may leave it out, and a reader always gets it.
        WidgetStock::class => new ClassMetadata(WidgetStock::class, [new PropertyMetadata('quantity', ScalarT::int(), initialised: true)]),
    ]);

    (new ComponentHoist)->hoist(new SchemaConverter(DefaultTypeMappers::all(), $engine, $components, request: $request), PinnedRequestClass::class, static fn (): array => ['type' => 'object']);

    expect(array_values($components->schemaIds()))->toBe([$expected]);
})->with([
    'sent' => [true, 'thing.v1#request'],
    'read' => [false, 'thing.v1'],
]);

it('reports a sentence it cannot publish only where it would have published it', function (?array $body, array $expected): void {
    $components = new ComponentRegistry;

    (new ComponentHoist)->hoist(new SchemaConverter([], new NullTypeEngine, $components), FiledNode::class, static fn (): ?array => $body);

    expect(array_column($components->diagnostics(), 'code'))->toBe($expected);
})->with([
    'a body that says nothing of itself' => [['type' => 'object'], ['attribute.property-unsupported']],
    'a class that could not be expanded' => [null, ['attribute.property-unsupported']],
    'a body the mapper described' => [['type' => 'object', 'description' => 'What the mapper knew.'], []],
]);

it('keeps the description a body already has, as every other schema of a class does', function (array $body, string $expected): void {
    $components = new ComponentRegistry;
    $context = new SchemaConverter(DefaultTypeMappers::all(), new NullTypeEngine, $components, new RepresentationPolicy);

    (new ComponentHoist)->hoist($context, DescribedNode::class, static fn (): array => $body);

    expect($components->schemas()['DescribedNode']['description'] ?? null)->toBe($expected)
        ->and(ClassAnnotations::describe($body, DescribedNode::class)[0]['description'] ?? null)->toBe($expected);
})->with([
    'none' => [['type' => 'object'], 'A single retention policy, as the billing system holds it.'],
    'null' => [['type' => 'object', 'description' => null], 'A single retention policy, as the billing system holds it.'],
    'empty' => [['type' => 'object', 'description' => ''], ''],
    'its own' => [['type' => 'object', 'description' => 'Known.'], 'Known.'],
]);
