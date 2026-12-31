<?php

declare(strict_types=1);

namespace Docuccino\Core\Pipeline;

use Composer\InstalledVersions;
use Docuccino\Core\Extensions\Schema\DeclarationFiles;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpToken;
use ReflectionClass;
use Throwable;

/**
 * The files that write the constants an attribute's arguments name. Reflection hands an attribute over with
 * its values filled in, so nothing that reads one can tell where they came from; the source can.
 *
 * It names every constant in the attributes and constants of a file, whether or not one was read: a file too
 * many costs a rebuild, and one too few serves an old value.
 *
 * @internal
 */
final class AttributeConstants
{
    /** @var array<string, list<string>> file → the classes whose constants it names */
    private array $named = [];

    /** @var array<string, list<string>> class → the files its constants can be written in */
    private array $files = [];

    /**
     * @param  list<string>  $files
     * @return list<string> `$files`, and those the constants they name are written in, to the last one
     */
    public function with(array $files): array
    {
        $all = array_fill_keys($files, true);
        for ($next = $files; $next !== [];) {
            foreach ($this->named[$file = array_pop($next)] ??= self::classesNamed($file) as $class) {
                foreach (array_diff_key(array_flip($this->files[$class] ??= self::filesOf($class)), $all) as $found => $_) {
                    $all[$found] = true;
                    $next[] = $found;
                }
            }
        }

        return array_keys($all);
    }

    /** @return list<string> */
    private static function filesOf(string $class): array
    {
        try {
            $files = DeclarationFiles::of($class);
            foreach ($files === [] || ! (class_exists($class) || interface_exists($class)) ? [] : (new ReflectionClass($class))->getInterfaces() as $interface) {
                $files[] = (string) $interface->getFileName();
            }
        } catch (Throwable) {
            return []; // one that cannot be loaded, which no attribute has a value from
        }

        return array_values(array_unique(array_filter($files)));
    }

    /** @return list<string> */
    private static function classesNamed(string $file): array
    {
        // Composer's lock file answers for what it installed, where the slowest files to parse are.
        if (str_starts_with($file, dirname((string) (new ReflectionClass(InstalledVersions::class))->getFileName(), 2).DIRECTORY_SEPARATOR)) {
            return [];
        }

        $code = (string) @file_get_contents($file);
        if (preg_match('/#\[|\b(?:const|case)\b.*::/is', $code) !== 1) {
            return [];
        }

        $classes = self::classesByToken($code);
        if ($classes !== null) {
            return $classes;
        }

        $classes = [];
        try {
            $statements = (new ParserFactory)->createForNewestSupportedVersion()->parse($code) ?? [];
            self::collect((new NodeTraverser(new NameResolver))->traverse($statements), null, false, $classes);
        } catch (Throwable) {
            return [];
        }

        return array_keys($classes);
    }

    /**
     * What {@see collect()} would find, by the tokens alone: parsing takes ten times as long, and few files need it.
     * Only the classes that use a trait, or null where an attribute or a constant names a class.
     *
     * @return list<string>|null
     */
    private static function classesByToken(string $code): ?array
    {
        $open = 0; // the brackets of an attribute
        $inConstant = false;
        $namespace = '';
        $class = $beforeThat = $before = null;
        $classes = [];
        foreach (PhpToken::tokenize($code) as $token) {
            $id = $token->id;
            if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT) {
                continue;
            }

            if ($open > 0 || $inConstant) {
                if ($id === T_NEW || ($before === T_DOUBLE_COLON && $id !== T_CLASS)) {
                    return null;
                }
                $inConstant = $inConstant && $token->text !== ';';
            }

            if ($before === T_NAMESPACE) {
                $namespace = $token->text === '{' ? '' : $token->text.'\\';
            } elseif ($beforeThat !== T_DOUBLE_COLON && ($before === T_CLASS || $before === T_TRAIT || $before === T_ENUM)) {
                $class = $id === T_STRING ? $namespace.$token->text : ''; // or one with no name
            } elseif ($before === T_USE && $class !== null && $token->text !== '(') {
                if ($class === '') {
                    return null; // where one with no name ends, only parsing tells
                }
                $classes[$class] = true;
            }

            if ($id === T_ATTRIBUTE || ($open > 0 && $token->text === '[')) {
                $open++;
            } elseif ($open > 0 && $token->text === ']') {
                $open--;
            } elseif ($id === T_CONST || ($beforeThat === T_CASE && $token->text === '=')) {
                $inConstant = true; // the second an enum's, which a `switch` never writes
            }
            [$beforeThat, $before] = [$before, $id];
        }

        return array_keys($classes);
    }

    /**
     * @param  array<mixed>  $nodes
     * @param  bool  $isValue  whether they are in an attribute or a constant
     * @param  array<string, true>  $classes
     */
    private static function collect(array $nodes, ?Node\Stmt\ClassLike $in, bool $isValue, array &$classes): void
    {
        foreach ($nodes as $node) {
            if (is_array($node)) {
                self::collect($node, $in, $isValue, $classes);
            }
            if (! $node instanceof Node) {
                continue;
            }

            $name = match (true) {
                $node instanceof Node\Stmt\TraitUse => new Node\Name('self'), // what `self` in the trait is
                $isValue && $node instanceof Node\Expr\New_ => $node->class,
                $isValue && $node instanceof Node\Expr\ClassConstFetch => $node->name instanceof Node\Identifier && $node->name->toLowerString() === 'class' ? null : $node->class,
                default => null,
            };
            $class = $name instanceof Node\Name ? self::classNamed($name, $in) : null;
            if ($class !== null) {
                $classes[$class] = true;
            }

            $within = $node instanceof Node\Stmt\ClassLike ? $node : $in;
            $value = $isValue || $node instanceof Node\Attribute || $node instanceof Node\Const_ || $node instanceof Node\Stmt\EnumCase;
            self::collect(array_map(static fn (string $child): mixed => $node->$child, $node->getSubNodeNames()), $within, $value, $classes);
        }
    }

    private static function classNamed(Node\Name $name, ?Node\Stmt\ClassLike $in): ?string
    {
        return match (true) {
            ! $name->isSpecialClassName() => $name->toString(),
            $name->toLowerString() !== 'parent' => $in?->namespacedName?->toString(),
            default => $in instanceof Node\Stmt\Class_ ? $in->extends?->toString() : null,
        };
    }
}
