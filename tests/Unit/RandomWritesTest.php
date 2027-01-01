<?php

declare(strict_types=1);

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Facts\FactReader;
use Docuccino\Core\Facts\ValueReader;
use Docuccino\Core\Support\JsonValue;
use Docuccino\Core\Tests\Support\RandomWrites;

/*
 * Whatever an application writes, in whatever order, its facts alone make the same operation. The rows of
 * DirectWritesTest say what each method does; this has them meet.
 */
$json = static fn (mixed $value): string => json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES);

it('makes the same operation of the facts of any writes', function (int $from) use ($json): void {
    $called = [];
    for ($seed = $from; $seed < $from + 250; $seed++) {
        [$kept, $not, $read] = [OperationDraft::keepingFacts(), new OperationDraft, new OperationDraft];
        foreach ([$kept, $not] as $operation) {
            $writes = new RandomWrites($seed);
            $writes->to($operation, 60);
        }
        $called = [...$called, ...$writes->called];

        $reader = new ValueReader;
        foreach (JsonValue::decode($json($kept->factData())) as $index => $fact) {
            FactReader::read($fact, "facts[{$index}]", $reader)?->applyTo($read);
        }
        $written = $json($not->freeze()->toArray());

        expect($reader->problems())->toBe([], "seed {$seed}")
            ->and($json($kept->freeze()->toArray()))->toBe($written, "seed {$seed}")
            ->and($json($read->freeze()->toArray()))->toBe($written, "seed {$seed}");
    }

    expect(array_values(array_diff(array_keys(RandomWrites::methods()), $called)))->toBe([]);
})->with([[0], [250], [500], [750]]);
