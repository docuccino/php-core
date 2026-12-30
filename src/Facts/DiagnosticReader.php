<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Support\PlainText;

/**
 * Reads what an adapter has to report itself: the `diagnostics` of docs/design/multi-language.md §4. One with no
 * severity, code or message is left out whole. Where it was found, and what would help, it can do without.
 *
 * @internal
 */
final class DiagnosticReader
{
    /** How many a bundle may have. */
    public const int MAX = 10_000;

    /** How many characters a message or its help may have. */
    public const int MAX_TEXT = 65_536;

    /** @return list<Diagnostic> */
    public static function read(mixed $value, ValueReader $reader): array
    {
        $diagnostics = [];
        foreach ($reader->list($value, 'diagnostics') as $index => $sent) {
            if ($index === self::MAX) {
                $reader->report('diagnostics', 'has more than '.self::MAX.', so the rest are not read');

                break;
            }

            $diagnostic = self::diagnostic($sent, "diagnostics[{$index}]", $reader);
            if ($diagnostic !== null) {
                $diagnostics[] = $diagnostic;
            }
        }

        return $diagnostics;
    }

    private static function diagnostic(mixed $value, string $at, ValueReader $reader): ?Diagnostic
    {
        $sent = $reader->object($value, $at);
        if ($sent === null) {
            return null;
        }

        $reader->reportUnread($sent, ['severity', 'code', 'message', 'source', 'routeSignature', 'help'], $at);
        $severity = $reader->oneOf($sent, 'severity', array_column(Severity::cases(), 'value'), $at);
        $code = $reader->spelling($sent['code'] ?? null, $at.'.code');
        $message = self::words($sent['message'] ?? null, $at.'.message', $reader);
        if ($severity === null || $code === null || $message === null) {
            return null;
        }

        return new Diagnostic(
            Severity::from($severity),
            $code,
            $message,
            array_key_exists('source', $sent) ? $reader->source($sent['source'], $at.'.source') : null,
            array_key_exists('routeSignature', $sent) ? self::signature($sent['routeSignature'], $at.'.routeSignature', $reader) : null,
            array_key_exists('help', $sent) ? self::words($sent['help'], $at.'.help', $reader) : null,
        );
    }

    private static function words(mixed $value, string $at, ValueReader $reader): ?string
    {
        if (is_string($value) && preg_match('/(*UCP)[^\s\x{FEFF}]/u', $value) === 1 && mb_strlen($value, 'UTF-8') <= self::MAX_TEXT) {
            return $value;
        }

        $reader->report($at, 'is not text of 1 to '.self::MAX_TEXT.' characters');

        return null;
    }

    /** The one part {@see Diagnostic} does not make safe to print, since it is compared with what a route answers. */
    private static function signature(mixed $value, string $at, ValueReader $reader): ?string
    {
        $signature = $reader->spelling($value, $at);
        if ($signature !== null && PlainText::of($signature) !== $signature) {
            $reader->report($at, 'holds characters that change how a line reads');

            return null;
        }

        return $signature;
    }
}
