<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Patch\Contribution;

/**
 * What is said of an operation as a whole: the `operation` fact of docs/design/multi-language.md §4. Every
 * part is as it will be published, and null leaves it unstated, so several facts can each supply some.
 *
 * @internal
 */
final readonly class OperationFact implements Fact
{
    public const string KIND = 'operation';

    /**
     * @param  string|null  $routeOperationId  the id another method of its route keeps, where this one is named after
     *                                         it: a name for the whole route, which an API version may scope a change to
     * @param  list<string>|null  $tags
     * @param  bool|null  $internal  whether it is left out of what outsiders are shown
     * @param  string|null  $requestDescription  how to fill in this operation's body, which is not what the body's
     *                                           type says of itself. Published only where there is a body
     * @param  list<array<string, mixed>>|null  $servers  the Server Objects it answers on, in place of the document's
     */
    public function __construct(
        public Contribution $by,
        public ?string $operationId = null,
        public ?string $summary = null,
        public ?string $description = null,
        public ?array $tags = null,
        public ?bool $deprecated = null,
        public ?bool $internal = null,
        public ?string $requestDescription = null,
        public ?array $servers = null,
        public ?string $routeOperationId = null,
    ) {}

    public function saysNothing(): bool
    {
        return $this->parts() === [];
    }

    public function applyTo(OperationDraft $operation): void
    {
        // The order fields are first written in is the order the trail lists what they overrode.
        $operation->setOperationId($this->operationId, $this->by);
        $operation->setTags($this->tags, $this->by);
        $operation->setSummary($this->summary, $this->by);
        $operation->setDescription($this->description, $this->by);
        $operation->setDeprecated($this->deprecated, $this->by);
        $operation->set('x-internal', $this->internal, $this->by);
        $operation->set('servers', $this->servers, $this->by);

        if ($this->routeOperationId !== null) {
            $operation->shareRouteOperationId($this->routeOperationId);
        }
        if ($this->requestDescription !== null) {
            $operation->declareRequestBodyDescription($this->requestDescription);
        }
    }

    public function toArray(): array
    {
        return FactReader::envelope(self::KIND, 'operation', $this->by) + $this->parts();
    }

    /** @return array<string, mixed> */
    private function parts(): array
    {
        return array_filter([
            'operationId' => $this->operationId,
            'summary' => $this->summary,
            'description' => $this->description,
            'tags' => $this->tags,
            'deprecated' => $this->deprecated,
            'internal' => $this->internal,
            'requestDescription' => $this->requestDescription,
            'servers' => $this->servers,
            'routeOperationId' => $this->routeOperationId,
        ], static fn (mixed $part): bool => $part !== null);
    }
}
