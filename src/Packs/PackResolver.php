<?php

declare(strict_types=1);

namespace Docuccino\Core\Packs;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Provenance\Source;

/**
 * Settles which pack speaks for each rule and exception. The project beats a package, which beats the
 * adapter; two of one origin claiming one name is an error and neither is heard. What it answers depends on
 * the set of packs and never on their order.
 *
 * @internal
 *
 * @phpstan-import-type ResolvedEntry from ResolvedPacks
 */
final readonly class PackResolver
{
    public function __construct(private PackHost $host) {}

    /** @param list<Pack> $packs */
    public function resolve(array $packs): ResolvedPacks
    {
        usort($packs, static fn (Pack $a, Pack $b): int => [$b->file->origin->value, $a->file->label] <=> [$a->file->origin->value, $b->file->label]);

        [$packs, $diagnostics] = self::uniquelyNamed($packs);

        $applied = [];
        $statuses = [];
        $fingerprints = [];
        foreach ($packs as $pack) {
            $version = $pack->when === null ? null : $this->host->installedVersion($pack->when['package']);
            $skipped = self::outOfRange($pack, $version);
            $statuses[] = new PackStatus($pack->name, $pack->file->label, $skipped);
            $fingerprints[] = $pack->digest.' '.($version ?? '-');
            if ($skipped === null) {
                $applied[] = $pack;
            }
        }

        [$constraints, $contested] = self::settle($applied, 'constraints');
        [$errors, $contestedErrors] = self::settle($applied, 'errors');
        $diagnostics = [...$diagnostics, ...$contested, ...$contestedErrors];

        foreach ($constraints as $key => [$pack, $entry]) {
            $problem = $this->constraintProblem($pack, (string) $key, $entry);
            if ($problem !== null) {
                unset($constraints[$key]);
                $diagnostics[] = $problem;
            }
        }
        foreach ($errors as $key => [$pack]) {
            $problem = $this->errorProblem($pack, $key);
            if ($problem !== null) {
                unset($errors[$key]);
                $diagnostics[] = $problem;
            }
        }

        return new ResolvedPacks(self::entries($constraints), self::entries($errors), $statuses, $fingerprints, $diagnostics);
    }

    /**
     * Why an entry could never be used, which nothing else would say.
     *
     * @param  array<string, mixed>  $entry
     */
    private function constraintProblem(Pack $pack, string $key, array $entry): ?Diagnostic
    {
        if ($this->host->definesRule($key)) {
            return self::about($pack, ['constraints', $key], Severity::Warning, 'pack.reserved',
                sprintf('Pack "%s" describes the rule "%s", which the framework defines and Docuccino already reads, so that entry is not used.', $pack->name, $key),
                'Remove the entry. A pack describes rules nothing else can read.');
        }

        if (! PackReader::namesClass($key)) {
            return null;
        }

        if (! $this->host->definesClass($key)) {
            return self::missing($pack, 'constraints', $key);
        }

        $unusable = $this->host->unusableRule($key);
        if ($unusable !== null) {
            return self::unusable($pack, 'constraints', $key, $unusable);
        }

        $parameters = $this->host->parameters($key);
        foreach (is_array($entry['schema'] ?? null) ? $entry['schema'] : [] as $keyword => $value) {
            $argument = is_array($value) ? ($value['$arg'] ?? null) : null;
            if (! is_string($argument) || in_array($argument, $parameters, true)) {
                continue;
            }

            return self::about($pack, ['constraints', $key, 'schema', (string) $keyword, '$arg'], Severity::Warning, 'pack.entry-unapplied',
                sprintf('Pack %s takes %s for %s from the argument $%s, and its constructor has no such parameter, so that entry is not used.', $pack->file->label, $keyword, $key, $argument),
                $parameters === []
                    ? 'The constructor takes no parameters. Write the value itself, or leave the limit out.'
                    : sprintf('Write one it has: %s.', implode(', ', $parameters)));
        }

        return null;
    }

    private function errorProblem(Pack $pack, string $key): ?Diagnostic
    {
        // An installed package may say what its own errors are, never what the application's others are.
        if ($pack->file->origin !== PackOrigin::Project && $this->host->definesError($key)) {
            return self::about($pack, ['errors', $key], Severity::Warning, 'pack.reserved',
                sprintf('Pack "%s" describes the exception %s, which the framework or PHP defines, so that entry is not used. Only the application\'s own pack can describe one of those.', $pack->name, $key),
                'Remove the entry from the package. If your application does answer this way, describe it in a pack of your own.');
        }

        if (! $this->host->definesClass($key)) {
            return self::missing($pack, 'errors', $key);
        }

        $unusable = $this->host->unusableError($key);

        return $unusable === null ? null : self::unusable($pack, 'errors', $key, $unusable);
    }

    /**
     * A class nothing defines by that name. A package's pack may well name one of a package that is not here,
     * so it is said only of the project's own.
     */
    private static function missing(Pack $pack, string $slot, string $key): ?Diagnostic
    {
        return $pack->file->origin !== PackOrigin::Project ? null : self::about($pack, [$slot, $key], Severity::Warning, 'pack.class-missing',
            sprintf('Pack %s describes %s, and no class is called that, so that entry does nothing.', $pack->file->label, $key),
            'Spell the class as it is declared, with its namespace and its capitals.');
    }

    private static function unusable(Pack $pack, string $slot, string $key, string $reason): Diagnostic
    {
        return self::about($pack, [$slot, $key], Severity::Warning, 'pack.entry-unapplied',
            sprintf('Pack %s describes %s, but that entry is never used: %s.', $pack->file->label, $key, $reason),
            'Remove the entry.');
    }

    /**
     * Whether a version is inside a range, by its numbers alone: a pre-release of the first version a pack is
     * no longer true for is already past it.
     */
    public static function within(string $version, ?string $from, ?string $below): bool
    {
        $installed = self::numbers($version);

        return $installed !== null
            && ($from === null || $installed >= self::numbers($from))
            && ($below === null || $installed < self::numbers($below));
    }

    /** @return array{int, int, int, int}|null */
    private static function numbers(string $version): ?array
    {
        if (preg_match('/^v?(\d{1,9})(?:\.(\d{1,9}))?(?:\.(\d{1,9}))?(?:\.(\d{1,9}))?/', $version, $match) !== 1) {
            return null;
        }

        return [(int) $match[1], (int) ($match[2] ?? 0), (int) ($match[3] ?? 0), (int) ($match[4] ?? 0)];
    }

    /** Why the pack does not apply, or null where it does. */
    private static function outOfRange(Pack $pack, ?string $version): ?string
    {
        if ($pack->when === null) {
            return null;
        }

        ['package' => $package, 'from' => $from, 'below' => $below] = $pack->when;
        if ($version === null) {
            return $package.' is not installed';
        }
        if (($from === null && $below === null) || self::within($version, $from, $below)) {
            return null;
        }

        return sprintf(
            'it is for %s%s%s, and %s is installed',
            $package,
            $from === null ? '' : ' from '.$from,
            $below === null ? '' : ' below '.$below,
            $version,
        );
    }

    /**
     * A name is how a published fact is traced back to its pack, so two of one origin sharing one are both left out.
     *
     * @param  list<Pack>  $packs
     * @return array{0: list<Pack>, 1: list<Diagnostic>}
     */
    private static function uniquelyNamed(array $packs): array
    {
        $byName = [];
        foreach ($packs as $pack) {
            $byName[$pack->file->origin->value.' '.$pack->name][] = $pack;
        }

        $kept = [];
        $diagnostics = [];
        foreach ($byName as $group) {
            if (count($group) === 1) {
                $kept[] = $group[0];

                continue;
            }

            $diagnostics[] = new Diagnostic(
                severity: Severity::Error,
                code: 'pack.contested',
                message: sprintf('%s are each named "%s", so none of them is used.', self::labels($group), $group[0]->name),
                source: new Source($group[0]->file->label),
                help: 'Give each pack a name of its own.',
            );
        }

        return [$kept, $diagnostics];
    }

    /**
     * @param  list<Pack>  $packs
     * @param  'constraints'|'errors'  $slot
     * @return array{0: array<string, array{Pack, array<string, mixed>}>, 1: list<Diagnostic>}
     */
    private static function settle(array $packs, string $slot): array
    {
        /** @var array<string, non-empty-array<int, non-empty-list<array{Pack, string, array<string, mixed>}>>> $claims */
        $claims = [];
        foreach ($packs as $pack) {
            foreach ($slot === 'constraints' ? $pack->constraints : $pack->errors as $key => $entry) {
                // PHP reads a class name in any case, so two spellings of one are one claim.
                $claims[strtolower((string) $key)][$pack->file->origin->value][] = [$pack, (string) $key, $entry];
            }
        }
        ksort($claims, SORT_STRING);

        $settled = [];
        $diagnostics = [];
        foreach ($claims as $byOrigin) {
            $heard = $byOrigin[max(array_keys($byOrigin))];
            [$pack, $key, $entry] = $heard[0];
            if (count($heard) === 1) {
                $settled[$key] = [$pack, $entry];

                continue;
            }

            $diagnostics[] = self::about($pack, [$slot, $key], Severity::Error, 'pack.contested',
                sprintf('%s each describe %s, so none of them is used for it.', self::labels(array_column($heard, 0)), $key),
                'Keep one. An entry in a pack your docuccino.yaml lists is used instead of any a package ships.');
        }

        return [$settled, $diagnostics];
    }

    /**
     * @param  array<string, array{Pack, array<string, mixed>}>  $settled
     * @return array<string, ResolvedEntry>
     */
    private static function entries(array $settled): array
    {
        return array_map(static fn (array $claim): array => [
            'pack' => $claim[0]->name,
            'label' => $claim[0]->file->label,
            'project' => $claim[0]->file->origin === PackOrigin::Project,
            'entry' => $claim[1],
        ], $settled);
    }

    /** @param list<Pack> $packs */
    private static function labels(array $packs): string
    {
        $labels = array_map(static fn (Pack $pack): string => $pack->file->label, $packs);
        sort($labels, SORT_STRING);
        $last = array_pop($labels);

        return implode(', ', $labels).' and '.$last;
    }

    /** @param list<string> $at the slot, the entry and any key further down */
    private static function about(Pack $pack, array $at, Severity $severity, string $code, string $message, string $help): Diagnostic
    {
        [$slot, $key] = $at;
        $below = array_slice($at, 2);
        $line = null;
        // The entry's own line where the key further down has none, with or without the backslash some write in front.
        foreach ([[$key, ...$below], ['\\'.$key, ...$below], [$key], ['\\'.$key]] as $segments) {
            $line ??= $pack->lines[PackReader::pointer($slot, ...$segments)] ?? null;
        }

        return new Diagnostic(
            severity: $severity,
            code: $code,
            message: $message,
            source: new Source($pack->file->label, $line),
            help: $help,
        );
    }
}
