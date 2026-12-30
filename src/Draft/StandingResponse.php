<?php

declare(strict_types=1);

namespace Docuccino\Core\Draft;

/**
 * What an operation answers at one status so far, only to be read. What there is to add to it goes through
 * {@see OperationDraft::answer()}.
 *
 * @internal
 */
final readonly class StandingResponse
{
    public function __construct(private ResponseDraft $response) {}

    public function resolvedField(string $field): mixed
    {
        return $this->response->resolvedField($field);
    }

    public function componentClaim(): ?string
    {
        return $this->response->componentClaim();
    }

    public function componentClaimIsStatusDefault(): bool
    {
        return $this->response->componentClaimIsStatusDefault();
    }

    /** Whether its status is one that has no body. */
    public function isBodyless(): bool
    {
        return $this->response->isBodyless();
    }

    public function hasContent(string $mediaType): bool
    {
        return $this->response->hasContent($mediaType);
    }

    public function primaryMediaType(): string
    {
        return $this->response->primaryMediaType();
    }

    /**
     * The body in one media type, or null where it has none there.
     *
     * @return array<string, mixed>|null
     */
    public function body(string $mediaType): ?array
    {
        return $this->hasContent($mediaType) ? $this->response->content($mediaType)->freeze()->toArray() : null;
    }
}
