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

        $slots = [];
        foreach (['constraints', 'errors', 'middleware'] as $slot) {
            [$slots[$slot], $contested] = self::settle($applied, $slot);
            $diagnostics = [...$diagnostics, ...$contested];
        }
        foreach ($slots as $slot => $claims) {
            foreach ($claims as $key => [$pack, $entry]) {
                $problem = match ($slot) {
                    'constraints' => $this->constraintProblem($pack, (string) $key, $entry),
                    'errors' => $this->reserved($pack, $slot, (string) $key, 'exception') ?? $this->errorProblem($pack, (string) $key),
                    'middleware' => $this->reserved($pack, $slot, (string) $key, 'middleware') ?? $this->middlewareProblem($pack, (string) $key, $entry),
                };
                if ($problem === null) {
                    continue;
                }

                unset($slots[$slot][$key]);
                // The class decides this and not the pack, so a cached build has to hear of a change in it.
                $fingerprints[] = $problem->code.' '.$slot.' '.$key;
                // A package's pack may well name a class of a package that is not here.
                if ($problem->code !== 'pack.class-missing' || $pack->file->origin === PackOrigin::Project) {
                    $diagnostics[] = $problem;
                }
            }
        }

        return new ResolvedPacks(self::entries($slots['constraints']), self::entries($slots['errors']), $statuses, $fingerprints, $diagnostics, self::entries($slots['middleware']));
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

        $reserved = $this->reserved($pack, 'constraints', $key, 'rule');
        if ($reserved !== null) {
            return $reserved;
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

    /** An installed package may say what a package's classes do, never what the application's own do, or the framework's. */
    private function reserved(Pack $pack, string $slot, string $key, string $what): ?Diagnostic
    {
        return $pack->file->origin === PackOrigin::Project || ! $this->host->reserves($key, $pack->file) ? null : self::about($pack, [$slot, $key], Severity::Warning, 'pack.reserved',
            sprintf('Pack "%s" describes the %s %s, which belongs to your application, Docuccino, the framework or PHP, so that entry is not used. Only the application\'s own pack can describe one of those.', $pack->name, $what, $key),
            'Remove the entry from the package. If your application does answer this way, describe it in a pack of your own.');
    }

    private function errorProblem(Pack $pack, string $key): ?Diagnostic
    {
        if (! $this->host->definesClass($key)) {
            return self::missing($pack, 'errors', $key);
        }

        $unusable = $this->host->unusableError($key);

        return $unusable === null ? null : self::unusable($pack, 'errors', $key, $unusable);
    }

    /** @param array<string, mixed> $entry */
    private function middlewareProblem(Pack $pack, string $key, array $entry): ?Diagnostic
    {
        if (! $this->host->definesClass($key)) {
            return self::missing($pack, 'middleware', $key);
        }

        foreach (['denied', 'guest'] as $caller) {
            $class = $entry[$caller] ?? null;
            if (! is_string($class)) {
                continue;
            }

            $class = ltrim($class, '\\');
            if (! $this->host->definesClass($class)) {
                return self::missing($pack, 'middleware', $key, $caller, $class);
            }

            $unusable = $this->host->unusableError($class);
            if ($unusable !== null) {
                return self::unusable($pack, 'middleware', $key, sprintf('%s is %s, and %s', $caller, $class, $unusable));
            }
        }

        return null;
    }

    /** A class nothing defines by that name. */
    private static function missing(Pack $pack, string $slot, string $key, ?string $member = null, ?string $class = null): Diagnostic
    {
        return self::about($pack, [$slot, $key, ...($member === null ? [] : [$member])], Severity::Warning, 'pack.class-missing',
            sprintf('Pack %s describes %s, and no class is called %s, so that entry does nothing.', $pack->file->label, $key, $class ?? 'that'),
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
     * @param  'constraints'|'errors'|'middleware'  $slot
     * @return array{0: array<string, array{Pack, array<string, mixed>}>, 1: list<Diagnostic>}
     */
    private static function settle(array $packs, string $slot): array
    {
        /** @var array<string, non-empty-array<int, non-empty-list<array{Pack, string, array<string, mixed>}>>> $claims */
        $claims = [];
        foreach ($packs as $pack) {
            foreach ($pack->{$slot} as $key => $entry) {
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
