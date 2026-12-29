<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Patch\Layer;
use Docuccino\Core\Provenance\Source;
use Docuccino\Core\Support\JsonValue;
use Docuccino\Core\Support\PlainText;
use JsonException;
use stdClass;

/**
 * The facts read out of a bundle (docs/design/multi-language.md §4), found by the operation they belong to.
 *
 * A bundle comes from another program, so nothing in it is trusted: what cannot be read is left out and
 * named in {@see problems()}, and reading never throws. No build reads one yet, so a problem is a sentence
 * rather than a diagnostic with a code of its own. The first build to read one owes it that, a cap on its
 * size, and a report for each operation that matches no route.
 *
 * @internal
 */
final class FactsBundle
{
    /** What may end up in an id or a name: something, and no control characters. */
    private const string TEXT = '/\A[^\x00-\x1F\x7F-\x{9F}]+\z/u';

    /** The producers an adapter may speak as. `overlay` and `config` are the core's own. */
    private const string PRODUCER = '/\A(inference|attribute|docblock|fallback|integration:[a-z0-9]([a-z0-9-]*[a-z0-9])?)\z/';

    /** A path from a filesystem root, a drive or a URL, or one that climbs, once `\` is read as `/`. */
    private const string OUTSIDE_PROJECT = '#\A(/|[A-Za-z][A-Za-z0-9+.-]*:)|(\A|/)\.\.(/|\z)#';

    /** The same for a symbol, which starts with its file where a closure has no class. */
    private const string ABSOLUTE_SYMBOL = '#\A(/|[A-Za-z]:/)#';

    /** The methods an operation may answer, as facts.schema.json lists them. */
    private const array METHODS = ['GET', 'PUT', 'POST', 'DELETE', 'OPTIONS', 'HEAD', 'PATCH', 'TRACE', 'QUERY'];

    /** @var list<string> */
    private array $problems = [];

    /**
     * By method, path, host (`''` for none), then what one producer may state once.
     *
     * @var array<string, array<string, array<string, array<string, ParameterFact>>>>
     */
    private array $parameters = [];

    private function __construct() {}

    public static function read(string $json): self
    {
        $bundle = new self;

        try {
            $root = $bundle->object(JsonValue::decode($json), 'bundle');
        } catch (JsonException) {
            $bundle->report('bundle', 'is not JSON, or is nested too deeply to read');

            return $bundle;
        }

        if ($root === null) {
            return $bundle;
        }

        $version = $root['facts'] ?? null;
        if (! is_string($version) || preg_match('/\A0\.\d+\z/', $version) !== 1) {
            $bundle->report('bundle.facts', 'is not a version this reads, which is 0.x');

            return $bundle;
        }

        $bundle->reportUnread($root, ['facts', 'adapter', 'packages', 'types', 'operations'], 'bundle');

        foreach ($bundle->list($root['operations'] ?? null, 'operations') as $index => $operation) {
            $bundle->operation($operation, "operations[{$index}]");
        }

        return $bundle;
    }

    /**
     * The parameters one operation takes, in the order the bundle gives them.
     *
     * @param  string  $method  upper-case, as a bundle spells it
     * @return list<ParameterFact>
     */
    public function parameters(string $method, string $path, ?string $host = null): array
    {
        return array_values($this->parameters[$method][$path][$host ?? ''] ?? []);
    }

    /**
     * What was left out and where, each safe to print.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        return $this->problems;
    }

    private function operation(mixed $value, string $at): void
    {
        $operation = $this->object($value, $at);
        if ($operation === null) {
            return;
        }

        $this->reportUnread($operation, ['method', 'path', 'host', 'handler', 'facts'], $at);

        $method = $this->oneOf($operation, 'method', self::METHODS, $at);
        $path = $this->text($operation, 'path', $at);
        $host = array_key_exists('host', $operation) ? $this->text($operation, 'host', $at) : '';

        if ($path !== null && ! str_starts_with($path, '/')) {
            $this->report($at.'.path', 'does not start with a slash');

            return;
        }

        // An operation whose host cannot be read is not the one that answers on every host.
        if ($method === null || $path === null || $host === null) {
            return;
        }

        foreach ($this->list($operation['facts'] ?? null, $at.'.facts') as $index => $fact) {
            $parameter = $this->fact($fact, "{$at}.facts[{$index}]");
            if ($parameter === null) {
                continue;
            }

            // None of the three can hold a line break, so no two of them share a key.
            $key = $parameter->in."\n".$parameter->name."\n".$parameter->by->producer;
            if (isset($this->parameters[$method][$path][$host][$key])) {
                $this->report("{$at}.facts[{$index}]", 'states a parameter its producer has already stated, so the first stands');
            } else {
                $this->parameters[$method][$path][$host][$key] = $parameter;
            }
        }
    }

    private function fact(mixed $value, string $at): ?ParameterFact
    {
        $fact = $this->object($value, $at);
        $kind = $fact === null ? null : $this->text($fact, 'fact', $at);
        if ($fact === null || $kind === null) {
            return null;
        }

        if ($kind !== 'parameter') {
            $this->report($at, "is a `{$kind}` fact, which is not read");

            return null;
        }

        $this->reportUnread($fact, ['fact', 'affects', 'producer', 'layer', 'name', 'type', 'presence', 'description', 'constraints', 'source'], $at);

        $in = $this->oneOf($fact, 'affects', ['query'], $at);
        $name = $this->text($fact, 'name', $at);
        $scalar = $this->scalar($fact['type'] ?? null, $at.'.type');
        $presence = $this->oneOf($fact, 'presence', ['required', 'optional'], $at);
        $by = $this->contribution($fact, $at);

        if ($in === null || $name === null || $scalar === null || $presence === null || $by === null) {
            return null;
        }

        $description = $fact['description'] ?? null;
        if (array_key_exists('description', $fact) && ! is_string($description)) {
            $this->report($at.'.description', 'is not text');
        }

        return new ParameterFact(
            in: $in,
            name: $name,
            scalar: $scalar,
            required: $presence === 'required',
            by: $by,
            description: is_string($description) ? $description : null,
            notes: array_key_exists('constraints', $fact) ? $this->notes($fact['constraints'], $at.'.constraints') : [],
        );
    }

    /** @return 'string'|'int'|null */
    private function scalar(mixed $value, string $at): ?string
    {
        $type = $this->object($value, $at);
        if ($type === null || $this->oneOf($type, 'kind', ['scalar'], $at) === null) {
            return null;
        }

        $this->reportUnread($type, ['kind', 'scalar'], $at);

        return $this->oneOf($type, 'scalar', ['string', 'int'], $at);
    }

