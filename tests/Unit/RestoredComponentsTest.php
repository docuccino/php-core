<?php

declare(strict_types=1);

use Docuccino\Core\Document\Operation;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Pipeline\OperationFragment;
use Docuccino\Core\Pipeline\RestoredComponents;

/*
 * What a fragment stored has to mean the same wherever it is put back: following any reference it makes leads to the
 * body it led to when it was stored, whatever the slots on the way are called now.
 */
beforeEach(function (): void {
    $this->ref = static fn (string $name, string $kind = 'schemas'): array => ['$ref' => "#/components/{$kind}/{$name}"];

    /** A fragment whose operation answers with `$answer`. */
    $this->fragment = static fn (array $answer, array $components): OperationFragment => new OperationFragment(
        '/a', 'get', Operation::fromArray(['responses' => ['200' => $answer]]), 'GET /a', ...$components,
    );
    $this->answers = static fn (array $schema): array => ['description' => 'OK', 'content' => ['application/json' => ['schema' => $schema]]];
    $this->schemaOf = static fn (OperationFragment $fragment): array => $fragment->operation->toArray()['responses']['200']['content']['application/json']['schema'];
});

it('keeps two chains of bodies apart that differ only in the class at their end', function (): void {
    $chain = fn (string $class, string $value): OperationFragment => ($this->fragment)(($this->answers)(($this->ref)('Outer')), [
        'componentSchemas' => ['Outer' => ['anyOf' => [($this->ref)('Inner')]], 'Inner' => ['type' => 'array', 'items' => ($this->ref)('Post')], 'Post' => ['const' => $value]],
        'componentSchemaIds' => ['Post' => $class],
    ]);
    $components = new ComponentRegistry;
    RestoredComponents::restore($chain('App\Post', 'draft'), $components);
    $restored = RestoredComponents::restore($chain('App\Other\Post', 'letter'), $components);

    expect(($this->schemaOf)($restored))->toBe(($this->ref)('Outer_2'))
        ->and($components->schemas())->toEqual([
            'Post' => ['const' => 'draft'],
            'Inner' => ['type' => 'array', 'items' => ($this->ref)('Post')],
            'Outer' => ['anyOf' => [($this->ref)('Inner')]],
            'Post_2' => ['const' => 'letter'],
            'Inner_2' => ['type' => 'array', 'items' => ($this->ref)('Post_2')],
            'Outer_2' => ['anyOf' => [($this->ref)('Inner_2')]],
        ]);
});

it('files one body for two fragments whose slots for the class in it differ', function (): void {
    $stored = fn (string $slot): OperationFragment => ($this->fragment)(($this->answers)(($this->ref)('Thing')), [
        'componentSchemas' => ['Thing' => ['items' => ($this->ref)($slot)], $slot => ['const' => 'draft']],
        'componentSchemaIds' => [$slot => 'App\Post'],
        'componentSchemaBases' => ['Thing' => 'Thing', $slot => 'Post'],
    ]);
    $components = new ComponentRegistry;
    RestoredComponents::restore($stored('Post'), $components);
    RestoredComponents::restore($stored('Post_2'), $components);

    expect($components->schemas())->toEqual(['Post' => ['const' => 'draft'], 'Thing' => ['items' => ($this->ref)('Post')]]);
});

it('restores classes that refer to each other through a body with no class', function (): void {
    $components = new ComponentRegistry;
    $components->registerSchema('Node', ['type' => 'string'], 'App\Other\Node');
    RestoredComponents::restore(($this->fragment)(($this->answers)(($this->ref)('Node')), [
        'componentSchemas' => ['Node' => ['items' => ($this->ref)('Wrap')], 'Wrap' => ['anyOf' => [($this->ref)('Leaf'), ($this->ref)('Node')]], 'Leaf' => ['items' => ($this->ref)('Node')]],
        'componentSchemaIds' => ['Node' => 'App\Node', 'Leaf' => 'App\Leaf'],
    ]), $components);

    expect($components->schemas())->toEqual([
        'Node' => ['type' => 'string'],
        'Node_2' => ['items' => ($this->ref)('Wrap')],
        'Wrap' => ['anyOf' => [($this->ref)('Leaf'), ($this->ref)('Node_2')]],
        'Leaf' => ['items' => ($this->ref)('Node_2')],
    ]);
});

it('keeps shared responses apart that differ only in the class they hold, however deep', function (): void {
    $shared = fn (string $class, string $value): OperationFragment => ($this->fragment)(($this->ref)('Outer', 'responses'), [
        'componentSchemas' => ['Post' => ['const' => $value]],
        'componentSchemaIds' => ['Post' => $class],
        'componentResponses' => ['Outer' => ($this->ref)('Shared', 'responses'), 'Shared' => ($this->answers)(($this->ref)('Post'))],
    ]);
    $components = new ComponentRegistry;
    RestoredComponents::restore($shared('App\Post', 'draft'), $components);
    $restored = RestoredComponents::restore($shared('App\Other\Post', 'letter'), $components);

    expect($restored->operation->toArray()['responses']['200'])->toBe(($this->ref)('Outer_2', 'responses'))
        ->and($components->responses())->toBe([
            'Shared' => ($this->answers)(($this->ref)('Post')),
            'Outer' => ($this->ref)('Shared', 'responses'),
            'Shared_2' => ($this->answers)(($this->ref)('Post_2')),
            'Outer_2' => ($this->ref)('Shared_2', 'responses'),
        ]);
});

it('earns a suffix again rather than keep the one it was stored with', function (): void {
    $components = new ComponentRegistry;
    $restored = RestoredComponents::restore(($this->fragment)(($this->ref)('Shared_2', 'responses'), [
        'componentResponses' => ['Shared_2' => ['description' => 'S']],
        'componentResponseBases' => ['Shared_2' => 'Shared'],
        'componentSecuritySchemes' => ['passport_2' => ['type' => 'oauth2']],
        'componentSecuritySchemeBases' => ['passport_2' => 'passport'],
    ]), $components);

    expect($restored->operation->toArray()['responses']['200'])->toBe(($this->ref)('Shared', 'responses'))
        ->and($components->responseBases())->toBe(['Shared' => 'Shared'])
        ->and($components->securitySchemeBases())->toBe(['passport' => 'passport']);
});

/** Only an extension that writes the `$ref` out makes one; its name is taken here by a type it does not mean. */
it('points a body with no class back at itself where its name is taken', function (): void {
    $components = new ComponentRegistry;
    $components->registerSchema('Tree', ['type' => 'string'], 'App\Tree');
    $restored = RestoredComponents::restore(($this->fragment)(($this->answers)(($this->ref)('Tree')), [
        'componentSchemas' => ['Tree' => ['items' => ($this->ref)('Branch')], 'Branch' => ['anyOf' => [($this->ref)('Tree'), ($this->ref)('Branch')]]],
    ]), $components);

    expect(($this->schemaOf)($restored))->toBe(($this->ref)('Tree_2'))
        ->and($components->schemas())->toEqual([
            'Tree' => ['type' => 'string'],
            'Tree_2' => ['items' => ($this->ref)('Branch')],
            'Branch' => ['anyOf' => [($this->ref)('Tree_2'), ($this->ref)('Branch')]],
        ]);
});
