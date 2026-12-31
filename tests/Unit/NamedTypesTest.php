<?php

declare(strict_types=1);

use Docuccino\Core\Extensions\BuiltIn\ClassTypeToSchema;
use Docuccino\Core\Extensions\BuiltIn\DefaultTypeMappers;
use Docuccino\Core\Extensions\BuiltIn\EnumSchema;
use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Extensions\Context\RouteDependencies;
use Docuccino\Core\Extensions\Schema\ComponentHoist;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Extensions\Schema\EnumComponent;
use Docuccino\Core\Extensions\Schema\NamedTypes;
use Docuccino\Core\Extensions\Schema\ReflectedTypes;
use Docuccino\Core\Extensions\Schema\SchemaConverter;
use Docuccino\Core\Inference\ClassMetadata;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\EnumT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\NullTypeEngine;
use Docuccino\Core\Inference\PropertyMetadata;
use Docuccino\Core\Tests\Fixtures\DescribedStatus;
use Docuccino\Core\Tests\Fixtures\PinnedRequestClass;
use Docuccino\Core\Tests\Fixtures\WidgetStock;
use Docuccino\Core\Tests\Support\OutsideSchemaContext;
use Docuccino\Core\Tests\Support\StatedTypes;
use Docuccino\Core\Tests\Support\StubTypeEngine;

it('publishes an enum from what the lookup says, without PHP knowing the type', function (): void {
    $components = new ComponentRegistry;
    $dependencies = new RouteDependencies;
    $converter = new SchemaConverter([new EnumSchema], new NullTypeEngine, $components, new RepresentationPolicy, $dependencies, types: new StatedTypes);

    expect($converter->toSchema(new EnumT(StatedTypes::ENUM))->schema)->toBe(['$ref' => '#/components/schemas/InvoiceStatus'])
        ->and($components->schemas()['InvoiceStatus'])->toEqual([
            'type' => 'integer',
            'enum' => [0, 1],
            'x-enumDescriptions' => (object) ['0' => 'Still owed.', '1' => 'Paid in full.'],
            'x-enum-descriptions' => ['Still owed.', 'Paid in full.'],
            'x-enum-varnames' => ['Open', 'Settled'],
            'x-enumNames' => ['Open', 'Settled'],
            'description' => 'Whether an invoice is paid.',
        ])
        ->and($components->schemaIds())->toBe(['InvoiceStatus' => 'billing-status'])
        ->and($dependencies->files())->toEqualCanonicalizing(['billing/cases', 'billing/status']);
});

it('states an enum inline, and its sentence alone, from what the lookup says', function (): void {
    $components = new ComponentRegistry;
    $dependencies = new RouteDependencies;
    $converter = new SchemaConverter([new EnumSchema], new NullTypeEngine, $components, new RepresentationPolicy(enumComponents: false), $dependencies, types: new StatedTypes);

    expect(EnumComponent::description(StatedTypes::ENUM, $converter))->toBe('Whether an invoice is paid.')
        ->and($dependencies->files())->toBe(['billing/status'])
        ->and($converter->toSchema(new EnumT(StatedTypes::ENUM))->schema)->toEqual([
            'type' => 'integer',
            'enum' => [0, 1],
            'x-enumDescriptions' => (object) ['0' => 'Still owed.', '1' => 'Paid in full.'],
            'x-enum-descriptions' => ['Still owed.', 'Paid in full.'],
            'x-enum-varnames' => ['Open', 'Settled'],
            'x-enumNames' => ['Open', 'Settled'],
            'description' => 'Whether an invoice is paid.',
        ])
        ->and($components->schemas())->toBe([]);
});

it('asks for the name and identity only to mint the component, and for a report of them only inline', function (): void {
    $asked = static function (bool $components, callable $ask): array {
        $types = new StatedTypes;
        $ask(new SchemaConverter([], new NullTypeEngine, new ComponentRegistry, new RepresentationPolicy(enumComponents: $components), types: $types));

        return array_values(array_intersect($types->asked, ['componentName', 'publishedId', 'unreadableIdentity']));
    };
    $body = static fn (SchemaConverter $context) => EnumComponent::body(StatedTypes::ENUM, $context);

    expect($asked(true, $body))->toBe([])
        ->and($asked(false, $body))->toBe(['unreadableIdentity'])
        ->and($asked(true, static fn (SchemaConverter $context) => EnumComponent::reference(StatedTypes::ENUM, ['enum' => [0, 1]], $context)))
        ->toBe(['componentName', 'publishedId']);
});

it('hoists a type from what the lookup says, asking for its sentence only where the body has none', function (): void {
    $hoisted = static function (?array $body): array {
        $types = new StatedTypes;
        $components = new ComponentRegistry;
        $dependencies = new RouteDependencies;
        $result = (new ComponentHoist)->hoist(new SchemaConverter([], new NullTypeEngine, $components, new RepresentationPolicy, $dependencies, types: $types), StatedTypes::ENUM, static fn (): ?array => $body);

        return [$result->schema, $components->schemas(), $components->schemaIds(), $dependencies->files(), $types->asked];
    };
    $ref = ['$ref' => '#/components/schemas/InvoiceStatus'];
    $asked = ['publishedId', 'componentName', 'declarationFiles'];
    $stated = ['type' => 'object', 'description' => 'Whether an invoice is paid.'];

    expect($hoisted(['type' => 'object']))->toBe([$ref, ['InvoiceStatus' => $stated], ['InvoiceStatus' => 'billing-status'], ['billing/status'], [...$asked, 'description']])
        ->and($hoisted(['description' => 'Known.']))->toBe([$ref, ['InvoiceStatus' => ['description' => 'Known.']], ['InvoiceStatus' => 'billing-status'], ['billing/status'], $asked])
        ->and($hoisted(null))->toBe([$stated, [], [], ['billing/status'], [...$asked, 'description']]);
});