    /**
     * The notes among a parameter's constraints. Any other constraint is left out, which widens what the
     * document says is accepted and so stays true.
     *
     * @return list<string>
     */
    private function notes(mixed $value, string $at): array
    {
        $notes = [];
        foreach ($this->list($value, $at) as $index => $item) {
            $constraint = $this->object($item, "{$at}[{$index}]");
            if ($constraint === null) {
                continue;
            }

            $note = $constraint['note'] ?? null;
            if (($constraint['is'] ?? null) === 'note' && is_string($note) && preg_match('/\S/u', $note) === 1) {
                $this->reportUnread($constraint, ['is', 'note'], "{$at}[{$index}]");
                $notes[] = $note;
            } else {
                $this->report("{$at}[{$index}]", 'is not a constraint this reads');
            }
        }

        return $notes;
    }

    /** @param  array<array-key, mixed>  $fact */
    private function contribution(array $fact, string $at): ?Contribution
    {
        $producer = $fact['producer'] ?? null;
        $label = $fact['layer'] ?? null;
        $layer = is_string($label) ? Layer::fromLabel($label) : null;

        if (! is_string($producer) || preg_match(self::PRODUCER, $producer) !== 1) {
            $this->report($at.'.producer', 'is not one an adapter may name');

            return null;
        }

        if ($layer === null || $layer->value > Layer::Attribute->value) {
            $this->report($at.'.layer', 'is not one an adapter may claim');

            return null;
        }

        return new Contribution($layer, $producer, array_key_exists('source', $fact) ? $this->source($fact['source'], $at.'.source') : null);
    }

    /** Where a fact was found, or null where any of it cannot be published: a fact stands without one. */
    private function source(mixed $value, string $at): ?Source
    {
        $source = $this->object($value, $at);
        $file = $source === null ? null : $this->text($source, 'file', $at);
        if ($source === null || $file === null) {
            return null;
        }

        if (preg_match(self::OUTSIDE_PROJECT, str_replace('\\', '/', $file)) !== 0) {
            $this->report($at.'.file', 'is not a path inside the project');

            return null;
        }

        $line = $source['line'] ?? null;
        if (array_key_exists('line', $source) && (! is_int($line) || $line < 0)) {
            $this->report($at.'.line', 'is not a line number');

            return null;
        }

        $symbol = array_key_exists('symbol', $source) ? $this->text($source, 'symbol', $at) : null;
        if (array_key_exists('symbol', $source) && $symbol === null) {
            return null;
        }

        if ($symbol !== null && preg_match(self::ABSOLUTE_SYMBOL, str_replace('\\', '/', $symbol)) !== 0) {
            $this->report($at.'.symbol', 'starts with an absolute path');

            return null;
        }

        $this->reportUnread($source, ['file', 'line', 'symbol'], $at);

        return new Source($file, is_int($line) ? $line : null, $symbol);
    }

    /**
     * A JSON object's members, or null and a problem. `{}` and an index-keyed object arrive as a stdClass
     * ({@see JsonValue}), so any list here was a JSON array.
     *
     * @return array<array-key, mixed>|null
     */
    private function object(mixed $value, string $at): ?array
    {
        if ($value instanceof stdClass) {
            return get_object_vars($value);
        }

        if (is_array($value) && ! array_is_list($value)) {
            return $value;
        }

        $this->report($at, 'is not an object');

        return null;
    }

    /** @return list<mixed> */
    private function list(mixed $value, string $at): array
    {
        if (is_array($value) && array_is_list($value)) {
            return $value;
        }

        $this->report($at, 'is not a list');

        return [];
    }

    /** @param  array<array-key, mixed>  $object */
    private function text(array $object, string $member, string $at): ?string
    {
        $value = $object[$member] ?? null;
        if (is_string($value) && preg_match(self::TEXT, $value) === 1) {
            return $value;
        }

        $this->report("{$at}.{$member}", 'is not text without control characters');

        return null;
    }

    /**
     * @template T of string
     *
     * @param  array<array-key, mixed>  $object
     * @param  list<T>  $values
     * @return T|null
     */
    private function oneOf(array $object, string $member, array $values, string $at): ?string
    {
        foreach ($values as $value) {
            if (($object[$member] ?? null) === $value) {
                return $value;
            }
        }

        $this->report("{$at}.{$member}", 'is not one this reads, which is '.implode(' or ', $values));

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $object
     * @param  list<string>  $read
     */
    private function reportUnread(array $object, array $read, string $at): void
    {
        foreach (array_keys($object) as $member) {
            if (! in_array((string) $member, $read, true)) {
                $this->report($at, "has a `{$member}`, which is not read");
            }
        }
    }

    private function report(string $at, string $problem): void
    {
        $this->problems[] = PlainText::of("{$at} {$problem}.");
    }
}
