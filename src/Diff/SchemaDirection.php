<?php

declare(strict_types=1);

namespace Docuccino\Core\Diff;

use Docuccino\Core\Document\DocumentGraph;
use Docuccino\Core\Document\UirDocument;

/**
 * Which side of the wire each `components.schemas` entry serves. A client sends the parameters and the body of an
 * operation under `paths`, and what it answers a webhook or a callback with; it reads the rest. A shared component is on
 * the side of whatever refers to it, and one that nothing refers to on the side its section is mostly for. What the walk
 * can't place counts as read. Both sets close transitively through the schemas they reach.
 *
 * @internal
 */
final class SchemaDirection
{
    /** @var array<array-key, true> */
    private array $request = [];

    /** @var array<array-key, true> */
    private array $response = [];

    /** @var array<string, true> the components followed, each with the side it was followed for */
    private array $followed = [];

    /** @param  array<array-key, mixed>  $components */
    private function __construct(private readonly array $components) {}

    public static function of(UirDocument $document, SchemaReachability $reachability): self
    {
        $data = $document->toArray();
        $direction = new self(is_array($data['components'] ?? null) ? $data['components'] : []);
        $direction->placePathItems($data['paths'] ?? null, received: false);
        $direction->placePathItems($data['webhooks'] ?? null, received: true);
        $direction->placeUnreferenced();
        unset($data['paths'], $data['webhooks'], $data['components']);
        $direction->place($data, sent: false);

        $direction->request = $reachability->from($direction->request);
        $direction->response = $reachability->from($direction->response);

        return $direction;
    }

    /**
     * Reached from a writer position and from nowhere else — the one case where request semantics
     * are safe to apply to a component.
     */
    public function requestOnly(string $name): bool
    {
        return isset($this->request[$name]) && ! isset($this->response[$name]);
    }

    /** Reached from a writer position, whatever else reaches it. */
    public function written(string $name): bool
    {
        return isset($this->request[$name]);
    }

    /** @param  bool  $received  whether the API makes these calls and a client answers them */
    private function placePathItems(mixed $items, bool $received): void
    {
        foreach (is_array($items) ? $items : [] as $item) {
            $item = is_array($item) ? $this->opened($item, $received ? 'received' : 'called') : null;
            if ($item === null) {
                continue;
            }

            $this->place($item['parameters'] ?? null, ! $received);
            unset($item['parameters']);

            $this->place(PathOperations::rewritten($item, function (array $operation) use ($received): array {
                $this->place([$operation['parameters'] ?? null, $operation['requestBody'] ?? null], ! $received);
                $this->place($operation['responses'] ?? null, $received);
                foreach (is_array($operation['callbacks'] ?? null) ? $operation['callbacks'] : [] as $callback) {
                    $this->placePathItems(is_array($callback) ? $this->opened($callback, 'received') : null, received: true);
                }

                return array_diff_key($operation, ['parameters' => true, 'requestBody' => true, 'responses' => true, 'callbacks' => true]);
            }), sent: false);
        }
    }

    /**
     * Puts every schema $node names on one side, and those of each component it points at.
     */
    private function place(mixed $node, bool $sent): void
    {
        if (! is_array($node)) {
            return;
        }

        [$names, $pointers] = SchemaReachability::mentionsIn($node);
        if ($sent) {
            $this->request += $names;
        } else {
            $this->response += $names;
        }

        foreach (array_keys($pointers) as $pointer) {
            if (DocumentGraph::componentParts($pointer) !== null) {
                $this->place($this->opened(['$ref' => $pointer], $sent ? 'sent' : 'read'), $sent);
            }
        }
    }

    /**
     * What a node is, through its pointer if it is one: null where that leads nowhere, or was followed before.
     *
     * @param  array<array-key, mixed>  $node
     * @return array<array-key, mixed>|null
     */
    private function opened(array $node, string $side): ?array
    {
        $pointer = $node['$ref'] ?? null;
        $parts = is_string($pointer) ? DocumentGraph::componentParts($pointer) : null;
        if ($parts === null) {
            return $node;
        }

        $at = $parts[0]."\0".$parts[1]."\0";
        if (isset($this->followed[$at.$side])) {
            return null;
        }
        $this->followed[$at] = $this->followed[$at.$side] = true;

        $section = $this->components[$parts[0]] ?? null;
        $component = is_array($section) ? $section[$parts[1]] ?? null : null;

        return is_array($component) ? $component : null;
    }

    private function placeUnreferenced(): void
    {
        $followed = $this->followed;
        foreach ($this->components as $section => $components) {
            foreach ($section !== 'schemas' && is_array($components) ? $components : [] as $name => $component) {
                if (! isset($followed[$section."\0".$name."\0"])) {
                    $this->place([$component], in_array($section, ['parameters', 'requestBodies'], true));
                }
            }
        }
    }
}
