<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Patch\Layer;
use Docuccino\Core\Provenance\Source;
use Docuccino\Core\Support\JsonValue;
use Docuccino\Core\Support\PlainText;
use stdClass;

/**
 * Reads the values a bundle is made of, and names each one it cannot read in {@see problems()}. It never
 * throws: a bundle comes from another program, so nothing in it is trusted.
 *
 * @internal
 */
final class ValueReader
{
    /** What may end up in an id or a name: something, and no control characters. */
    private const string TEXT = '/\A[^\x00-\x1F\x7F-\x{9F}]+\z/u';

    /** The producers an adapter may speak as. `overlay` and `config` are the core's own. */
    private const string PRODUCER = '/\A(inference|attribute|docblock|fallback|integration:[a-z0-9]([a-z0-9-]*[a-z0-9])?)\z/';

    /** A path from a filesystem root, a drive or a URL, or one that climbs, once `\` is read as `/`. */
    private const string OUTSIDE_PROJECT = '#\A(/|[A-Za-z][A-Za-z0-9+.-]*:)|(\A|/)\.\.(/|\z)#';

    /** The same for a symbol, which starts with its file where a closure has no class. */
    private const string ABSOLUTE_SYMBOL = '#\A(/|[A-Za-z]:/)#';

    /** @var list<string> */
    private array $problems = [];

    /**
     * What was left out and where, each safe to print.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        return $this->problems;
    }

    /**
     * Who said it and how sure they were. A rank that cannot be read decides who wins, so the fact goes with
     * it; a confidence is only published, so the fact stands without one.
     *
     * @param  array<array-key, mixed>  $fact
     */
    public function contribution(array $fact, string $at): ?Contribution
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

        $specificity = array_key_exists('specificity', $fact) ? $fact['specificity'] : 0;
        if (! is_int($specificity)) {
            $this->report($at.'.specificity', 'is not a whole number');

            return null;
        }

        return new Contribution(
            $layer,
            $producer,
            array_key_exists('source', $fact) ? $this->source($fact['source'], $at.'.source') : null,
            array_key_exists('confidence', $fact) ? $this->confidence($fact['confidence'], $at.'.confidence') : null,
            $specificity,
        );
    }

    private function confidence(mixed $value, string $at): ?float
    {
        // JSON has one kind of number, so a certain fact may arrive as `1`.
        if ((is_int($value) || is_float($value)) && $value >= 0 && $value <= 1) {
            return (float) $value;
        }

        $this->report($at, 'is not a number from 0 to 1');

        return null;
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
    public function object(mixed $value, string $at): ?array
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
    public function list(mixed $value, string $at): array
    {
        if (is_array($value) && array_is_list($value)) {
            return $value;
        }

        $this->report($at, 'is not a list');

        return [];
    }

    /** @param  array<array-key, mixed>  $object */
    public function text(array $object, string $member, string $at): ?string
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
    public function oneOf(array $object, string $member, array $values, string $at): ?string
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
    public function reportUnread(array $object, array $read, string $at): void
    {
        foreach (array_keys($object) as $member) {
            if (! in_array((string) $member, $read, true)) {
                $this->report($at, "has a `{$member}`, which is not read");
            }
        }
    }

    public function report(string $at, string $problem): void
    {
        $this->problems[] = PlainText::of("{$at} {$problem}.");
    }
}
