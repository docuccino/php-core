<?php

declare(strict_types=1);

namespace Docuccino\Core\TypeGrammar;

use Docuccino\Core\Extensions\Schema\EnumReflection;
use Docuccino\Core\Inference\DType\ArrayKey;
use Docuccino\Core\Inference\DType\ArrayShapeField;
use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\EnumT;
use Docuccino\Core\Inference\DType\IntersectionT;
use Docuccino\Core\Inference\DType\ListT;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\MapT;
use Docuccino\Core\Inference\DType\NullT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\DType\UnionT;
use Docuccino\Core\Inference\DType\UnknownT;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprFalseNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprFloatNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprIntegerNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprTrueNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeItemNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ConstTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IntersectionTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ObjectShapeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use ReflectionClass;
use stdClass;

/**
 * Parses a phpstan/phpdoc-parser type string — as written in `#[Response(type: '…')]` and the parameter
 * attributes — into a {@see DType} through the shared {@see PhpDocParserStack}, the same grammar the engine
 * uses for docblocks.
 */
final class TypeStringParser implements DeclaredTypeParser
{
    /** Whether `object` is read as the author's word rather than the analyser's — {@see parseDeclared()}. */
    private bool $declared = false;

    /** What {@see parseDeclared()} resolves names against when it is handed no imports of its own. */
    private ?ImportContext $imports = null;

    /** @var array<string, self> file → the parser bound to it */
    private array $bound = [];

    public function __construct(private readonly PhpDocParserStack $stack = new PhpDocParserStack) {}

    /**
     * The same grammar, read as an AUTHOR wrote it rather than as an analyser inferred it from source.
     * One word parts company: `object`. Inferred from PHP it means "an instance of something", whose wire
     * shape a `JsonSerializable` may make anything, so {@see parse()} answers an open schema and stays
     * honest. Written by hand in a `#[…]` declaration it is the JSON word, said about the wire by the one
     * person who knows — and a declaration outranks inference, so it is taken at its word and reads as the
     * free-form map `array<string, mixed>` already reads as, wherever in the type string it appears.
     *
     * `array` is deliberately NOT in here. Laravel's own vocabulary shows the ambiguity is real — a PHP
     * array is a JSON array or a JSON object — so the word decides nothing an author could be held to,
     * and `list<T>` or `array<string, T>` says which they meant.
     *
     * A class name is held to more here too: {@see resolveClass()}.
     */
    public function parseDeclared(string $type, ?ImportContext $imports = null): DType
    {
        // The mode has one way in, and it is this method: nothing can construct a parser that already
        // reads `object` the author's way, so no caller reaches that reading without asking for it.
        $author = new self($this->stack);
        $author->declared = true;

        return $author->parse($type, $imports ?? $this->imports);
    }

    /** @internal */
    public function forFile(?string $file): self
    {
        $bound = $this->bound[$file ?? ''] ?? null;
        if ($bound === null) {
            $bound = new self($this->stack);
            $bound->imports = ImportContext::forFile($file);
            $this->bound[$file ?? ''] = $bound;
        }

        return $bound;
    }

    public function parse(string $type, ?ImportContext $imports = null): DType
    {
        $type = trim($type);
        if ($type === '') {
            return new UnknownT('empty type string');
        }

        $node = $this->stack->parseType($type);
        if ($node === null) {
            return new UnknownT('unparseable type: '.$type);
        }

        return $this->map($node, $imports ?? $this->imports);
    }

