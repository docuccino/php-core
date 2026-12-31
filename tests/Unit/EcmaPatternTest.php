<?php

declare(strict_types=1);

use Docuccino\Core\Packs\EcmaPattern;
use Opis\JsonSchema\Validator;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/** Each accepted pattern with a value it matches and one it does not. */
dataset('ecma patterns', [
    'a dot' => ['^.+@.+$', 'a@b', 'ab'],
    'a letter of any script' => ['^\p{L}+$', 'Größe', 'a1'],
    'a capital' => ['^\p{Lu}$', 'Ä', 'ä'],
    'no letter' => ['^\P{L}$', '1', 'a'],
    'a look-ahead' => ['^(?=.*\d)[a-z\d]+$', 'a1', 'ab'],
    'a negative look-ahead' => ['^(?!x)[a-z]+$', 'ab', 'xb'],
    'a named group' => ['^(?<code>[A-Z]+)$', 'AB', 'ab'],
    'the longest name' => ['^(?<'.str_repeat('a', 32).'>b)$', 'b', 'c'],
    'a group left out' => ['^(?:ab){2}$', 'abab', 'ab'],
    'an empty group' => ['^a()(?:)b$', 'ab', 'a b'],
    'counts' => ['^a{1,2}b{2,}c{0}d??$', 'abb', 'ab'],
    'the highest count' => ['^a{0,65535}$', 'aa', 'b'],
    'escaped syntax' => ['^\[\]\{\}\(\)\/\.\*\+\?\|\^\$\\\\$', '[]{}()/.*+?|^$\\', 'x'],
    'escaped syntax in a class' => ['^[\[\]\{\}\(\)\/\.\*\+\?\|\^\$\\\\\-]+$', '[]{}()/.*+?|^$\\-', 'x'],
    'control escapes' => ['^\t\n\r\f\x41$', "\t\n\r\fA", 'x'],
    'control escapes in a class' => ['^[\t\n\r\f\x41-\x43]+$', "\t\n\r\fB", 'D'],
    'sets' => ['^\d\D\w\W\s\S$', '1aa- a', '1aa-aa'],
    'sets in a class' => ['^[\d\s\p{Lu}-]+$', '1 A-', 'a'],
    'all but a class' => ['^[^\w\-.]+$', '@!', 'a'],
    'a hyphen at the end of a class' => ['^[a-c-]+$', 'a-c', 'd'],
    'a hyphen at both ends of a range' => ['^[+--]+$', '+,-', '.'],
    'a circumflex in a class' => ['^[a^]+$', '^a', 'b'],
    'the end alone, not before a line break' => ['^a$', 'a', "a\n"],
    'a word boundary' => ['\bab\b', 'x ab y', 'xaby'],
    'no word boundary' => ['a\Bb', 'ab', 'a b'],
    'text in another script' => ['^[ä-ü]+$', 'öü', 'o'],
    'a character past the first plane' => ['^[😀-😂]$', '😁', '😃'],
    'nothing on one side' => ['^(?:a|)$', '', 'b'],
]);

/** Each refused pattern with what the message says to write. */
dataset('no ecma patterns', [
    'a POSIX class' => ['^[[:alpha:]]+$', 'escape any ['],
    'a possessive star' => ['a*+', 'one count'],
    'a possessive plus' => ['a++', 'one count'],
    'a possessive count' => ['a{2}+', 'one count'],
    'an atomic group' => ['(?>a)', 'write a group as'],
    'an inline flag' => ['(?i)a', 'no inline flag'],
    'a flag for a group' => ['(?i:a)', 'no inline flag'],
    'a comment' => ['a(?#b)', 'write a group as'],
    'a PHP named group' => ['(?P<a>b)', '(?<name>'],
    'a name in another script' => ['(?<ⸯ>x)', 'its name'],
    'a name with a dollar sign' => ['(?<$a>b)', 'its name'],
    'a name over 32 characters' => ['(?<'.str_repeat('a', 33).'>b)', 'up to 32'],
    'a name given twice' => ['(?<a>b)(?<a>c)', 'each name once'],
    'the PHP start' => ['\Aa', '^ and $'],
    'the PHP end' => ['a\z', '^ and $'],
    'the PHP end before a line break' => ['a\Z', '^ and $'],
    'a horizontal space' => ['\h', 'escape only'],
    'a vertical tab, which PCRE reads as any line break' => ['\v', 'escape only'],
    'a control letter' => ['\cJ', 'escape only'],
    'a null' => ['\0', 'escape only'],
    'a backspace in a class' => ['[\b]', 'write a class'],
    'a quoted run' => ['\Qa\E', 'escape only'],
    'an escaped letter with no meaning' => ['\a', 'escape only'],
    'an escaped hyphen outside a class' => ['a\-b', 'escape only'],
    'an escaped at sign' => ['a\@b', 'escape only'],
    'a code unit' => ['\u0041', 'the character itself'],
    'a code point' => ['\u{1F600}', 'the character itself'],
    'half an escape' => ['\x4', 'escape only'],
    'a property with no braces' => ['\pL', '\p{L}'],
    'a property only PHP has' => ['\p{L&}', '\p{L}'],
    'a category by its long name' => ['\p{Letter}', '\p{L}'],
    'a category by its property' => ['\p{gc=Lu}', '\p{L}'],
    'a script' => ['\p{Script=Greek}', '\p{L}'],
    'a script in the wrong case' => ['\p{Script=GReek}', '\p{L}'],
    'a property a character has or has not' => ['\p{Emoji}', '\p{L}'],
    'a look-behind' => ['(?<=a)b', 'look-behind'],
    'a negative look-behind' => ['(?<!a)b', 'look-behind'],
    'a numbered reference' => ['(a|b)\1', 'back reference'],
    'a named reference' => ['(?<a>b)\k<a>', 'back reference'],
    'a trailing backslash' => ['a\\', 'escape only'],
    'an open group' => ['(a', 'close every group'],
    'a closing bracket alone' => ['a)', 'stands for itself'],
    'an open class' => ['[a', 'write a class'],
    'an empty class' => ['[]', 'something in it'],
    'all but nothing' => ['[^]', 'something in it'],
    'a bracket in a class' => ['[[a]', 'escape any ['],
    'a closing square bracket alone' => ['a]', 'stands for itself'],
    'a brace alone' => ['a{', 'one count'],
    'a closing brace alone' => ['a}', 'stands for itself'],
    'a count with no least' => ['a{,2}', 'one count'],
    'a count in other digits' => ['a{٣}', 'one count'],
    'a count the wrong way round' => ['a{3,2}', 'from low to high'],
    'a count past the highest' => ['a{65536}', 'up to 65535'],
    'a count of nothing' => ['*a', 'one count'],
    'a count of a count' => ['a{1}{2}', 'one count'],
    'a count of the start' => ['^*', 'one count'],
    'a count of a look-ahead' => ['(?=a)*', 'one count'],
    'a range the wrong way round' => ['[z-a]', 'from low to high'],
    'a range from a set' => ['[\d-z]', 'write a class'],
    'a range to a set' => ['[a-\d]', 'write a class'],
    'bytes that are no text' => ["\xff", 'UTF-8'],
]);

