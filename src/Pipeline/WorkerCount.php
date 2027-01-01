<?php

declare(strict_types=1);

namespace Docuccino\Core\Pipeline;

use Docuccino\Core\Support\AvailableCpus;
use Docuccino\Core\Support\AvailableMemory;

/**
 * The most workers a build may hand its operations to ({@see BuildWorkers}): the count the application
 * configured, and otherwise as many as this process's CPUs and its container's memory allow, up to {@see MAX}.
 * How many of them cold operations are shared between is {@see enough()}'s, once the build has counted those.
 *
 * @internal
 */
final class WorkerCount
{
    /**
     * The most the automatic count reaches. Every worker walks the files its operations share with other
     * workers' again, so past this each one adds shared work nearly as fast as it takes a share of the rest.
     */
    public const int MAX = 8;

    /**
     * The workers cold operations are shared between where memory allows. Every worker loads the analyser's view
     * of the framework, and walks the files its operations share with others', again: past this, each one adds
     * about as much work as it takes off the rest (docs/design/inference-embedding.md §3).
     */
    public const int ENOUGH = 5;

    /** What a worker holds before its operations count for much: the analyser, and its view of the framework. */
    public const int WORKER_BYTES = 350 * 1024 ** 2;

    /** What each operation a worker builds is allowed for on top: about twice the most one was measured to take. */
    public const int OPERATION_BYTES = 8 * 1024 ** 2;

    /**
     * What a count that was written but cannot be used builds with: one process. Whoever wrote it may have
     * been turning forking off, and forking is the half of that choice that can go wrong.
     */
    public const int UNUSABLE = 1;

    /**
     * @param  mixed  $configured  what the application wrote: null works the count out, a whole number is used
     *                             as it stands (below one, as one), and anything else is {@see UNUSABLE}
     * @param  int|null  $ceiling  the bytes each process may use, its `memory_limit`; null where it cannot be read
     */
    public static function of(mixed $configured, ?AvailableCpus $cpus = null, ?AvailableMemory $memory = null, ?int $ceiling = null): int
    {
        if ($configured !== null) {
            return is_int($configured) ? max(1, $configured) : self::UNUSABLE;
        }

        $fitting = self::fitting(($memory ?? AvailableMemory::here())->limit(), $ceiling);

        return max(1, min(self::MAX, ($cpus ?? AvailableCpus::here())->count() ?? 1, $fitting));
    }

    /**
     * How many workers `$operations` cold operations need: {@see ENOUGH}, or as many as leave each no more of them
     * than its memory affords, since what a worker holds grows with what it builds.
     *
     * @param  int|null  $ceiling  as {@see of()} takes it; one that cannot be read asks for as many as there may be
     */
    public static function enough(int $operations, ?int $ceiling): int
    {
        if ($ceiling === null) {
            return self::MAX;
        }

        $affordable = max(1, intdiv($ceiling - self::WORKER_BYTES, self::OPERATION_BYTES));

        return max(self::ENOUGH, (int) ceil($operations / $affordable));
    }

    /**
     * The workers that fit beside the build in a memory limit, each counted at the whole ceiling it may use:
     * nothing stops one growing that far, and past the limit the kernel kills a process, the build's own
     * included. Unbounded where no limit is set, and none where the ceiling is unknown or unlimited.
     */
    private static function fitting(?int $limit, ?int $ceiling): int
    {
        if ($limit === null) {
            return PHP_INT_MAX;
        }

        return $ceiling === null || $ceiling < 1 ? 0 : intdiv($limit, $ceiling) - 1;
    }
}
