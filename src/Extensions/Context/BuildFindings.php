<?php

declare(strict_types=1);

namespace Docuccino\Core\Extensions\Context;

use Docuccino\Core\Extensions\Contracts\BuildReporter;
use Docuccino\Core\Pipeline\OperationFragment;

/**
 * What the operations of one document found between them, for a {@see BuildReporter}. It is read off their fragments,
 * so a warm build finds what a cold one did.
 */
final readonly class BuildFindings
{
    /**
     * @internal The pipeline makes it.
     *
     * @param  list<OperationFragment>  $fragments  every operation and webhook
     */
    public function __construct(public DocumentConfig $config, private array $fragments) {}

    /**
     * What was noted on one channel ({@see RouteNotes}): each key with every value noted of it, both in order of name
     * and never of the order the routes were met.
     *
     * @return array<string, list<string>>
     */
    public function noted(string $channel): array
    {
        $noted = [];
        foreach ($this->fragments as $fragment) {
            foreach ($fragment->notes[$channel] ?? [] as $key => $values) {
                $noted[$key] = [...$noted[$key] ?? [], ...$values];
            }
        }
        ksort($noted, SORT_STRING);

        return array_map(static function (array $values): array {
            sort($values, SORT_STRING);

            return array_values(array_unique($values));
        }, $noted);
    }

    /**
     * Whether the document publishes this security scheme. Matched on the definition rather than on its key, because
     * the key is settled at assembly, from the whole set of definitions contesting it.
     *
     * @param  array<string, mixed>  $scheme
     */
    public function publishesSecurityScheme(array $scheme): bool
    {
        return in_array($scheme, $this->config->securitySchemes(), true)
            || array_any($this->fragments, static fn (OperationFragment $fragment): bool => in_array($scheme, $fragment->componentSecuritySchemes, true));
    }
}
