<?php

declare(strict_types=1);

use Docuccino\Core\Extensions\Context\AttributeSet;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Context\OperationContext;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Context\RouteDescriptor;
use Docuccino\Core\Inference\ActionRef;
use Docuccino\Core\Tests\Support\StubTypeEngine;

/*
 * A step handed the narrow context and an extension handed the whole one work on the same route: what one writes the
 * other has to find, so each answer is the very object the property holds and never a copy.
 */
it('answers with what the route context holds', function (): void {
    $route = new RouteContext(
        route: new RouteDescriptor(['GET'], '/gadgets/{gadget}'),
        actionRef: new ActionRef('/app/GadgetController.php', 'App\\GadgetController', 'show'),
        attributes: new AttributeSet,
        engine: new StubTypeEngine,
        document: new DocumentConfig('default', []),
        pathParameters: ['gadget'],
        operationId: 'op_gadget',
    );
    $narrow = static fn (OperationContext $context): OperationContext => $context;

    expect($narrow($route)->route())->toBe($route->route)
        ->and($narrow($route)->attributes())->toBe($route->attributes)
        ->and($narrow($route)->document())->toBe($route->document)
        ->and($narrow($route)->components())->toBe($route->components)
        ->and($narrow($route)->pathParameters())->toBe(['gadget'])
        ->and($narrow($route)->operationId())->toBe('op_gadget')
        ->and($narrow($route)->actionFile())->toBe('/app/GadgetController.php');
});

it('has no action file where the action has none, rather than an empty name', function (): void {
    $route = new RouteContext(
        route: new RouteDescriptor(['GET'], '/gadgets'),
        actionRef: new ActionRef('', null, 'index'),
        attributes: new AttributeSet,
        engine: new StubTypeEngine,
        document: new DocumentConfig('default', []),
    );

    expect($route->actionFile())->toBeNull();
});
