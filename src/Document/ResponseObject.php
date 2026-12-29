<?php

declare(strict_types=1);

namespace Docuccino\Core\Document;

use Docuccino\Core\Support\Hydrate;

/**
 * An OAS response object (or a `$ref` to one). Non-modelled members survive in `rest`.
 *
 * @internal
 */
final readonly class ResponseObject
{
    /** The `x-docuccino.facts` member naming the shared component a response's producer asked for. */
    public const string COMPONENT = 'component';

    /** The same on a use of a shared response, where its `$ref` points at a component called something else. */
    public const string CLAIMED_COMPONENT = 'claimedComponent';

    /**
     * @param  array<string, mixed>|null  $headers
     * @param  array<string, mixed>|null  $content
     * @param  array<string, mixed>  $rest
     */
    public function __construct(
        public ?string $ref = null,
        public ?string $description = null,
        public ?array $headers = null,
        public ?array $content = null,
        public ?NodeExtension $docuccino = null,
        public array $rest = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $ref = Hydrate::stringOrNull($data['$ref'] ?? null);
        $description = Hydrate::stringOrNull($data['description'] ?? null);

        $headers = null;
        if (isset($data['headers']) && is_array($data['headers'])) {
            /** @var array<string, mixed> $headers */
            $headers = $data['headers'];
        }

        $content = null;
        if (isset($data['content']) && is_array($data['content'])) {
            /** @var array<string, mixed> $content */
            $content = $data['content'];
        }

        $docuccino = Hydrate::objectOrNull($data['x-docuccino'] ?? null, NodeExtension::fromArray(...));

        unset($data['$ref'], $data['description'], $data['headers'], $data['content'], $data['x-docuccino']);

        return new self(
            ref: $ref,
            description: $description,
            headers: $headers,
            content: $content,
            docuccino: $docuccino,
            rest: $data,
        );
    }

    /**
     * The same response carrying `$id` in its `x-docuccino` — {@see OperationIdentities} stamps it
     * after the fragment cache, so a stored fragment holds none.
     */
    public function withIdentity(?string $id): self
    {
        $docuccino = ($this->docuccino ?? new NodeExtension)->withId($id);

        return new self(
            ref: $this->ref,
            description: $this->description,
            headers: $this->headers,
            content: $this->content,
            docuccino: $docuccino->isEmpty() ? null : $docuccino,
            rest: $this->rest,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $out = [];

        if ($this->docuccino !== null && ! $this->docuccino->isEmpty()) {
            $out['x-docuccino'] = $this->docuccino->toArray();
        }

        if ($this->ref !== null) {
            $out['$ref'] = $this->ref;
        }

        if ($this->description !== null) {
            $out['description'] = $this->description;
        }

        if ($this->headers !== null) {
            $out['headers'] = $this->headers;
        }

        if ($this->content !== null) {
            $out['content'] = $this->content;
        }

        return $out + $this->rest;
    }
}
