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
     * Whether each entry of {@see $attributes} was inherited, by the same index.
     *
     * @var list<bool>
     */
    private array $inherited;

    /**
     * The file an instance is written in, where that is known.
     *
     * @var WeakMap<object, string>
     */
    private WeakMap $files;

    /**
     * The report of the nearest declaration of each class that PHP could not build.
     *
     * @internal
     *
     * @var array<string, Diagnostic>
     */
    public array $unread = [];

    /**
     * @param  list<object>  $attributes  most-specific first (method-level before class-level)
     */
    public function __construct(
        private array $attributes = [],
    ) {
        $this->inherited = array_fill(0, count($attributes), false);
        $this->files = new WeakMap;
    }

    public function add(object $attribute, bool $inherited = false, ?string $file = null): void
    {
        $this->attributes[] = $attribute;
        $this->inherited[] = $inherited;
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
            if ($attribute instanceof $class && ! $this->inherited[$index]) {
                $out[] = $attribute;
            }
        }

        return $out;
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
