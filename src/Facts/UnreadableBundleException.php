<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use RuntimeException;

/**
 * A facts bundle no document can be made of, and what to do about it. Its message is safe to print. Whatever a
 * document can do without is a warning instead ({@see FactsBundle::problems()}).
 *
 * @internal
 */
final class UnreadableBundleException extends RuntimeException
{
    /** What to do where one side knows a format the other does not. */
    public const string UPDATE = 'Update Docuccino and the adapter, so that both know the same format.';

    /** What to do where the adapter wrote something else than a bundle. */
    public const string REWRITE = 'Write the bundle again. If it is the same, the mistake is in the adapter that wrote it.';

    /** How deep a bundle nests, or writes with a `target`. A document may nest 128 deep, and puts some levels around a fact. */
    public const int MAX_NESTING = 112;

    /** What is wrong with one that nests deeper. */
    public const string TOO_DEEP = 'nests more than '.self::MAX_NESTING.' deep';

    /** One that would take more than there is to read, or nest a document past what can be written. */
    public static function tooDeep(string $at): self
    {
        return new self($at, self::TOO_DEEP, 'Look there for a value inside a value inside a value, and say it another way.');
    }

    public function __construct(string $at, string $problem, string $whatToDo)
    {
        parent::__construct("The facts bundle cannot be read: {$at} {$problem}. {$whatToDo}");
    }
}
