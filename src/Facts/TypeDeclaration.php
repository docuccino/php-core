<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Support\Json;

/**
 * A named type, with the schema it publishes. `$identity` is null for a shape that stands for no type of the
 * application, and is never parsed: its namespace arrives beside it.
 *
 * @internal
 */
final readonly class TypeDeclaration
{
    public string $component;

    private ?string $id;

    /**
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $namespace  outermost first, each a word cased as it should read in a name
     * @param  ?string  $view  which of the type's wire shapes this is
     * @param  ?string  $component  the component name to ask for, the type's own where null
     * @param  list<array<string, mixed>>  $arguments  the schemas of the type arguments this is an instance for
     * @param  list<string>  $counted  what each argument counts as, as {@see TypeArguments} works it out
     * @param  list<string>  $longer  the names to try where another instance asks for the same, shortest first
     */
    public function __construct(
        public string $name,
        public array $schema,
        public ?string $identity = null,
        public array $namespace = [],
        public ?string $view = null,
        ?string $component = null,
        public array $arguments = [],
        public array $counted = [],
        public array $longer = [],
    ) {
        $this->component = $component ?? $name;
        // Asked for by every type that names this one, and there is no limit to how many arguments it has.
        $of = $counted === [] ? '' : '<'.substr(hash('sha256', Json::stable($counted)), 0, 32).'>';
        $this->id = $identity === null ? null : $identity.$of.($view === null ? '' : '#'.$view);
    }

    /** Its identity and view, which every instance of a generic type shares. */
    public function of(): string
    {
        return $this->identity.($this->view === null ? '' : '#'.$this->view);
    }

    /**
     * What tells this from every other type, or null where the name and content do. An instance has a short hash of its
     * arguments in it, and is published under an id hashed from them all.
     */
    public function id(): ?string
    {
        return $this->id;
    }

    /** The same type, accepting anything. */
    public function widened(): self
    {
        return new self($this->name, [], $this->identity, $this->namespace, $this->view, $this->component, $this->arguments, $this->counted, $this->longer);
    }

    /**
     * The same type as the one instance its arguments make it.
     *
     * @param  list<string>  $counted
     * @param  list<string>  $names  shortest first, or none where they are all too long
     */
    public function instance(array $counted, array $names): self
    {
        return new self($this->name, $this->schema, $this->identity, $this->namespace, $this->view, $names[0] ?? null, $this->arguments, $counted, array_slice($names, 1));
    }

    /**
     * As a bundle sends it: its fields, its cases or another type, or the schema whole where reading those back
     * would publish anything else. Nothing that sends one has an instance of a generic type.
     *
     * @param  string  $enumNaming  as {@see TypeReader::type()} takes it
     * @return array<string, mixed>
     */
    public function toArray(string $enumNaming = RepresentationPolicy::DEFAULT_ENUM_NAMING): array
    {
        $about = [
            ...($this->identity === null ? [] : ['identity' => $this->identity]),
            'name' => $this->name,
            ...($this->identity === null ? [] : ['namespace' => $this->namespace]),
            ...($this->view === null ? [] : ['view' => $this->view]),
            ...($this->component === $this->name ? [] : ['component' => $this->component]),
        ];

        $described = ['description' => true];
        $form = self::form(FactType::toArray(array_diff_key($this->schema, $described)));
        if ($form !== null) {
            $sent = [...$about, ...array_intersect_key($this->schema, $described), ...$form];
            $reader = new ValueReader;
            $read = TypeReader::type($sent, '', $reader, $enumNaming);
            // As a component holds it, where the order of its keywords says nothing.
            if ($read !== null && $reader->problems() === [] && Json::stable($read->schema) === Json::stable($this->schema)) {
                return $sent;
            }
        }

        return [...$about, 'schema' => (object) LiteralObjects::sent($this->schema)];
    }

    /**
     * What {@see FactType::toArray()} says as the one member that says what a type is, or null where none can: a
     * limit has no place beside a type, and a case has to have a name.
     *
     * @param  array{type?: array<string, mixed>, constraints?: list<array<string, mixed>>, schema?: mixed}  $said
     * @return array<string, mixed>|null
     */
    private static function form(array $said): ?array
    {
        $type = $said['type'] ?? null;
        $constraints = $said['constraints'] ?? [];
        if ($type === null || $constraints === []) {
            return match ($type['kind'] ?? null) {
                null => null,
                'object' => ['fields' => $type['fields'] ?? []],
                default => ['type' => $type],
            };
        }

        ['values' => $values, 'names' => $names, 'descriptions' => $descriptions] = $constraints[0] + ['values' => null, 'names' => null, 'descriptions' => []];
        if (count($constraints) > 1 || ! is_array($values) || ! is_array($names) || ! is_array($descriptions)) {
            return null;
        }

        return ['cases' => array_map(static fn (mixed $value, mixed $name, mixed $description): array => [
            'name' => $name,
            'value' => $value,
            ...(in_array($description, [null, ''], true) ? [] : ['description' => $description]),
        ], $values, $names, $descriptions)];
    }
}
