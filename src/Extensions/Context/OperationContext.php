<?php

declare(strict_types=1);

namespace Docuccino\Core\Extensions\Context;

use Docuccino\Core\Extensions\Contracts\SchemaContext;
use Docuccino\Core\Extensions\Contracts\TypeSchemaConverter;
use Docuccino\Core\Extensions\Contracts\ValidationRulesToSchema;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Provenance\Source;

/**
 * What a step that only writes an operation down may ask of its route: facts already found, and the
 * places to put them. It leaves out every way to find more — the engine, the action's analysis, traces,
 * the action reference, the route-binding lookups and mapping a throw — which stay on {@see RouteContext}. The converters
 * still carry {@see SchemaContext::engine()}, for the mappers they are handed to; a step doesn't call it.
 *
 * An extension is always handed a {@see RouteContext}, and may type-hint this instead to say it needs no more.
 */
interface OperationContext
{
    public function route(): RouteDescriptor;

    public function attributes(): AttributeSet;

    public function document(): DocumentConfig;

    public function components(): ComponentRegistry;

    /** @return list<string> route template parameter names, in template order */
    public function pathParameters(): array;

    /** The operation's stable `x-docuccino.id`, where the pipeline has minted one. */
    public function operationId(): ?string;

    /**
     * The file the action is written in, which the short names in its attributes resolve against; null where unknown.
     * Absolute, so never published: {@see actionSource()} is what a document may carry.
     */
    public function actionFile(): ?string;

    /** Where to say a contribution read off the action came from; null where it can't be placed. */
    public function actionSource(): ?Source;

    public function dependencies(): RouteDependencies;

    public function notes(): RouteNotes;

    /** For what the server sends. */
    public function converter(): TypeSchemaConverter;

    /** For what a client sends. */
    public function requestConverter(): TypeSchemaConverter;

    public function representation(): RepresentationPolicy;

    public function validation(): ValidationRulesToSchema;
}