    private function map(TypeNode $node, ?ImportContext $imports): DType
    {
        return match (true) {
            $node instanceof NullableTypeNode => UnionT::of([$this->map($node->type, $imports), new NullT]),
            $node instanceof UnionTypeNode => UnionT::of(array_values(array_map(fn (TypeNode $t): DType => $this->map($t, $imports), $node->types))),
            $node instanceof IntersectionTypeNode => $this->mapIntersection($node, $imports),
            // `V[]` is `array<array-key, V>` written short, so it takes the same key rule.
            $node instanceof ArrayTypeNode => ArrayKey::arrayOf(self::arrayKey(), $this->map($node->type, $imports)),
            $node instanceof GenericTypeNode => $this->mapGeneric($node, $imports),
            $node instanceof ArrayShapeNode => $this->mapArrayShape($node, $imports),
            $node instanceof ObjectShapeNode => $this->mapObjectShape($node, $imports),
            $node instanceof ConstTypeNode => $this->mapConst($node),
            $node instanceof IdentifierTypeNode => $this->mapIdentifier($node->name, $imports),
            default => new UnknownT('unsupported type node'),
        };
    }

    private function mapIdentifier(string $name, ?ImportContext $imports): DType
    {
        return match (strtolower($name)) {
            'int', 'integer', 'positive-int', 'negative-int', 'non-negative-int' => ScalarT::int(),
            'string', 'non-empty-string', 'class-string', 'numeric-string' => ScalarT::string(),
            'float', 'double', 'number' => ScalarT::float(),
            'bool', 'boolean', 'true', 'false' => ScalarT::bool(),
            'null' => new NullT,
            // `array-key` is `int|string` — the honest answer, and what makes {@see ArrayKey} read
            // `array<array-key, V>` as int-capable.
            'array-key' => self::arrayKey(),
            'array', 'iterable', 'list' => new UnknownT('untyped array'),
            'mixed' => new UnknownT('mixed'),
            'object' => $this->declared ? new MapT(ScalarT::string(), new UnknownT('mixed')) : new UnknownT('object'),
            'void', 'never', 'callable', 'scalar' => new UnknownT($name),
            default => $this->classOrEnum($this->resolveClass($name, $imports)),
        };
    }

    /**
     * An enum written in a docblock answers `EnumT`, matching the reflection and PHPStan-type mappers —
     * otherwise `@property ListingStatus $status` would document as an object of the enum's `name`/`value`
     * members. A name that doesn't resolve to a loadable enum stays a `ClassT`.
     */
    private function classOrEnum(?string $fqcn): DType
    {
        if ($fqcn === null) {
            return self::unnamedObject();
        }

        return enum_exists($fqcn) ? new EnumT($fqcn, EnumReflection::names($fqcn)) : new ClassT($fqcn);
    }

    private function mapGeneric(GenericTypeNode $node, ?ImportContext $imports): DType
    {
        // The base as written, keyword or class name, whichever node the grammar carries it in.
        $name = (string) $node->type;
        $base = strtolower($name);

        // A bounded or masked int is still an int, and the bounds document nothing — so settle these
        // before the arguments are mapped, since `int<0, max>` carries a `max` that means nothing alone.
        if ($base === 'int' || $base === 'int-mask' || $base === 'int-mask-of') {
            return ScalarT::int();
        }

        $args = array_map(fn (TypeNode $t): DType => $this->map($t, $imports), $node->genericTypes);

        if (($base === 'list' || $base === 'non-empty-list') && count($args) === 1) {
            return new ListT($args[0]);
        }

        if (($base === 'array' || $base === 'iterable' || $base === 'non-empty-array')) {
            return match (count($args)) {
                // One argument is `array<array-key, V>` written short, so it takes the same key rule.
                1 => ArrayKey::arrayOf(self::arrayKey(), $args[0]),
                2 => ArrayKey::arrayOf($args[0], $args[1]),
                default => new UnknownT('untyped array'),
            };
        }

        $fqcn = $this->resolveClass($name, $imports);

        return $fqcn === null ? self::unnamedObject() : new ClassT($fqcn, array_values($args));
    }

    /** `array-key`, spelled out: the key `V[]` and the one-argument `array<V>` leave implicit. */
    private static function arrayKey(): DType
    {
        return UnionT::of([ScalarT::int(), ScalarT::string()]);
    }

