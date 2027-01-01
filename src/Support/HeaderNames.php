<?php

declare(strict_types=1);

namespace Docuccino\Core\Support;

/**
 * What makes a string a request header's name, and when two names are the same header: as a server answers it that
 * takes `_` for `-`, as PHP frameworks do. Two readings of "the same header" are how a header read in one place is
 * documented twice.
 */
final class HeaderNames
{
    /** RFC 9110 `token`: a name outside it is no header a client could send. */
    private const TOKEN = '/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/D';

    public static function isToken(string $name): bool
    {
        return preg_match(self::TOKEN, $name) === 1;
    }

    /** The key such a server looks a name up by: lowercased, with `_` read as `-`. */
    public static function lookupKey(string $name): string
    {
        return strtolower(strtr($name, '_', '-'));
    }
}
