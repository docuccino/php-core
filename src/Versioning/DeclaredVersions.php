<?php

declare(strict_types=1);

namespace Docuccino\Core\Versioning;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Extensions\Context\DocumentConfig;

/**
 * What an application says of the versions of its API: the `apiVersions` of docs/design/multi-language.md, as an adapter
 * states it and as a bundle brings it.
 *
 * @internal
 */
final readonly class DeclaredVersions implements VersionChangeSource
{
    /**
     * @param  list<DeclaredChange>  $changes  in any order
     * @param  list<string>  $published  every version the API is published in
     */
    public function __construct(
        public array $changes = [],
        public array $published = [],
    ) {}

    public function collect(DocumentConfig $document): VersionChangeSet
    {
        $changes = $diagnostics = [];
        foreach ($this->changes as $declared) {
            $change = self::change($declared, $diagnostics);
            if ($change !== null) {
                $changes[] = $change;
            }
        }

        return VersionChangeSet::ordered($changes, $document, $diagnostics, $this->published);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'published' => $this->published,
            ...($this->changes === [] ? [] : ['changes' => array_map(static fn (DeclaredChange $change): array => $change->toArray(), $this->changes)]),
        ];
    }

    /** @param  list<Diagnostic>  $diagnostics */
    private static function change(DeclaredChange $declared, array &$diagnostics): ?VersionChange
    {
        $class = $declared->name;
        $since = trim($declared->since);
        if ($since === '') {
            $diagnostics[] = VerbDiagnostics::unapplicable($class, 'its #[ApiVersionChange] names no version, so nothing can tell which versions it applies to');

            return null;
        }

        $selectors = [];
        foreach ($declared->appliesTo as $operation) {
            $selector = trim($operation);
            if ($selector === '') {
                $diagnostics[] = VerbDiagnostics::unapplicable($class, 'one of its #[AppliesTo] declarations names no operation');

                continue;
            }
            $selectors[] = $selector;
        }

        return new VersionChange(
            class: $class,
            since: $since,
            description: trim($declared->description),
            verbs: VerbOrder::read($declared->edits, $class, $diagnostics),
            selectors: array_values(array_unique($selectors)),
        );
    }
}
