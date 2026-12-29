<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

/**
 * A named type stated as a finished schema. `$identity` is null for a shape that stands for no type of the
 * application, and is never parsed: its namespace arrives beside it.
 *
 * @internal
 */
final readonly class TypeDeclaration
{
    public string $component;

    /**
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $namespace  outermost first, each a word cased as it should read in a name
     * @param  ?string  $view  which of the type's wire shapes this is
     * @param  ?string  $component  the component name to ask for, the type's own where null
     */
    public function __construct(
        public string $name,
        public array $schema,
        public ?string $identity = null,
        public array $namespace = [],
        public ?string $view = null,
        ?string $component = null,
    ) {
        $this->component = $component ?? $name;
    }

    /** What the published id is hashed from, or null where the name and content answer for it. */
    public function id(): ?string
    {
        return $this->view === null ? $this->identity : $this->identity.'#'.$this->view;
    }

    /** The same type, accepting anything. */
    public function widened(): self
    {
        return new self($this->name, [], $this->identity, $this->namespace, $this->view, $this->component);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            ...($this->identity === null ? [] : ['identity' => $this->identity]),
            'name' => $this->name,
            ...($this->identity === null ? [] : ['namespace' => $this->namespace]),
            ...($this->view === null ? [] : ['view' => $this->view]),
            ...($this->component === $this->name ? [] : ['component' => $this->component]),
            'schema' => (object) LiteralObjects::spelled($this->schema, sent: true),
        ];
    }
}
