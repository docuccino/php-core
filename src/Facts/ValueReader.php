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
    public const string TEXT = '/\A[^\x00-\x1F\x7F-\x{9F}]+\z/u';

    /** How many characters may end up in an id or a name. */
    public const int MAX_SPELLING = 512;

    /** Why {@see isSpelling()} says no, for a problem to end with. */
    public const string NOT_A_SPELLING = 'not text of 1 to '.self::MAX_SPELLING.' characters, none of them a control character';

    /** How much of a problem is kept: it may quote what an adapter sent, at any length. */
    private const int MAX_PROBLEM = 512;

    /** How many problems are kept: a bundle can have more things wrong with it than it has bytes to spare. */
    public const int MAX_PROBLEMS = 1_000;

    /** The producers an adapter may speak as. `overlay` and `config` are the core's own. */
    private const string PRODUCER = '/\A(inference|attribute|docblock|fallback|integration:[a-z0-9]([a-z0-9-]*[a-z0-9])?)\z/';

    /** A path from a filesystem root, a drive or a URL, or one that climbs, once `\` is read as `/`. */
    private const string OUTSIDE_PROJECT = '#\A(/|[A-Za-z][A-Za-z0-9+.-]*:)|(\A|/)\.\.(/|\z)#';

    /** The same for a symbol, which starts with its file where a closure has no class. */
    private const string ABSOLUTE_SYMBOL = '#\A(/|[A-Za-z]:/)#';

    /** @var list<string> */
    private array $problems = [];

    private int $unlisted = 0;

    private int $harmless = 0;

    private int $limits = 0;

    /** Whether a path starts at the project and stays in it. */
    public static function isInProject(string $path): bool
    {
        return preg_match(self::OUTSIDE_PROJECT, str_replace('\\', '/', $path)) === 0;
    }

    /**
     * What was left out and where, each safe to print.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        return $this->unlisted === 0 ? $this->problems : [...$this->problems, "bundle has {$this->unlisted} more problems, which are not listed."];
    }

    /**
     * Refuses the whole bundle where a part it must have is missing.
     *
     * @param  array<array-key, mixed>  $object
     * @param  list<string>  $members
     */
    public static function required(array $object, array $members, string $at): void
    {
        foreach ($members as $member) {
            if (! array_key_exists($member, $object)) {
                throw new UnreadableBundleException($at, "has no `{$member}`", UnreadableBundleException::REWRITE);
            }
        }
    }

    /** How many of the problems there are may mean that something takes more than was read of it. */
    public function losses(): int
    {
        return count($this->problems) + $this->unlisted - $this->harmless;
    }

    /**
     * What `$read` answers, where whatever it cannot read only means that less is said.
     *
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    public function sayingLess(callable $read): mixed
    {
        $losses = $this->losses();
        $answer = $read();
        $this->harmless += $this->losses() - $losses;

        return $answer;
    }

    /**
     * Who said it and how sure they were. A rank that cannot be read decides who wins, so the fact goes with
     * it; a confidence is only published, so the fact stands without one.
     *
     * @param  array<array-key, mixed>  $fact
     * @param  bool  $asWritten  whether it is what an application's own code wrote, which may call itself anything and
     *                           take any layer
     */
    public function contribution(array $fact, string $at, bool $asWritten = false): ?Contribution
    {
        $producer = $fact['producer'] ?? null;
        $label = $fact['layer'] ?? null;
        $layer = is_string($label) ? Layer::fromLabel($label) : null;

        if (! is_string($producer) || preg_match($asWritten ? self::TEXT : self::PRODUCER, $producer) !== 1) {
            $this->report($at.'.producer', 'is not one an adapter may name');

            return null;
        }

        if ($layer === null || (! $asWritten && $layer->value > Layer::Attribute->value)) {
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
    public function source(mixed $value, string $at): ?Source
    {
        $source = $this->object($value, $at);
        $file = $source === null ? null : $this->file($source['file'] ?? null, $at.'.file');
        if ($source === null || $file === null) {
            return null;
        }

        $line = $source['line'] ?? null;
        if (array_key_exists('line', $source) && (! is_int($line) || $line < 0)) {
            $this->report($at.'.line', 'is not a line number');

            return null;
        }

        $symbol = $this->optionalText($source, 'symbol', $at);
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

    /** A path inside the project. */
    public function file(mixed $value, string $at): ?string
    {
        $file = $this->textAt($value, $at);
        if ($file !== null && ! self::isInProject($file)) {
            $this->report($at, 'is not a path inside the project');

            return null;
        }

        return $file;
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
        return $this->textAt($object[$member] ?? null, "{$at}.{$member}");
    }

    /**
     * What {@see text()} reads, or null with no problem where there is no such member.
     *
     * @param  array<array-key, mixed>  $object
     */
    public function optionalText(array $object, string $member, string $at): ?string
    {
        return array_key_exists($member, $object) ? $this->text($object, $member, $at) : null;
    }

    private function textAt(mixed $value, string $at): ?string
    {
        if (is_string($value) && preg_match(self::TEXT, $value) === 1) {
            return $value;
        }

        $this->report($at, 'is not text without control characters');

        return null;
    }

    /**
     * A list of what {@see text()} reads, or null and a problem: one short is not the list that was sent.
     *
     * @return list<string>|null
     */
    public function names(mixed $value, string $at): ?array
    {
        return $this->items($value, $at, fn (mixed $item, string $at): ?string => $this->textAt($item, $at));
    }

    /**
     * A list of what {@see optionalProse()} reads, or null and a problem.
     *
     * @return list<string>|null
     */
    public function proses(mixed $value, string $at): ?array
    {
        return $this->items($value, $at, function (mixed $item, string $at): ?string {
            if (! is_string($item)) {
                $this->report($at, 'is not text');
            }

            return is_string($item) ? $item : null;
        });
    }

    /**
     * A list with every item read, or null where it is no list or `$read` answers null for one of them.
     *
     * @template T
     *
     * @param  callable(mixed, string): (T|null)  $read  given an item and where it is, to report what it cannot read
     * @return list<T>|null
     */
    public function items(mixed $value, string $at, callable $read, string $problem = 'is not a list'): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $this->report($at, $problem);

            return null;
        }

        $items = [];
        foreach ($value as $index => $sent) {
            $item = $read($sent, "{$at}[{$index}]");
            if ($item === null) {
                return null;
            }
            $items[] = $item;
        }

        return $items;
    }

    /**
     * Text of any kind, or null where there is none.
     *
     * @param  array<array-key, mixed>  $object
     */
    public function optionalProse(array $object, string $member, string $at): ?string
    {
        $value = $object[$member] ?? null;
        if (array_key_exists($member, $object) && ! is_string($value)) {
            $this->report("{$at}.{$member}", 'is not text');
        }

        return is_string($value) ? $value : null;
    }

    /**
     * A yes or a no, or null where there is none.
     *
     * @param  array<array-key, mixed>  $object
     */
    public function flag(array $object, string $member, string $at): ?bool
    {
        $value = $object[$member] ?? null;
        if (array_key_exists($member, $object) && ! is_bool($value)) {
            $this->report("{$at}.{$member}", 'is not true or false');
        }

        return is_bool($value) ? $value : null;
    }

    /** Text short enough to become part of an id or a name. */
    public function spelling(mixed $value, string $at): ?string
    {
        if (is_string($value) && self::isSpelling($value)) {
            return $value;
        }

        $this->report($at, 'is '.self::NOT_A_SPELLING);

        return null;
    }

    public static function isSpelling(string $value): bool
    {
        // Bytes first, as no character takes more than four, so a huge one is refused without being read.
        return strlen($value) <= self::MAX_SPELLING * 4
            && preg_match('/\A.{1,'.self::MAX_SPELLING.'}\z/su', $value) === 1
            && preg_match(self::TEXT, $value) === 1;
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
     * @return bool whether every member is one of them
     */
    public function reportUnread(array $object, array $read, string $at): bool
    {
        $all = true;
        foreach (array_keys($object) as $member) {
            if (! in_array((string) $member, $read, true)) {
                $this->report($at, "has a `{$member}`, which is not read");
                $all = false;
            }
        }

        return $all;
    }

    /** Reports a limit on a value that cannot be read, which {@see unreadLimits()} counts. */
    public function reportLimit(string $at, string $problem): void
    {
        $this->limits++;
        $this->report($at, $problem);
    }

    /** How many limits could not be read. What has one takes less than is known of it. */
    public function unreadLimits(): int
    {
        return $this->limits;
    }

    public function report(string $at, string $problem): void
    {
        if (count($this->problems) === self::MAX_PROBLEMS) {
            $this->unlisted++;

            return;
        }

        $said = "{$at} {$problem}.";
        if (strlen($said) > self::MAX_PROBLEM) {
            // The end says what is wrong, so the middle goes.
            $half = intdiv(self::MAX_PROBLEM, 2);
            $said = mb_strcut($said, 0, $half, 'UTF-8').'…'.mb_strcut($said, -$half, null, 'UTF-8');
        }

        $this->problems[] = PlainText::of($said);
    }
}
