<?php

declare(strict_types=1);

namespace Docuccino\Core\Versioning;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Extensions\Context\DocumentConfig;

/**
 * What one document's changes directory came to: the changes, the order their versions are written in,
 * and what could not be read on the way. The order travels WITH the changes because it had to be
 * settled to sort them at all — resolving it a second time at the point of use is how one build ends up
 * with two opinions about which of two versions is older.
 *
 * A null order means the document's versions could not be ordered, and `$diagnostics` says so.
 *
 * @internal
 */
final readonly class VersionChangeSet
{
    /**
     * @param  list<VersionChange>  $changes  newest first, then by class name
     * @param  list<Diagnostic>  $diagnostics
     * @param  list<string>  $published  every version the API is published in, which its header lists
     */
    public function __construct(
        public array $changes,
        public ?VersionOrder $order,
        public array $diagnostics,
        public array $published = [],
    ) {}

    /**
     * The changes a reader found, newest first and then by class name, dropping any whose version the
     * document's order cannot read. Nothing else decides: not the filesystem's enumeration, nor which
     * configured directory a class came out of, so adding a module cannot reorder anybody else's history.
     *
     * "Newest" is {@see VersionOrder}'s reading, never `strcmp`: bytewise, `1.10.0` comes before `1.9.0`
     * and a change list quietly applies backwards. A change that order cannot place is not applied to
     * anything: its position in the list decides which shape every later change is handed, so guessing
     * one would rewrite the document rather than merely omit a field.
     *
     * @param  list<VersionChange>  $changes
     * @param  list<Diagnostic>  $diagnostics
     * @param  list<string>  $published
     */
    public static function ordered(array $changes, DocumentConfig $document, array $diagnostics, array $published = []): self
    {
        $versions = array_map(static fn (VersionChange $change): string => $change->since, $changes);
        $stated = $document->apiVersion();
        if ($stated !== null) {
            $versions[] = $stated;
        }

        // The keyword the document states wins; where it states none, the versions themselves say which
        // grammar they are written in. That is a derived default rather than a second source: an
        // application spelling its versions plainly never has to spell them out again in config.
        $order = VersionOrder::for($document->versioning) ?? VersionOrder::detect($versions);

        // Two ways a change list cannot be placed: no grammar reads the set whole, or one does and this
        // document's own version is not written in it. Two guards rather than one flag, so that what
        // makes `$stated` a string in the second message is the `if` above it rather than a fact an
        // analyser has to carry through a boolean.
        if ($order === null) {
            return self::unordered(sprintf(
                'The versions this document declares are neither all dates nor all semver, so %d declared change(s) could not be placed in order and none was applied.',
                count($changes),
            ), $changes, $diagnostics, $published);
        }

        if ($stated !== null && ! $order->reads($stated)) {
            return self::unordered(sprintf(
                'This document\'s version "%s" is not a %s version, so %d declared change(s) could not be placed in order and none was applied.',
                $stated,
                $order->name(),
                count($changes),
            ), $changes, $diagnostics, $published);
        }

        $placed = [];
        foreach ($changes as $change) {
            if ($order->reads($change->since)) {
                $placed[] = $change;

                continue;
            }

            $diagnostics[] = VerbDiagnostics::unapplicable($change->class, sprintf(
                'its version "%s" is not a %s version, so nothing can tell whether it shipped before or after this document\'s',
                $change->since,
                $order->name(),
            ), 'Write the version the way this document writes its own — `2026-09-01` for a date order, `1.2.0` for semver.');
        }

        usort($placed, static fn (VersionChange $a, VersionChange $b): int => ($order->compare($b->since, $a->since) ?? 0) ?: strcmp($a->class, $b->class));

        return new self($placed, $order, $diagnostics, $published);
    }

    /**
     * The changes that shipped strictly AFTER `$version`, newest first — the ones an older document has
     * to undo. Asked here rather than compared at the point of use, because the comparison is the order
     * this set was sorted by and re-deciding it elsewhere is how a list ends up sorted one way and
     * filtered another.
     *
     * @return list<VersionChange>
     */
    public function after(string $version): array
    {
        $order = $this->order;
        if ($order === null) {
            return [];
        }

        $later = [];
        foreach ($this->changes as $change) {
            if (($order->compare($change->since, $version) ?? 0) > 0) {
                $later[] = $change;
            }
        }

        return $later;
    }

    /**
     * A change list nothing can order: the diagnostic, and the empty set that leaves every operation at
     * the head shape. Silent when no change was declared — there is nothing to fail to apply.
     *
     * @param  list<VersionChange>  $changes
     * @param  list<Diagnostic>  $diagnostics
     * @param  list<string>  $published
     */
    private static function unordered(string $message, array $changes, array $diagnostics, array $published): self
    {
        if ($changes !== []) {
            $diagnostics[] = new Diagnostic(
                severity: Severity::Warning,
                code: 'versioning.unordered',
                message: $message,
                help: 'Write every version the same way — `2026-09-01` or `1.2.0` — and set documents.*.versioning to `date` or `semver` to say which.',
            );
        }

        return new self([], null, $diagnostics, $published);
    }
}
