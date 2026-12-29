<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Support\JsonValue;
use JsonException;

/**
 * The facts read out of a bundle (docs/design/multi-language.md §4), found by the operation they belong to.
 *
 * What cannot be read is left out and named in {@see problems()}, and reading never throws.
 * Nothing here limits how large a bundle may be.
 *
 * @internal
 */
final class FactsBundle
{
    /** The methods an operation may answer, as facts.schema.json lists them. */
    private const array METHODS = ['GET', 'PUT', 'POST', 'DELETE', 'OPTIONS', 'HEAD', 'PATCH', 'TRACE', 'QUERY'];

    /**
     * By method, path, host (`''` for none), then in the order stated.
     *
     * @var array<string, array<string, array<string, list<Fact>>>>
     */
    private array $facts = [];

    private function __construct(private readonly ValueReader $reader) {}

    public static function read(string $json): self
    {
        $reader = new ValueReader;
        $bundle = new self($reader);

        try {
            $root = $reader->object(JsonValue::decode($json), 'bundle');
        } catch (JsonException) {
            $reader->report('bundle', 'is not JSON, or is nested too deeply to read');

            return $bundle;
        }

        if ($root === null) {
            return $bundle;
        }

        $version = $root['facts'] ?? null;
        if (! is_string($version) || preg_match('/\A0\.\d+\z/', $version) !== 1) {
            $reader->report('bundle.facts', 'is not a version this reads, which is 0.x');

            return $bundle;
        }

        $reader->reportUnread($root, ['facts', 'adapter', 'packages', 'types', 'operations'], 'bundle');

        foreach ($reader->list($root['operations'] ?? null, 'operations') as $index => $operation) {
            $bundle->operation($operation, "operations[{$index}]");
        }

        return $bundle;
    }

    /**
     * Everything a bundle says about one operation, in the order it says it. Which of two wins is the draft's to decide.
     *
     * @param  string  $method  upper-case, as a bundle spells it
     * @return list<Fact>
     */
    public function facts(string $method, string $path, ?string $host = null): array
    {
        return $this->facts[$method][$path][$host ?? ''] ?? [];
    }

    /**
     * What was left out and where, each safe to print.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        return $this->reader->problems();
    }

    private function operation(mixed $value, string $at): void
    {
        $operation = $this->reader->object($value, $at);
        if ($operation === null) {
            return;
        }

        $this->reader->reportUnread($operation, ['method', 'path', 'host', 'handler', 'facts'], $at);

        $method = $this->reader->oneOf($operation, 'method', self::METHODS, $at);
        $path = $this->reader->text($operation, 'path', $at);
        $host = array_key_exists('host', $operation) ? $this->reader->text($operation, 'host', $at) : '';

        if ($path !== null && ! str_starts_with($path, '/')) {
            $this->reader->report($at.'.path', 'does not start with a slash');

            return;
        }

        // An operation whose host cannot be read is not the one that answers on every host.
        if ($method === null || $path === null || $host === null) {
            return;
        }

        foreach ($this->reader->list($operation['facts'] ?? null, $at.'.facts') as $index => $fact) {
            $fact = FactReader::read($fact, "{$at}.facts[{$index}]", $this->reader);
            if ($fact !== null) {
                $this->facts[$method][$path][$host][] = $fact;
            }
        }
    }
}
