<?php

declare(strict_types=1);

namespace Docuccino\Core\Tests\Support;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Draft\ParameterDraft;
use Docuccino\Core\Draft\ResponseDraft;
use Docuccino\Core\Draft\SchemaDraft;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Patch\Layer;
use Docuccino\Core\Patch\Remove;
use LogicException;
use Random\Engine\Mt19937;
use Random\Randomizer;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;
use stdClass;

/**
 * Calls any public method of the drafts, with any argument it may be given, in an order that a seed decides. The methods
 * are found by reflection, and one with a parameter not known here throws, so none can be forgotten. Each draft it was
 * ever handed is written to again, as an application may keep one.
 */
final class RandomWrites
{
    private const array DRAFTS = [OperationDraft::class, ParameterDraft::class, ResponseDraft::class, SchemaDraft::class];

    private const array NAMES = ['a', 'b', '0', '1', 'filter', 'filter[a]', 'filter[b]', 'x/y~z', '$ref', 'properties', 'required'];

    private readonly Randomizer $random;

    /** @var list<string> */
    public array $called = [];

    /** @param  list<string>  $references  the components a schema may name */
    public function __construct(int $seed, private readonly array $references = [])
    {
        $this->random = new Randomizer(new Mt19937($seed));
    }

    /** @return array<string, ReflectionMethod> by `OperationDraft::set` */
    public static function methods(): array
    {
        $methods = [];
        foreach (self::DRAFTS as $class) {
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if (! $method->isConstructor() && ! $method->isStatic() && preg_match('/^\s*\*?\s*(\/\*\*\s*)?@internal\b/m', (string) $method->getDocComment()) !== 1) {
                    $methods[$method->getDeclaringClass()->getShortName().'::'.$method->getName()] = $method;
                }
            }
        }

