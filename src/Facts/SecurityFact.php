<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Patch\Contribution;

/**
 * What a caller has to authenticate with: the `security` fact of docs/design/multi-language.md §4. Any one of
 * its requirements will do. One that names no scheme lets anybody in, and so does having no requirement at all.
 *
 * @internal
 */
final readonly class SecurityFact implements Fact
{
    public const string KIND = 'security';

    /**
     * @param  list<array<string, mixed>>  $anyOf  each the scopes asked for, by scheme name. A project's own settings
     *                                             are published as written, and any that are not that do not read back
     */
    public function __construct(
        public array $anyOf,
        public Contribution $by,
    ) {}

    public function applyTo(OperationDraft $operation): void
    {
        $operation->setSecurity($this->anyOf, $this->by);
    }

    /** @return list<string> */
    public function schemes(): array
    {
        $names = [];
        foreach ($this->anyOf as $requirement) {
            $names = [...$names, ...array_map(strval(...), array_keys($requirement))];
        }

        return array_values(array_unique($names));
    }

    /**
     * A requirement names its scheme as a KEY rather than through a `$ref`, so nothing that renames references
     * reaches one, and this does.
     *
     * @param  list<array<string, mixed>>  $anyOf
     * @param  array<string, string>  $renames
     * @return list<array<string, mixed>>
     */
    public static function renamed(array $anyOf, array $renames): array
    {
        $out = [];
        foreach ($anyOf as $requirement) {
            $renamed = [];
            foreach ($requirement as $name => $scopes) {
                $renamed[$renames[(string) $name] ?? (string) $name] = $scopes;
            }

            $out[] = $renamed;
        }

        return $out;
    }

    /**
     * The same of a fact as data, whatever its kind, which only this kind gives anything to rename.
     *
     * @param  array<string, mixed>  $fact
     * @param  array<string, string>  $renames
     * @return array<string, mixed>
     */
    public static function renamedIn(array $fact, array $renames): array
    {
        if ($renames !== [] && ($fact['fact'] ?? null) === self::KIND && is_array($fact['anyOf'] ?? null)) {
            /** @var list<array<string, mixed>> $anyOf */
            $anyOf = array_map(static fn (mixed $requirement): array => (array) $requirement, array_values($fact['anyOf']));
            $fact['anyOf'] = self::asObjects(self::renamed($anyOf, $renames));
        }

        return $fact;
    }

    public function toArray(): array
    {
        return [
            ...FactReader::envelope(self::KIND, 'security', $this->by),
            'anyOf' => self::asObjects($this->anyOf),
        ];
    }

    /**
     * An empty requirement left as an array would be written as a list.
     *
     * @param  list<array<string, mixed>>  $anyOf
     * @return list<object>
     */
    public static function asObjects(array $anyOf): array
    {
        return array_map(static fn (array $requirement): object => (object) $requirement, $anyOf);
    }
}
