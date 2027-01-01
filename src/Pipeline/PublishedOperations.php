<?php

declare(strict_types=1);

namespace Docuccino\Core\Pipeline;

use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Identity\IdentityGenerator;

/**
 * Which operations a document has room for: one per path and method, or per name and method of a webhook, and the first
 * of several keeps the place. Asked by what makes the document and by what writes its facts down, so the two agree on
 * what is published before anything is assembled. "First" is an order of content and not of arrival
 * ({@see OperationFragment::inOrder()}), as docs/design/uir-and-extensions.md §2 "A contested published slot" requires.
 *
 * @internal
 */
final readonly class PublishedOperations
{
    /**
     * @param  list<OperationFragment>  $routes
     * @param  list<OperationFragment>  $webhooks
     * @param  list<array{OperationFragment, OperationFragment}>  $refused  each with the one that has its place
     */
    private function __construct(
        public array $routes,
        public array $webhooks,
        public array $refused,
    ) {}

    /** @param  list<OperationFragment>  $fragments  in the order of {@see OperationFragment::inOrder()} */
    public static function of(array $fragments, IdentityGenerator $identity = new IdentityGenerator): self
    {
        $held = ['routes' => [], 'webhooks' => []];
        $refused = [];
        foreach ($fragments as $fragment) {
            // Paths that differ only by their parameters' names are one path to OpenAPI ("MUST NOT exist"), so they are
            // one slot here too: `/users/{user}` and `/users/{id}` cannot both be published. A webhook's name is
            // published as it is, so it is its own slot.
            $kind = $fragment->webhook ? 'webhooks' : 'routes';
            $slot = $fragment->method.' '.($fragment->webhook ? $fragment->path : $identity->normalizePathTemplate($fragment->path));
            if (isset($held[$kind][$slot])) {
                $refused[] = [$fragment, $held[$kind][$slot]];
            } else {
                $held[$kind][$slot] = $fragment;
            }
        }

        return new self(array_values($held['routes']), array_values($held['webhooks']), $refused);
    }

    /**
     * Takes out of the registry what none of them reaches, so a cold build agrees with a warm one, which never
     * re-registers it. Before anything is named, since a name depends on what else asks for it.
     */
    public function retainIn(ComponentRegistry $components): void
    {
        $components->retain(ComponentNames::reached([
            'paths' => self::byPath($this->routes),
            'webhooks' => self::byPath($this->webhooks),
            'components' => ['schemas' => $components->schemas(), 'responses' => $components->responses()],
        ]));
    }

    /**
     * @param  list<OperationFragment>  $fragments
     * @return array<string, array<string, mixed>>
     */
    public static function byPath(array $fragments): array
    {
        $paths = [];
        foreach ($fragments as $fragment) {
            $paths[$fragment->path][$fragment->method] = $fragment->operation->toArray();
        }

        return $paths;
    }
}
