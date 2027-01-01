<?php

declare(strict_types=1);

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Extensions\BuiltIn\ReferencedSchemaDescriptions;
use Docuccino\Core\Extensions\BuiltIn\SharedErrorResponses;
use Docuccino\Core\Extensions\Context\DocumentContext;
use Docuccino\Core\Extensions\Contracts\DocumentTransformer;
use Docuccino\Core\Extensions\Document\UirDocumentDraft;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;
use Docuccino\Core\Extensions\Ordering\TransformerOrder;
use Docuccino\Core\Links\ResponseLinkAssembly;
use Docuccino\Core\Lint\OperationIdStyleLint;
use Docuccino\Core\Versioning\ApiVersionHeader;
use Docuccino\Core\Versioning\ApiVersionTransformer;
use Docuccino\Core\Versioning\DeclaredVersions;
use Docuccino\Core\Workflows\WorkflowAssembly;

abstract class OrderedTransformer implements DocumentTransformer
{
    public function transform(UirDocumentDraft $document, DocumentContext $context): void {}
}

final class OrderPlain extends OrderedTransformer {}

#[ExtensionOrder(before: [ReferencedSchemaDescriptions::class])]
final class OrderBeforeDescriptions extends OrderedTransformer {}

#[ExtensionOrder(after: [SharedErrorResponses::class, ReferencedSchemaDescriptions::class])]
final class OrderAfterTheFirst extends OrderedTransformer {}

#[ExtensionOrder(before: [ApiVersionTransformer::class, WorkflowAssembly::class, OperationIdStyleLint::class])]
final class OrderBeforeTheRest extends OrderedTransformer {}

#[ExtensionOrder(after: [WorkflowAssembly::class])]
final class OrderAfterWorkflows extends OrderedTransformer {}

#[ExtensionOrder(priority: Priorities::LAST, before: [ApiVersionTransformer::class])]
final class OrderLastBeforeVersioning extends OrderedTransformer {}

#[ExtensionOrder(before: [SharedErrorResponses::class])]
final class OrderBeforeSharedErrors extends OrderedTransformer {}

#[ExtensionOrder(after: [ApiVersionTransformer::class])]
final class OrderAfterVersioning extends OrderedTransformer {}

#[ExtensionOrder(after: [OperationIdStyleLint::class])]
final class OrderAfterLint extends OrderedTransformer {}

#[ExtensionOrder(priority: Priorities::FIRST)]
final class OrderFirst extends OrderedTransformer {}

#[ExtensionOrder(priority: Priorities::LAST)]
final class OrderLast extends OrderedTransformer {}

#[ExtensionOrder(priority: Priorities::LATE)]
final class OrderLate extends OrderedTransformer {}

#[ExtensionOrder(priority: Priorities::LATE)]
final class AaOrderLate extends OrderedTransformer {}

#[ExtensionOrder(priority: Priorities::LATE + 1)]
final class OrderALittleLater extends OrderedTransformer {}

#[ExtensionOrder(after: [OrderPlain::class])]
final class OrderAfterOwn extends OrderedTransformer {}

final class AaOrderPlain extends OrderedTransformer {}

/*
 * An author writes a transformer for the document their code makes. So it runs once that document is whole, which is
 * after errors are shared, and before it is turned into an older version, whatever it says of its order.
 */

$builtIn = [new OperationIdStyleLint, new WorkflowAssembly, new ResponseLinkAssembly, new ApiVersionTransformer(new DeclaredVersions, new ApiVersionHeader), new ReferencedSchemaDescriptions, new SharedErrorResponses];
$names = static fn (array $transformers): array => array_map(static fn (DocumentTransformer $transformer): string => $transformer::class, $transformers);
$core = static fn (string ...$own): array => [SharedErrorResponses::class, ReferencedSchemaDescriptions::class, ...$own, ApiVersionTransformer::class, ResponseLinkAssembly::class, WorkflowAssembly::class, OperationIdStyleLint::class];

it('keeps its own in their order, with or without others', function () use ($builtIn, $names, $core): void {
    expect($names(TransformerOrder::arrange($builtIn, [])))->toBe($core())
        ->and($names(TransformerOrder::arrange(array_reverse($builtIn), [new OrderPlain])))->toBe($core(OrderPlain::class));
});

it('runs an application\'s in one place, whatever it asks for', function (DocumentTransformer $own, bool $isReported) use ($builtIn, $names, $core): void {
    $reported = TransformerOrder::unheeded($builtIn, [$own]);

    expect($names(TransformerOrder::arrange($builtIn, [$own])))->toBe($core($own::class))
        ->and(array_map(static fn (Diagnostic $diagnostic): string => $diagnostic->code, $reported))->toBe($isReported ? ['extension.order-unheeded'] : []);
    if ($isReported) {
        expect($reported[0]->message)->toContain($own::class, 'after errors are shared and before an older version of the API is made');
    }
})->with([
    'no order' => [new OrderPlain, false],
    'before the first' => [new OrderBeforeSharedErrors, true],
    'before the second' => [new OrderBeforeDescriptions, true],
    'after the first two, which holds' => [new OrderAfterTheFirst, false],
    'before later ones, which holds' => [new OrderBeforeTheRest, false],
    'after versioning' => [new OrderAfterVersioning, true],
    'after workflows' => [new OrderAfterWorkflows, true],
    'after one that ends the list' => [new OrderAfterLint, true],
    // It says what it is above and not that it is first, so nothing it states is untrue.
    'first' => [new OrderFirst, false],
    'last' => [new OrderLast, true],
    'last, and before versioning, which holds' => [new OrderLastBeforeVersioning, false],
    // At LATE the name decided: one sorted before versioning ran there already, and one sorted after it did not.
    'late, by a name after ours' => [new OrderLate, true],
    'late, by a name before ours' => [new AaOrderLate, false],
    'a little later than the rest' => [new OrderALittleLater, false],
]);

it('orders an application\'s among themselves', function () use ($builtIn, $names, $core): void {
    $own = [new OrderLast, new OrderAfterOwn, new OrderPlain, new AaOrderPlain, new OrderFirst];

    expect($names(TransformerOrder::arrange($builtIn, $own)))->toBe($core(OrderFirst::class, AaOrderPlain::class, OrderPlain::class, OrderAfterOwn::class, OrderLast::class))
        ->and(TransformerOrder::unheeded($builtIn, [new OrderAfterOwn]))->toBe([]);
});

it('reports a class once, however often it is registered', function () use ($builtIn): void {
    expect(TransformerOrder::unheeded($builtIn, [new OrderLast, new OrderLast]))->toHaveCount(1);
});
