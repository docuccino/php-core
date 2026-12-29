<?php

declare(strict_types=1);

use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Provenance\RootRelativeSourcePathResolver;
use Docuccino\Core\Provenance\Source;

/**
 * `locate()` is the engine-finding → provenance-record crossing. The path rule is proved in
 * RootRelativeSourcePathResolverTest; what these rows prove is that a record is written by that rule.
 */
it('relativizes an absolute file inside the project root', function (): void {
    $source = (new RootRelativeSourcePathResolver('/app/root'))->locate(new SourceLocation('/app/root/modules/Form/FormController.php', 38));

    expect($source->file)->toBe('modules/Form/FormController.php');
    expect($source->line)->toBe(38);
    expect($source->symbol)->toBeNull();
});

it('tolerates a trailing slash on the project root', function (): void {
    $source = (new RootRelativeSourcePathResolver('/app/root/'))->locate(new SourceLocation('/app/root/a.php'));

    expect($source->file)->toBe('a.php');
});

it('degrades a file outside the project root to its name rather than an absolute path', function (): void {
    // The same rule the resolver states: a machine path in a provenance record would make two machines
    // building the same code emit different bytes, so the part that is still true survives and the rest
    // does not. The directory exists nowhere, so there is no package root to relativise against either.
    $source = (new RootRelativeSourcePathResolver('/app/root'))->locate(new SourceLocation('/'.uniqid('docuccino-outside-', true).'/place/a.php'));

    expect($source->file)->toBe('a.php');
});

it('keeps an already-relative file unchanged', function (): void {
    $source = (new RootRelativeSourcePathResolver('/app/root'))->locate(new SourceLocation('modules/Form/FormController.php', 5));

    expect($source->file)->toBe('modules/Form/FormController.php');
    expect($source->line)->toBe(5);
});

it('carries a supplied symbol and drops a normalised (-1) line', function (): void {
    $source = (new RootRelativeSourcePathResolver('/app/root'))->locate(new SourceLocation('/app/root/a.php', -1), 'FormController::index');

    expect($source->line)->toBeNull();
    expect($source->symbol)->toBe('FormController::index');
});

it('still answers an extension that asks the record for itself', function (): void {
    $location = new SourceLocation('/app/root/modules/Form/FormController.php', 38);

    expect(Source::fromLocation($location, '/app/root', 'FormController::index'))
        ->toEqual(new Source('modules/Form/FormController.php', 38, 'FormController::index'));
});
