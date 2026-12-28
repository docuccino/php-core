<?php

declare(strict_types=1);

namespace Docuccino\Core\Support;

use Symfony\Component\Yaml\Exception\ParseException;

/**
 * symfony/yaml's refusals of a file whose aliases expand too far: more aliases than it resolves, or, from
 * 7.4.24 and 8.1.12, more nodes. Its own words ask the reader to raise a constructor argument, which nobody
 * reading a diagnostic can do, so every reader of an author's file says {@see REASON} instead.
 *
 * @internal
 */
final class YamlExpansion
{
    public const string REASON = 'its YAML aliases (`*name`) repeat a block more often than a file may; write the values out instead.';

    private const array REFUSALS = ['Maximum number of collection aliases', 'Maximum number of nodes expanded'];

    public static function refused(ParseException $exception): bool
    {
        foreach (self::REFUSALS as $refusal) {
            if (str_starts_with($exception->getMessage(), $refusal)) {
                return true;
            }
        }

        return false;
    }
}
