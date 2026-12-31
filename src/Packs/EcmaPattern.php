<?php

declare(strict_types=1);

namespace Docuccino\Core\Packs;

use Opis\JsonSchema\Helper;

/**
 * The patterns a pack may state: ECMA-262 by the grammar of its `u` flag, less what PCRE, which validates the
 * document here, does not read or reads as something else. It says what to write instead, and changes nothing.
 *
 * Two differences stay, in forms everybody writes: PCRE's `\d`, `\w`, `\s` and `\b` know every script where
 * ECMA-262's know ASCII, and its `.` takes a carriage return and U+2028 and U+2029.
 *
 * @internal
 */
final class EcmaPattern
{
    /** A character of a class, and a set of them, which begins and ends no range. */
    private const string MEMBER = '(?:[^\[\]\\\\]|\\\\[-\^$\\\\.*+?()\[\]{}|\/fnrt]|\\\\x[0-9A-Fa-f]{2})';

    private const string SET = '\\\\(?:[dDsSwW]|[pP]\{(?:C[cfnos]?|L[lmotu]?|M[cen]?|N[dlo]?|P[cdefios]?|S[ckmo]?|Z[lps]?)\})';

    /** What a count may follow, but for a group. */
    private const string ATOM = '[^*+?{}\[\]()|\\\\^$]|\\\\[\^$\\\\.*+?()\[\]{}|\/fnrt]|\\\\x[0-9A-Fa-f]{2}|'.self::SET
        .'|\[\^?+(?:'.self::SET.'(?!-[^\]])|'.self::MEMBER.'(?:-'.self::MEMBER.'|(?!-[^\]])))+\]';

    private const string COUNT = '(?:[*+?]|\{[0-9]+(?:,[0-9]*)?\})\??';

    private const string OPEN = '\((?:\?(?:[:=!]|<[A-Za-z_][A-Za-z0-9_]{0,31}>)|(?!\?))';

    /** What to write instead, by what stands where the reading stopped; the first that fits. */
    private const array ADVICE = [
        '\\\\[AzZ]' => 'write ^ and $ for the start and the end',
        '\\\\u' => 'write the character itself in place of its \u escape',
        '\\\\[pP]' => 'write a property as its short general category, such as \p{L} or \p{Lu}',
        '\\\\[1-9k]' => 'leave out the back reference, which validators read apart',
        '\\\\' => 'escape only the characters ^ $ \ . * + ? ( ) [ ] { } | / and, in a class, -',
        '\(\?<[=!]' => 'leave out the look-behind, which validators read apart',
        '\(' => 'write a group as (…), (?:…), (?=…), (?!…) or (?<name>…), its name up to 32 letters, digits and underscores, and no inline flag',
        '\[' => 'write a class with something in it and its ranges in order, and escape any [ or \ inside, such as [A-Z0-9\[]',
        '[*+?{]' => 'write one count, as *, +, ?, {2}, {2,} or {2,5}, after a character, a class or a group',
        '' => 'escape a bracket or brace that stands for itself',
    ];

    /** What to write instead where the pattern is not one of these, or null where it is. */
    public static function advice(string $pattern): ?string
    {
        // Whether each group still open is a look-ahead, which takes no count.
        $open = [];
        for ($at = 0; $at < strlen($pattern); $at += strlen($token)) {
            $token = self::token('\||\^|\$|\\\\[bB]|'.self::OPEN, $pattern, $at);
            if ($token !== null) {
                if ($token[0] === '(') {
                    $open[] = in_array($token, ['(?=', '(?!'], true);
                }

                continue;
            }

            $token = self::token($open === [] ? self::ATOM : '\)|'.self::ATOM, $pattern, $at);
            if ($token === null) {
                return self::adviceAt($pattern, $at);
            }
            if ($token !== ')' || ! array_pop($open)) {
                $token .= self::token(self::COUNT, $pattern, $at + strlen($token));
            }
        }

        // Groups, ranges and counts that do not add up are refused by every PCRE alike.
        return $open === [] && Helper::isValidPattern($pattern) ? null : 'close every group, give each name once, and write ranges and counts from low to high, up to 65535';
    }

    private static function token(string $expression, string $pattern, int $at): ?string
    {
        return preg_match('/\G(?:'.$expression.')/us', $pattern, $match, 0, $at) === 1 ? $match[0] : null;
    }

    private static function adviceAt(string $pattern, int $at): string
    {
        foreach (self::ADVICE as $found => $advice) {
            if (self::token($found, $pattern, $at) !== null) {
                return $advice;
            }
        }

        return 'write it in UTF-8';
    }
}
