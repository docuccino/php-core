<?php

declare(strict_types=1);

namespace Docuccino\Core\Pipeline;

use Closure;

/**
 * Where a build may send a task whose answer it needs only later. The answer comes at the first ask, whoever made
 * it, so what runs a task may change how long a build takes and nothing it says.
 *
 * @internal
 */
interface TaskRunner
{
    /**
     * `$task`, started elsewhere where it can be, and what answers for it.
     *
     * @template T of array<mixed>|scalar|null
     *
     * @param  Closure(): T  $task
     * @return Closure(): T
     */
    public function later(Closure $task): Closure;
}