it('publishes an object, and what a type is limited to, from what the lookup says', function (bool $request): void {
    $components = new ComponentRegistry;
    $dependencies = new RouteDependencies;
    $converter = new SchemaConverter([new EnumSchema, ...DefaultTypeMappers::all()], new NullTypeEngine, $components, new RepresentationPolicy, $dependencies, $request, new StatedTypes);
    $ref = ['$ref' => '#/components/schemas/Invoice'];

    expect($converter->toSchema(new ClassT(StatedTypes::SEALED))->schema)->toBe(['$ref' => '#/components/schemas/Document'])
        ->and($components->schemas()['Document'])->toBe($ref)
        ->and($components->schemas()['Invoice'])->toBe([
            'type' => 'object',
            'properties' => [
                'number' => ['type' => 'integer', 'description' => 'Unique per customer.', 'example' => 7, 'x-docuccino' => ['mock' => ['faker' => 'randomNumber']]],
                'status' => ['$ref' => '#/components/schemas/InvoiceStatus'],
                'replaces' => ['anyOf' => [$ref, ['type' => 'null']]],
            ],
            // A client may leave out what a default supplies or what may be null; a response always writes all three.
            'required' => $request ? ['number'] : ['number', 'status', 'replaces'],
        ])
        ->and($components->schemaIds()['Invoice'])->toBe($request ? 'Billing.Invoice#request' : 'Billing.Invoice')
        ->and($components->schemaIds()['Document'])->toBe($request ? 'Billing.Document#request' : 'Billing.Document')
        ->and(array_column($components->diagnostics(), 'code'))->toBe([
            'hidden.number.status.replaces.margin.ledger',
            'docblock.example-untypable',
            'prose.number.status.replaces',
            'mock.number.status.replaces',
        ])
        ->and($components->diagnostics()[1]->message)->toContain('the invoice::$number')
        ->and($dependencies->files())->toContain('billing/shape', 'billing/cases', 'billing/status');
})->with(['read by a client' => false, 'sent by one' => true]);

it('asks about an object in the order its schema is written, and nothing the side being written does not need', function (): void {
    $types = new StatedTypes;
    $converter = new SchemaConverter([new ClassTypeToSchema], new NullTypeEngine, new ComponentRegistry, types: $types);
    $converter->toSchema(new ClassT(StatedTypes::OBJECT));

    // With no mapper for the enum or the union, every question left is about the object.
    expect($types->asked)->toBe([
        'plainValue', 'sealed', 'publishedId', 'componentName', 'declarationFiles', 'properties', 'hiddenProperties',
        'hidesProperty', 'writesProperty', 'hidesProperty', 'writesProperty', 'hidesProperty', 'writesProperty',
        'hidesProperty', // the ledger; the margin is already out by name
        'unmatchedHidden', 'publishableName', 'propertyProse', 'mockHints', 'description',
    ]);
});

it('publishes a type sent as a plain value as the lookup says, except where a client would send it', function (): void {
    $published = static fn (bool $request): array => (new SchemaConverter([new ClassTypeToSchema], new NullTypeEngine, new ComponentRegistry, request: $request, types: new StatedTypes))->toSchema(new ClassT(StatedTypes::PLAIN))->schema;

    expect($published(false))->toBe(['type' => 'string'])
        ->and($published(true))->toBe(['type' => 'object']);
});

it('answers a context written outside this repository as it answers its own', function (): void {
    $published = static function (bool $outside): array {
        $components = new ComponentRegistry;
        $converter = new SchemaConverter([], new NullTypeEngine, $components);
        $result = (new EnumSchema)->toSchema(new EnumT(DescribedStatus::class), $outside ? new OutsideSchemaContext($converter) : $converter);

        return [$result?->schema, $components->schemas()];
    };

    // The analyser is the context's own, wherever the context comes from.
    $engine = new StubTypeEngine(classes: [WidgetStock::class => new ClassMetadata(WidgetStock::class, [new PropertyMetadata('quantity', ScalarT::int())])]);
    $components = new ComponentRegistry;
    (new ClassTypeToSchema)->toSchema(new ClassT(WidgetStock::class), new OutsideSchemaContext(new SchemaConverter(DefaultTypeMappers::all(), $engine, $components)));

    expect($components->schemas()['WidgetStock'])->toBe(['type' => 'object', 'properties' => ['quantity' => ['type' => 'integer']], 'required' => ['quantity']])
        ->and($published(true))->toEqual($published(false))
        ->and($published(true)[0])->toBe(['$ref' => '#/components/schemas/DescribedStatus'])
        ->and($published(true)[1]['DescribedStatus']['description'])->toBe('How far through review a submission has got.');
});

it('joins a facet to an identity the way the core splits them', function (NamedTypes $types, string $name, string $id): void {
    expect($types->publishedId($name))->toBe($id)
        ->and($types->publishedId($name, 'request'))->toBe($id.'#request');
})->with([
    'reflected' => [new ReflectedTypes, WidgetStock::class, WidgetStock::class],
    'reflected, pinned' => [new ReflectedTypes, PinnedRequestClass::class, 'thing.v1'],
    'stated' => [new StatedTypes, StatedTypes::ENUM, 'billing-status'],
]);
