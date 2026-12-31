<?php

declare(strict_types=1);

use Docuccino\Core\Pipeline\FragmentCache;
use Docuccino\Core\Pipeline\OperationFragment;

/*
 * The files a fragment is kept by, where an attribute's argument is a constant of another one. Reflection hands
 * over the value and not where it was written, so each row is source, read as the author wrote it.
 */

/** @return list<string> the other files an entry is kept by, for a route whose attributes are in `$code` */
$keptBy = static function (string $code): array {
    $directory = sys_get_temp_dir().'/docuccino-constants-'.uniqid('', true);
    mkdir($directory);
    $written = $directory.'/Written.php';
    file_put_contents($written, "<?php\nnamespace App;\nuse Docuccino\\Core\\Tests\\Fixtures\\Constants\\{BaseWords, Chained, Hue, Inheriting, Looped, SharedWords, Words, WordsContract};\n".$code);

    try {
        (new FragmentCache(true, $directory, 'tool', '1.0.0', 'v1'))->put('key', OperationFragment::fromArray(['path' => '/a', 'method' => 'get', 'operation' => []]), [$written]);
        $stored = json_decode((string) file_get_contents($directory.'/key.json'), true, flags: JSON_THROW_ON_ERROR);
    } finally {
        removeFragmentCacheDir($directory);
    }

    $files = array_map(static fn (array $one): string => basename($one['file'], '.php'), $stored['dependencies']);
    expect(array_shift($files))->toBe('Written');
    sort($files);

    return $files;
};

it('keeps a fragment by the files the constants in an attribute are written in', function (string $code, array $files) use ($keptBy): void {
    expect($keptBy($code))->toBe($files);
})->with([
    'on a class' => ['#[A(Words::PLAIN)] class B {}', ['Words']],
    'on a method' => ['class B { #[A(name: Words::ALL)] function c() {} }', ['Words']],
    'on a property' => ['class B { #[A(Words::PLAIN)] public string $c; }', ['Words']],
    'on a constructor parameter' => ['class B { function __construct(#[A(Words::PLAIN)] public string $c) {} }', ['Words']],
    'on an enum case' => ['enum B { #[A(Words::PLAIN)] case C; }', ['Words']],
    'on a function' => ['$b = #[A(Words::PLAIN)] fn () => 1;', ['Words']],
    'in a list, in an expression' => ["#[A(['b' => 'c '.Words::PLAIN])] class B {}", ['Words']],
    'after a list' => ["#[A(['b'], Words::PLAIN)] class B {}", ['Words']],
    'after a semicolon in quotes' => ["#[A(self::C)] class B { const C = 'b; '.Words::PLAIN; }", ['Words']],
    'an enum case written as one' => ['enum B: string { case C = Words::PLAIN; }', ['Words']],
    'in an object' => ['#[A(new C(Words::PLAIN))] class B {}', ['Words']],
    'an object itself' => ['#[A(new Words)] class B {}', ['Words']],
    'by its whole name' => ['#[A(\Docuccino\Core\Tests\Fixtures\Constants\Words::PLAIN)] class B {}', ['Words']],
    'an enum case, and what its value is written as' => ['#[A(Hue::Red->value)] class B {}', ['Hue', 'Words']],
    'one made of others' => ['#[A(Chained::FIRST)] class B {}', ['Chained', 'Hue', 'Words']],
    'one made of others in a circle' => ['#[A(Looped::ONE)] class B {}', ['Looped', 'LoopedBack', 'Words']],
    'one a parent, an interface or a trait writes' => ['#[A(Inheriting::SHARED)] class B {}', ['BaseWords', 'Inheriting', 'SharedWords', 'WordsContract']],
    'self, made of another' => ['#[A(self::C)] class B { const C = Words::PLAIN; }', ['Words']],
    'parent' => ['class B extends BaseWords { #[A(parent::INHERITED)] public $c; }', ['BaseWords']],
    // `self` in a trait's attribute is the class using it, so what that can inherit counts.
    'what a class with a trait inherits' => ['namespace Docuccino\Core\Tests\Fixtures\Constants; #[A(1)] class Inheriting { use SharedWords; }', ['BaseWords', 'Inheriting', 'SharedWords', 'WordsContract']],
    'a class with a trait and no name' => ['#[A(1)] class B { function c() { return new class { use SharedWords; }; } }', []],
    'what a closure takes' => ['#[A(1)] class B { function c($d) { return function () use ($d) {}; } }', []],
    'a name of a class' => ['#[A(Words::class)] class B {}', []],
    'one the code uses and no attribute does' => ['#[A(1)] class B { function c() { return Words::PLAIN; } }', []],
    'one a switch compares with' => ['#[A(1)] class B { function c($d) { switch ($d) { case Words::PLAIN: return 1; } } }', []],
    'one that is not there' => ['#[A(Missing::NAME)] class B {}', []],
    'source that does not parse' => ['#[A(Words::PLAIN)] class {', []],
]);

it('looks for none where only the build that writes a fragment reads it back', function (): void {
    $directory = temporaryDirectory('constants');
    try {
        file_put_contents($directory.'/Written.php', '<?php #[A(\Docuccino\Core\Tests\Fixtures\Constants\Words::PLAIN)] class B {}');
        FragmentCache::disabled()->writingTo($directory)->put('key', OperationFragment::fromArray(['path' => '/a', 'method' => 'get', 'operation' => []]), [$directory.'/Written.php']);

        expect((string) file_get_contents($directory.'/key.json'))->toContain('Written.php')->not->toContain('Words.php');
    } finally {
        removeTemporaryDirectory($directory);
    }
});
