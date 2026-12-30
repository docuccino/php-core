<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Support\Json;

/**
 * What was written straight onto an operation and stated by no fact, so no bundle has it. The facts are replayed, and
 * whatever then differs from the operation was written beside them.
 *
 * @internal
 */
final class DirectWrites
{
    /** One report for the operation, or null where its facts say all of it, or none were kept. */
    public static function report(OperationDraft $operation, string $signature): ?Diagnostic
    {
        if ($operation->facts() === null) {
            return null;
        }

        $replayed = new OperationDraft($operation->representation());
        foreach ($operation->facts() as $fact) {
            $replayed->state($fact);
        }

        $stands = self::parts($operation);
        $stated = self::parts($replayed);
        $differ = array_values(array_filter(
            array_map(strval(...), array_keys($stands + $stated)),
            static fn (string $part): bool => ($stands[$part] ?? null) !== ($stated[$part] ?? null),
        ));
        if ($differ === []) {
            return null;
        }
        // The operation's own `x-docuccino` says who wrote its members, so it follows any that is named.
        $named = array_diff($differ, ['x-docuccino']) ?: $differ;

        return new Diagnostic(
            severity: Severity::Warning,
            code: 'facts.direct-write',
            message: 'An extension wrote to this operation directly, so the facts bundle does not have these parts as the document does: '.implode(', ', $named).'.',
            routeSignature: $signature,
            help: 'State each of them as a fact, where there is one for it. The document itself has them either way.',
        );
    }

    /** @return array<string, string> what the operation publishes in each place, and who wrote it */
    private static function parts(OperationDraft $operation): array
    {
        $parts = array_diff_key($operation->freeze()->toArray(), ['parameters' => true, 'responses' => true]);
        foreach ($operation->parameterKeys() as $key) {
            [$in, $name] = explode(':', $key, 2);
            $parts["{$in} parameter {$name}"] = $operation->parameter($in, $name)->freeze()->toArray();
        }
        foreach ($operation->responseStatuses() as $status) {
            $parts["response {$status}"] = $operation->response($status)->freeze()->toArray();
        }

        return array_map(Json::stable(...), $parts);
    }
}
