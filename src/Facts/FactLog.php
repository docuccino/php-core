<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Closure;
use Docuccino\Core\Contract\Pointer;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Patch\Remove;

/**
 * The facts of one operation, in the order they were said: each one stated, and each write made without one, as the
 * fact that says it. What a fact writes is part of it and is not kept again. A draft inside the operation has the log
 * at its own place, and one that is no longer in the operation says nothing more of it.
 *
 * @internal
 */
final class FactLog
{
    /** @var list<Fact> of the operation, so only the log it was made with has them */
    public array $facts = [];

    private bool $isSaid = false;

    /** @var (Closure(): bool)|null */
    private ?Closure $isThere = null;

    public function __construct(private readonly ?self $in = null, private readonly string $at = '') {}

    public function at(string ...$within): self
    {
        return new self($this, $this->at.Pointer::of(array_values($within)));
    }

    /**
     * The log of a draft made just now, kept as being there: with nothing said of it, it is still published.
     */
    public function part(string ...$within): self
    {
        $part = $this->at(...$within);
        $part->wrote([]);

        return $part;
    }

    /** @param  Closure(): bool  $isThere  whether the draft that has this log is still in the operation */
    public function while(Closure $isThere): void
    {
        $this->isThere = $isThere;
    }

    /**
     * Keeps that `$value` was written here.
     *
     * @param  Contribution|null  $by  null where a draft is not told who writes, since nothing contests it
     * @param  (Closure(): mixed)|null  $write  as {@see keep()} takes it
     */
    public function wrote(mixed $value, ?Contribution $by = null, ?Closure $write = null, bool $isWhole = false, bool $isNote = false, bool $inDescription = false): void
    {
        $this->keep(new OpenApiFact($this->at, $value instanceof Remove ? null : $value, $by ?? Contribution::fallback(), $isWhole, $isNote, $inDescription), $write);
    }

    /**
     * Keeps a fact, unless it is part of one that is being applied.
     *
     * @param  (Closure(): mixed)|null  $write  has what the fact says written, where that would be kept too
     */
    public function keep(Fact $fact, ?Closure $write = null): void
    {
        $log = $this;
        while ($log->in !== null) {
            if ($log->isThere !== null && ! ($log->isThere)()) {
                if ($write !== null) {
                    $write();
                }

                return;
            }
            $log = $log->in;
        }

        $isPart = $log->isSaid;
        if (! $isPart) {
            $log->facts[] = $fact;
        }
        if ($write === null) {
            return;
        }

        $log->isSaid = true;
        try {
            $write();
        } finally {
            $log->isSaid = $isPart;
        }
    }
}
