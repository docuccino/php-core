<?php

declare(strict_types=1);

use Docuccino\Attributes\Description;
use Docuccino\Attributes\Summary;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Extensions\Context\AttributeSet;

/*
 * The set keeps method-over-class precedence positionally, and records which entries were INHERITED so
 * a reader can tell what the author wrote on the action itself — a diagnostic about a class-level
 * declaration would otherwise fire once per action under it.
 */
it('lists every instance most-specific first, inherited ones included', function (): void {
    $set = new AttributeSet([$own = new Description(text: 'On the action.')]);
    $set->add($inherited = new Description(text: 'On the controller.'), inherited: true);

    expect($set->all(Description::class))->toBe([$own, $inherited])
        ->and($set->first(Description::class))->toBe($own)
        ->and($set->has(Description::class))->toBeTrue();
});

it('keeps only what the subject itself declared', function (): void {
    $set = new AttributeSet;
    $set->add($own = new Description(text: 'On the action.'));
    $set->add(new Description(text: 'On the controller.'), inherited: true);
    $set->add(new Summary('On the controller.'), inherited: true);

    expect($set->direct(Description::class))->toBe([$own])
        // Inherited-only, so nothing the author could correct where the action stands.
        ->and($set->direct(Summary::class))->toBe([])
        ->and($set->direct(stdClass::class))->toBe([]);
});

it('knows the nearest level that holds a declaration, and what is on it', function (): void {
    $set = new AttributeSet;
    $set->add($first = new Description(text: 'On the class.'), inherited: true, level: 1);
    $set->add($second = new Description(text: 'On the class too.'), inherited: true, level: 1);
    $set->add(new Description(text: 'On its parent.'), inherited: true, level: 2);
    $set->add(new Summary('On its parent.'), inherited: true, level: 2);
    $set->unread[Summary::class] = ['level' => 0, 'report' => new Diagnostic(Severity::Warning, 'attribute.unreadable', 'Not built.')];

    expect($set->nearest(Description::class))->toBe([$first, $second])
        ->and($set->nearest(stdClass::class))->toBe([])
        ->and($set->level(Description::class))->toBe(1)
        // One PHP could not build was still written there.
        ->and($set->level(Summary::class))->toBe(0)
        ->and($set->level(stdClass::class))->toBe(PHP_INT_MAX)
        ->and($set->nearest(Summary::class))->toBe([]);

    // Whatever the order they were added in.
    $set->add($own = new Description(text: 'On the action.'));
    expect($set->nearest(Description::class))->toBe([$own]);
});

it('counts a constructor-supplied declaration as declared on the subject', function (): void {
    // A caller that hands the whole list over — a test, or a collector with nothing to walk — is
    // describing the subject, not an enclosing scope.
    $set = new AttributeSet([$own = new Description(text: 'On the action.')]);

    expect($set->direct(Description::class))->toBe([$own]);
});

it('knows the file each instance is written in, two equal ones apart', function (): void {
    $set = new AttributeSet([$unplaced = new Description(text: 'Same words.')]);
    $set->add($own = new Description(text: 'Same words.'), file: '/app/Action.php');
    $set->add($inherited = new Description(text: 'Same words.'), inherited: true, file: '/app/Base.php');

    expect($set->fileOf($own))->toBe('/app/Action.php')
        ->and($set->fileOf($inherited))->toBe('/app/Base.php')
        ->and($set->fileOf($unplaced))->toBeNull()
        ->and($set->fileOf(new Description(text: 'Same words.')))->toBeNull();
});
