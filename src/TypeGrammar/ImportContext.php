<?php

declare(strict_types=1);

namespace Docuccino\Core\TypeGrammar;

use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Use_;
use PhpParser\ParserFactory;
use ReflectionClass;
use Throwable;

/**
 * A file's `use`-imports and declaring namespace, so an unqualified class name written in a
 * `#[Response(type: 'MfaChallengeData|…')]` attribute resolves the way PHP would: an alias or imported short
 * name wins, otherwise it's qualified against the file's namespace. Kept simple — imports plus
 * same-namespace, no exotic group-import forms — and an unresolvable name is left as-is for the downstream
 * mapper.
 */
final class ImportContext
{
    /**
     * @param  array<string, string>  $uses  alias/short name, as written → FQCN (no leading slash)
     * @param  array<string, string>  $relative  `self`, `static` and `parent` → FQCN, where the class is known
     */
    private function __construct(
        private readonly array $uses,
        private readonly ?string $namespace,
        private readonly array $relative = [],
    ) {}

    public static function none(): self
    {
        return new self([], null);
    }

    public static function forFile(?string $file): self
    {
        if ($file === null || ! is_file($file)) {
            return self::none();
        }

        $code = @file_get_contents($file);
        if ($code === false) {
            return self::none();
        }

        try {
            $ast = (new ParserFactory)->createForNewestSupportedVersion()->parse($code);
        } catch (Throwable) {
            return self::none();
        }

        return $ast === null ? self::none() : self::fromStatements($ast);
    }

    /**
     * The same imports, read from inside `$class`, so `self`, `static` and `parent` name a class too. `static`
     * may be a subclass, which is still a `$class`.
     *
     * @param  ReflectionClass<object>  $class
     */
    public function within(ReflectionClass $class): self
    {
        $parent = $class->getParentClass();

        return new self($this->uses, $this->namespace, [
            'self' => $class->getName(),
            'static' => $class->getName(),
            ...($parent === false ? [] : ['parent' => $parent->getName()]),
        ]);
    }

    /**
     * Resolve an unqualified name the way PHP would in this file: alias/import, else same-namespace. PHP reads an alias
     * in any case; `$exactCase` takes only the one written.
     */
    public function resolve(string $name, bool $exactCase = false): string
    {
        $name = trim($name);
        if ($name === '') {
            return $name;
        }

        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }

        $relative = $this->relative[strtolower($name)] ?? null;
        if ($relative !== null) {
            return $relative;
        }

        $segments = explode('\\', $name);
        $head = $segments[0];
        $import = $exactCase ? $this->uses[$head] ?? null : array_change_key_case($this->uses)[strtolower($head)] ?? null;

        if ($import !== null) {
            return ltrim($import.substr($name, strlen($head)), '\\');
        }

        // A single un-imported segment falls back to the file's namespace, as PHP does. A name that already
        // carries a path is left alone: the `#[Response(type: '…')]` convention writes either an imported
        // short name or a full FQCN, never a namespace-relative one, so re-qualifying would break it.
        if (count($segments) === 1 && $this->namespace !== null && $this->namespace !== '') {
            return $this->namespace.'\\'.$name;
        }

        return $name;
    }

    /**
     * @param  array<Stmt>  $statements
     */
    private static function fromStatements(array $statements): self
    {
        foreach ($statements as $statement) {
            // In a namespaced file the use statements live inside the namespace body.
            if ($statement instanceof Namespace_) {
                return new self(self::collectUses($statement->stmts), $statement->name?->toString());
            }
        }

        return new self(self::collectUses($statements), null);
    }

    /**
     * @param  array<Stmt>  $statements
     * @return array<string, string>
     */
    private static function collectUses(array $statements): array
    {
        $uses = [];
        foreach ($statements as $statement) {
            if ($statement instanceof Use_ && $statement->type === Use_::TYPE_NORMAL) {
                foreach ($statement->uses as $use) {
                    $uses[$use->getAlias()->toString()] = $use->name->toString();
                }

                continue;
            }

            if ($statement instanceof GroupUse) {
                $prefix = $statement->prefix->toString();
                foreach ($statement->uses as $use) {
                    if ($use->type === Use_::TYPE_UNKNOWN || $use->type === Use_::TYPE_NORMAL) {
                        $uses[$use->getAlias()->toString()] = $prefix.'\\'.$use->name->toString();
                    }
                }
            }
        }

        return $uses;
    }
}
