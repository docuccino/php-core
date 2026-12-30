<?php

declare(strict_types=1);

namespace Docuccino\Core\Extensions\Context;

use Docuccino\Core\Diagnostics\Diagnostic;
use WeakMap;

/**
 * The attributes discovered on a route's action, with method-over-class precedence. Generic over
 * attribute instances — it imports no concrete attribute class, so it stays framework- and
 * attribute-package-agnostic while the adapter populates it from reflection.
 *
 * Precedence is positional: entries are appended most-specific first, so {@see first()} returns the
 * most specific instance and {@see all()} lists them in that order. Each entry also records whether it
 * was INHERITED from an enclosing scope rather than written on the subject itself, which is what
 * {@see direct()} filters on, and the file it is written in ({@see fileOf()}).
 */
final class AttributeSet
{
    /**
     * How far from the subject each entry of {@see $attributes} is written, by the same index: 0 on the subject
     * itself, 1 on its class, and one more for each parent.
     *
     * @var list<int>
     */
    private array $levels;

    /**
     * The file an instance is written in, where that is known.
     *
     * @var WeakMap<object, string>
     */
    private WeakMap $files;

    /**
     * The nearest declaration of each class that PHP could not build: its level and its report.
     *
     * @internal
     *
     * @var array<string, array{level: int, report: Diagnostic}>
     */
    public array $unread = [];

    /**
     * @param  list<object>  $attributes  most-specific first (method-level before class-level)
     */
    public function __construct(
        private array $attributes = [],
    ) {
        $this->levels = array_fill(0, count($attributes), 0);
        $this->files = new WeakMap;
    }

    public function add(object $attribute, bool $inherited = false, ?string $file = null, ?int $level = null): void
    {
        $this->attributes[] = $attribute;
        $this->levels[] = $level ?? ($inherited ? 1 : 0);
        if ($file !== null) {
            $this->files[$attribute] = $file;
        }
    }

    /**
     * The file one of the set's own instances is written in, which the short names in it resolve against: a base
     * controller's or a trait's as readily as the action's. Null where unknown. Absolute, so never published.
     *
     * @internal
     */
    public function fileOf(object $attribute): ?string
    {
        return $this->files[$attribute] ?? null;
    }

    /**
     * All instances of the given attribute class, most-specific first.
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return list<T>
     */
    public function all(string $class): array
    {
        $out = [];
        foreach ($this->attributes as $attribute) {
            if ($attribute instanceof $class) {
                $out[] = $attribute;
            }
        }

        return $out;
    }

    /**
     * The instances written on the SUBJECT itself, without those inherited from an enclosing controller
     * class or one of its parents — what a diagnostic wants when the mistake can only be corrected
     * where it was written.
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return list<T>
     */
    public function direct(string $class): array
    {
        $out = [];
        foreach ($this->attributes as $index => $attribute) {
            if ($attribute instanceof $class && $this->levels[$index] === 0) {
                $out[] = $attribute;
            }
        }

        return $out;
    }

    /**
     * The instances on the level nearest the subject that declares one: none where PHP could not build that one.
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return list<T>
     */
    public function nearest(string $class): array
    {
        $nearest = $this->level($class);
        $out = [];
        foreach ($this->attributes as $index => $attribute) {
            if ($attribute instanceof $class && $this->levels[$index] === $nearest) {
                $out[] = $attribute;
            }
        }

        return $out;
    }

    /**
     * How far from the subject the nearest declaration of the class is, one PHP could not build included, or
     * `PHP_INT_MAX` where there is none.
     *
     * @internal
     *
     * @param  class-string  $class
     */
    public function level(string $class): int
    {
        $level = $this->unread[$class]['level'] ?? PHP_INT_MAX;
        foreach ($this->attributes as $index => $attribute) {
            if ($attribute instanceof $class) {
                $level = min($level, $this->levels[$index]);
            }
        }

        return $level;
    }

    /**
     * The most-specific instance of the given attribute class, or null.
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T|null
     */
    public function first(string $class): ?object
    {
        foreach ($this->attributes as $attribute) {
            if ($attribute instanceof $class) {
                return $attribute;
            }
        }

        return null;
    }

    /**
     * @param  class-string  $class
     */
    public function has(string $class): bool
    {
        return $this->first($class) !== null;
    }
}