    /**
     * The class a name means: through the file's imports and namespace, or as written. An author's name has to be a
     * class's own, case included, and is null where it is neither. PHP finds a class under any case once it is loaded,
     * and a case-insensitive disk finds its file, so a looser reading would publish by build order and machine. As
     * written comes second, for `Foo::class`: a full name with no leading slash, which reads like a short one.
     */
    private function resolveClass(string $name, ?ImportContext $imports): ?string
    {
        $written = ltrim($name, '\\');
        if (! $this->declared) {
            return $imports?->resolve($name) ?? $written;
        }

        $resolved = $imports?->resolve($name, exactCase: true) ?? $written;

        return self::isClass($resolved) ? $resolved : (self::isClass($written) ? $written : null);
    }

    /**
     * Whether a class, interface, trait or enum goes by this name, case included. A `class_alias` counts when it is
     * namespaced: a short one is as likely a facade, and Laravel's `Date` would take the `date` cast.
     */
    private static function isClass(string $name): bool
    {
        if (! class_exists($name) && ! interface_exists($name) && ! trait_exists($name)) {
            return false;
        }

        $real = (new ReflectionClass($name))->getName();

        return $real === $name || (str_contains($name, '\\') && strcasecmp($real, $name) !== 0);
    }

    /** What an author's name that is no class says: an object, and nothing a reader downstream could look up again. */
    private static function unnamedObject(): DType
    {
        return new ArrayShapeT([], isObject: true);
    }

    private function mapArrayShape(ArrayShapeNode $node, ?ImportContext $imports): DType
    {
        $fields = [];
        $index = 0;
        foreach ($node->items as $item) {
            $fields[] = new ArrayShapeField(
                key: $this->shapeKey($item, $index),
                type: $this->map($item->valueType, $imports),
                optional: $item->optional,
            );
            $index++;
        }

        // A keyless array is `[]` on the wire, which is how the engine reads PHPStan's `array{}` too.
        return new ArrayShapeT($fields, isList: $fields === []);
    }

    /** `object{a: int, b?: string}`, read as the engine reads it: a JSON object of those members. */
    private function mapObjectShape(ObjectShapeNode $node, ?ImportContext $imports): ArrayShapeT
    {
        $fields = [];
        foreach ($node->items as $item) {
            $fields[] = new ArrayShapeField(
                key: $item->keyName instanceof ConstExprStringNode ? $item->keyName->value : $item->keyName->name,
                type: $this->map($item->valueType, $imports),
                optional: $item->optional,
            );
        }

        return new ArrayShapeT($fields, isObject: true);
    }

    /** `object{…}&stdClass` is the shape alone — stdClass declares no property to add to it. */
    private function mapIntersection(IntersectionTypeNode $node, ?ImportContext $imports): DType
    {
        $shaped = array_filter($node->types, static fn (TypeNode $t): bool => $t instanceof ObjectShapeNode) !== [];

        $members = [];
        foreach ($node->types as $member) {
            $type = $this->map($member, $imports);
            if ($shaped && $type instanceof ClassT && $type->fqcn === stdClass::class) {
                continue;
            }
            $members[] = $type;
        }

        return IntersectionT::of($members);
    }

    private function shapeKey(ArrayShapeItemNode $item, int $index): string|int
    {
        if ($item->keyName === null) {
            return $index;
        }

        $key = (string) $item->keyName;
        $trimmed = trim($key, '\'"');

        return is_numeric($trimmed) && ! str_contains($trimmed, '.') ? (int) $trimmed : $trimmed;
    }

    private function mapConst(ConstTypeNode $node): DType
    {
        $expr = $node->constExpr;

        return match (true) {
            $expr instanceof ConstExprStringNode => new LiteralT($expr->value),
            $expr instanceof ConstExprIntegerNode => new LiteralT((int) $expr->value),
            $expr instanceof ConstExprFloatNode => new LiteralT((float) $expr->value),
            $expr instanceof ConstExprTrueNode => new LiteralT(true),
            $expr instanceof ConstExprFalseNode => new LiteralT(false),
            default => new UnknownT('unsupported const expression'),
        };
    }
}