it('accepts what the validator reads as ECMA-262 does', function (string $pattern, string $match, string $other): void {
    $schema = (object) ['type' => 'string', 'pattern' => $pattern];

    expect(EcmaPattern::advice($pattern))->toBeNull()
        ->and((new Validator)->validate($match, $schema)->isValid())->toBeTrue()
        ->and((new Validator)->validate($other, $schema)->isValid())->toBeFalse();
})->with('ecma patterns');

it('refuses the rest, and says what to write', function (string $pattern, string $says): void {
    expect(EcmaPattern::advice($pattern))->toContain($says);
})->with('no ecma patterns');

/** The categories it takes are written out, so PCRE and JavaScript are both asked for each. */
it('accepts nothing a JavaScript engine or the validator refuses, nor reads it otherwise', function (): void {
    $node = (new ExecutableFinder)->find('node');
    if ($node === null) {
        $this->markTestSkipped('needs node');
    }

    $patterns = [];
    foreach (range(0x20, 0x7E) as $code) {
        $character = chr($code);
        array_push($patterns, $character, '\\'.$character, '['.$character.']', '[^'.$character.']', '[\\'.$character.']', 'a'.$character.'+', '(?'.$character.'a)', 'a{1'.$character.'}', '[!-'.$character.']', '[a'.$character.'-z]');
    }
    foreach (range('A', 'Z') as $major) {
        array_push($patterns, '\p{'.$major.'}', ...array_map(static fn (string $minor): string => '\p{'.$major.$minor.'}', [...range('a', 'z'), 'C', '&']));
    }
    // A fixed seed, so a pattern that fails today fails tomorrow.
    $random = new Randomizer(new Mt19937(20261231));
    $parts = ['a', 'b', '-', '1', '.', '^', '$', '|', '(', ')', '(?:', '(?=', '(?!', '(?<n>', '[', '[^', ']', '{', '}', '{2}', '{1,}', ',', '*', '+', '?', '\\', '\d', '\W', '\b', '\p{L}', '\x41', '\n', '\]', '\-', ':', 'é', '😀'];
    for ($i = 0; $i < 20_000; $i++) {
        $pattern = '';
        for ($length = $random->getInt(1, 8); $length > 0; $length--) {
            $pattern .= $parts[$random->getInt(0, count($parts) - 1)];
        }
        $patterns[] = $pattern;
    }

    $accepted = array_values(array_unique(array_filter($patterns, static fn (string $pattern): bool => EcmaPattern::advice($pattern) === null)));
    $values = ['', 'a', 'b', 'ab', 'aab', 'ba', '1', '-', 'a1', 'A', '^', '$', ':', ',', '\\', ']', '[', '{', '}', "\n", ' ', 'é', '😀', 'aa😀b', '(', '/'];

    $process = new Process([$node, '-e', 'const [ps, vs] = JSON.parse(require("fs").readFileSync(0, "utf8")); console.log(JSON.stringify(ps.map(p => { try { const r = new RegExp(p, "u"); return vs.map(v => r.test(v)) } catch { return null } })))']);
    $process->setInput(json_encode([$accepted, $values], JSON_THROW_ON_ERROR));
    $process->mustRun();
    $expected = array_combine($accepted, json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));

    // PCRE's sets hold every script and ECMA-262's only ASCII, so `é` parts them; every other value must not.
    $read = [];
    $script = array_search('é', $values, true);
    foreach ($accepted as $pattern) {
        $schema = (object) ['pattern' => $pattern];
        $read[$pattern] = array_map(static fn (string $value): bool => (new Validator)->validate($value, $schema)->isValid(), $values);
        if (preg_match('/\\\\[dDwWsSbB]/', $pattern) === 1 && is_array($expected[$pattern])) {
            $read[$pattern][$script] = $expected[$pattern][$script];
        }
    }

    expect(count($accepted))->toBeGreaterThan(1000)->and($read)->toBe($expected);
});
