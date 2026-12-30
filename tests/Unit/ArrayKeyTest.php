<?php

declare(strict_types=1);

use Docuccino\Core\Inference\DType\ArrayKey;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\ListT;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\MapT;
use Docuccino\Core\Inference\DType\NullT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\DType\UnionT;
use Docuccino\Core\Inference\DType\UnknownT;
use Docuccino\Core\TypeGrammar\TypeStringParser;

/**
 * The `array<K, V>` list-vs-map rule, owned here so the docblock grammar and the PHPStan translator
 * cannot answer it differently — both call this rather than carrying a copy. The tradeoff the rule makes
 * for an ambiguous key is argued in docs/design/uir-and-extensions.md §8.
 */
it('answers whether a key can carry an int, over every DType a key can be', function (DType $key, bool $expected): void {
    expect(ArrayKey::mayBeInt($key))->toBe($expected);
})->with([
    // Int-capable.
    'int' => [ScalarT::int(), true],
    'int literal' => [new LiteralT(3), true],
    'array-key (int|string)' => [UnionT::of([ScalarT::int(), ScalarT::string()]), true],
    'union of int literals' => [UnionT::of([new LiteralT(1), new LiteralT(2)]), true],
    'union mixing an int literal in' => [UnionT::of([new LiteralT(1), new LiteralT('a')]), true],
    'union nesting an int a level down' => [UnionT::of([new LiteralT('a'), UnionT::of([ScalarT::int(), new NullT])]), true],
    // Not int-capable — string keys, other scalars, and everything we can't reason about.
    'string' => [ScalarT::string(), false],
    'string literal' => [new LiteralT('a'), false],
    'union of string literals' => [UnionT::of([new LiteralT('a'), new LiteralT('b')]), false],
    'float' => [ScalarT::float(), false],
    'float literal' => [new LiteralT(1.5), false],
    'bool' => [ScalarT::bool(), false],
    'bool literal' => [new LiteralT(true), false],
    'a class name' => [new ClassT('App\\Key'), false],
    'unknown' => [new UnknownT('mixed'), false],
]);

it('turns the key answer into the array DType, keeping the value either way', function (DType $key, string $expected): void {
    $type = ArrayKey::arrayOf($key, ScalarT::string());

    expect($type)->toBeInstanceOf($expected);

    // A list drops the key (a JSON array has none); a map keeps it, so `additionalProperties` and any
    // later re-reading of the key still have it.
    if ($type instanceof MapT) {
        expect($type->key)->toEqual($key)->and($type->value)->toEqual(ScalarT::string());
    } else {
        expect($type)->toEqual(new ListT(ScalarT::string()));
    }
})->with([
    'int key' => [ScalarT::int(), ListT::class],
    'array-key key' => [UnionT::of([ScalarT::int(), ScalarT::string()]), ListT::class],
    'string key' => [ScalarT::string(), MapT::class],
    'unreasonable key' => [new UnknownT('mixed'), MapT::class],
]);

it('keeps the keys of an array of mixed open where they may be ints or strings', function (DType $key, DType $value, string $expected): void {
    // `json_encode` decides on the keys, and `array` names neither them nor the values: `$request->all()` is
    // `{"name":"Ada"}` for one request and `["Ada"]` for the next.
    expect(ArrayKey::arrayOf($key, $value))->toBeInstanceOf($expected);
})->with([
    'array, mixed[], array<array-key, mixed>' => [UnionT::of([ScalarT::int(), ScalarT::string()]), new UnknownT('mixed'), MapT::class],
    'array<int, mixed>' => [ScalarT::int(), new UnknownT('mixed'), ListT::class],
    // A union of ints is still only ints.
    'array<1|2, mixed>' => [UnionT::of([new LiteralT(1), new LiteralT(2)]), new UnknownT('mixed'), ListT::class],
    'array<string, mixed>' => [ScalarT::string(), new UnknownT('mixed'), MapT::class],
    "array<'a'|'b', mixed>" => [UnionT::of([new LiteralT('a'), new LiteralT('b')]), new UnknownT('mixed'), MapT::class],
    'string[]' => [UnionT::of([ScalarT::int(), ScalarT::string()]), ScalarT::string(), ListT::class],
    // The value had a type, which this build could not read; its author still wrote `V[]`.
    'V[] of an unread V' => [UnionT::of([ScalarT::int(), ScalarT::string()]), new UnknownT('translation depth budget exhausted'), ListT::class],
]);

it('reads every spelling of anything under any key as the one type', function (string $written): void {
    expect((new TypeStringParser)->parse($written))->toEqual(new MapT(UnionT::of([ScalarT::int(), ScalarT::string()]), new UnknownT('mixed')));
})->with([
    'mixed[]', '(mixed|null)[]', 'array<mixed>', 'array<?mixed>', 'array<array-key, mixed>', 'array<array-key, ?mixed>',
    'array<array-key, mixed|null>', 'array<int|string, mixed>', 'array<mixed, mixed>', 'array<mixed, ?mixed>', 'non-empty-array<mixed>',
]);