        return $methods;
    }

    public function to(OperationDraft $operation, int $times): void
    {
        $drafts = [$operation];
        $methods = [];
        foreach (self::methods() as $method) {
            $methods[$method->class][] = $method;
        }
        for ($i = 0; $i < $times; $i++) {
            // One made lately, as often as any.
            $draft = $this->random->getInt(0, 1) === 1 ? $drafts[count($drafts) - 1] : $this->one($drafts);
            $method = $this->one($methods[$draft::class]);
            $this->called[] = $method->getDeclaringClass()->getShortName().'::'.$method->getName();
            $answer = $method->invokeArgs($draft, $this->arguments($method));
            if (is_object($answer) && in_array($answer::class, self::DRAFTS, true) && ! in_array($answer, $drafts, true)) {
                $drafts[] = $answer;
            }
        }
    }

    /** @return array<string, mixed> */
    private function arguments(ReflectionMethod $method): array
    {
        $given = [];
        foreach ($method->getParameters() as $parameter) {
            if ($parameter->isOptional() && $this->random->getInt(0, 2) === 0) {
                continue;
            }
            $given[$parameter->getName()] = $parameter->allowsNull() && (string) $parameter->getType() !== 'mixed' && $this->random->getInt(0, 5) === 0
                ? null
                : $this->argument($parameter, $method->class, $given);
        }

        return $given;
    }

    /** @param  array<string, mixed>  $given */
    private function argument(ReflectionParameter $parameter, string $class, array $given): mixed
    {
        $name = $parameter->getName();
        if ($parameter->getDeclaringFunction()->getName() === 'setDocuccinoFact') {
            return $name === 'key' ? $this->one(['seen', 'a/b', '0']) : $this->value();
        }

        return match ($name) {
            'by' => $this->by(),
            'in' => $this->one(['path', 'query', 'header', 'cookie']),
            'name' => $parameter->getDeclaringFunction()->getName() === 'claimComponentName' ? $this->one(['Gone', 'Late', 'not a name']) : $this->one(self::NAMES),
            'status' => $this->one(['200', '201', '204', '302', '404', '3XX', '4XX', 'default', '4xx', '999']),
            'mediaType' => $this->one(['application/json', 'text/csv', 'text/*', '*/*', 'application/problem+json']),
            'field', 'keyword' => $this->one(array_keys($this->members($class))),
            'value' => match (true) {
                isset($given['field']) || isset($given['keyword']) => $this->random->getInt(0, 6) === 0 ? Remove::value() : $this->members($class)[$given['field'] ?? $given['keyword']],
                (string) $parameter->getType() === '?bool' => $this->flag(),
                default => $this->one(['One.', 'Two.', "Three.\n\nFour.", '#/components/responses/Nowhere']),
            },
            'tags' => $this->one([[], ['a'], ['b', 'a']]),
            'security' => $this->one([[], [[]], [['token' => ['read']], []], [['token' => [], 'key' => []]]]),
            'named' => $this->one([[], ['one' => ['value' => $this->value()]], ['1' => ['summary' => 'One.', 'value' => $this->value()], 'two' => ['value' => $this->value()]]]),
            'singular', 'example' => $this->value(),
            'placeholders' => $this->one([[], ['b', 'a']]),
            'description', 'note' => $this->one(['One.', 'Two.', 'Three. Four.']),
            'isStatusDefault', 'namesResponse', 'unplaced', 'inOwnDescription' => $this->flag(),
            'schema' => $this->schema(),
            'mock' => $this->one([[], ['faker' => 'word'], ['of' => new stdClass, 'list' => []]]),
            default => throw new LogicException("Say here what `{$name}` of {$class}::{$parameter->getDeclaringFunction()->getName()}() may be."),
        };
    }

    /** @return array<string, mixed> what may be set of a draft, each with one value it may have */
    private function members(string $class): array
    {
        return match ($class) {
            OperationDraft::class => [
                'summary' => 'Set.', 'description' => 'Set.', 'operationId' => 'set', 'deprecated' => $this->flag(), 'tags' => ['c'], 'security' => [['token' => []]],
                'externalDocs' => ['url' => 'https://example.com'], 'x-any' => $this->value(), 'x-named' => ['$ref' => './local.yaml#/x', 'a' => $this->reference()],
                'servers' => [['url' => 'https://example.com', 'variables' => new stdClass]],
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $this->schema()], 'text/csv' => ['schema' => $this->schema(), 'example' => $this->value()]]],
                'callbacks' => ['paid' => ['{$request.body#/url}' => ['post' => ['requestBody' => ['content' => ['application/json' => ['schema' => $this->schema()]]]]]]],
            ],
            ParameterDraft::class => [
                'description' => 'Set.', 'required' => $this->flag(), 'deprecated' => $this->flag(), 'style' => $this->one(['form', 'deepObject']), 'explode' => $this->flag(),
                'example' => $this->value(), 'x-any' => $this->value(), 'content' => ['application/json' => ['schema' => $this->schema()]],
            ],
            ResponseDraft::class => [
                'description' => 'Set.', '$ref' => '#/components/responses/Nowhere', 'headers' => ['X-A' => ['schema' => $this->schema()], 'X-B' => ['description' => 'B.', 'schema' => []]],
                'links' => ['next' => ['operationId' => 'a', 'parameters' => new stdClass]], 'x-any' => $this->value(),
            ],
            default => ['type' => $this->one(['object', 'string', ['string', 'null']]), 'description' => 'Set.', 'format' => 'uuid', 'maxLength' => 3, 'enum' => ['a', $this->value()],
                'default' => $this->value(), 'example' => $this->value(), 'const' => $this->value(), 'examples' => [$this->value()], 'x-any' => $this->value(), 'items' => $this->schema(), 'additionalProperties' => $this->one([false, [], $this->schema()]),
                'required' => $this->one([[], ['a'], ['0', 'b']]), 'properties' => $this->one([[], ['0' => ['type' => 'string'], '1' => []], ['a' => $this->schema()]]), 'allOf' => [$this->schema()], 'oneOf' => [$this->schema(), ['type' => 'null']],
                'not' => $this->one([new stdClass, ['type' => 'null']]), 'patternProperties' => ['^a' => []], '$ref' => $this->reference(), 'discriminator' => ['propertyName' => 'a', 'mapping' => ['0' => $this->reference()]],
                'dependentRequired' => ['0' => ['a']], '$defs' => ['a' => []]],
        };
    }

    /** @return array<string, mixed> */
    private function schema(): array
    {
        return $this->one([
            [], ['type' => 'string', 'maxLength' => 2], ['type' => 'array', 'items' => []], ['type' => 'object', 'example' => $this->value()], ['$ref' => $this->reference()],
            ['type' => 'object', 'properties' => ['a' => ['$ref' => $this->reference()], 'b' => ['type' => 'string', 'default' => $this->value()]], 'required' => ['a']],
            ['type' => 'object', 'properties' => []], ['oneOf' => [['type' => 'string'], ['$ref' => $this->reference()]], 'description' => 'Whole.'],
        ]);
    }

    private function reference(): string
    {
        return $this->one([...$this->references, ...$this->references, '#/components/schemas/Nowhere', './local.yaml#/x']);
    }

    /** Whatever JSON can say, in each way PHP can hold it. */
    private function value(): mixed
    {
        return $this->one([new stdClass, (object) ['0' => 'a', '1' => new stdClass], [], [[]], ['a' => new stdClass], ['a' => []], [new stdClass, ['0', '1']], 1, 1.0, 0.5, '', 'a', true, false, ['$ref' => $this->reference()], ['properties' => [], 'schema' => new stdClass]]);
    }

    private function by(): Contribution
    {
        $layer = $this->one(Layer::cases());

        return new Contribution($layer, $this->one(['integration:shop', 'Acme Docs', $layer->label()]), confidence: $this->one([null, 0.5]), specificity: $this->random->getInt(0, 2));
    }

    private function flag(): bool
    {
        return $this->random->getInt(0, 1) === 1;
    }

    /**
     * @template T
     *
     * @param  non-empty-array<T>  $of
     * @return T
     */
    private function one(array $of): mixed
    {
        return array_values($of)[$this->random->getInt(0, count($of) - 1)];
    }
}
