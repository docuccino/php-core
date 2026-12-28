<?php

declare(strict_types=1);

use Docuccino\Core\Support\YamlExpansion;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/*
 * symfony/yaml words each of its two bounds on aliases itself and gives them no type, so its text is all there is
 * to tell them by. The first is raised here; the second only exists from 7.4.24 and 8.1.12, so its words are quoted.
 */

it('knows the refusal the installed parser gives a file naming too many aliases', function (): void {
    try {
        Yaml::parse("a: &a [1]\nb:\n".str_repeat("  - *a\n", 5_000));
        $this->fail('Five thousand aliases were read.');
    } catch (ParseException $exception) {
        expect(YamlExpansion::refused($exception))->toBeTrue();
    }
});

it('tells a refused expansion from a mistake in the text', function (string $message, bool $refused): void {
    expect(YamlExpansion::refused(new ParseException($message, 3)))->toBe($refused);
})->with([
    'too many aliases' => ['Maximum number of collection aliases (1000) exceeded. This limit can be increased via the Parser constructor.', true],
    'too many nodes' => ['Maximum number of nodes expanded by collection aliases (45000) exceeded. This limit can be increased via the Parser constructor.', true],
    'nested too deep' => ['Maximum nesting depth of 512 exceeded.', false],
    'an alias to nothing' => ['Reference "a" does not exist.', false],
]);
