<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

/**
 * Who a document shows an operation to be for, once every fact is weighed. A bundle's entry repeats it beside the
 * facts, because without that a fact that went missing could not be noticed.
 *
 * @internal
 */
final class Access
{
    /**
     * In the words of the two facts, and alike wherever the document is: that writes the schemes of one requirement
     * in order of name and a repeated requirement once, and keeps every other order.
     *
     * @param  array<string, mixed>  $operation  as it is published
     * @param  list<array<string, mixed>>|null  $documentSecurity  what holds for an operation that names no requirement
     * @return array{security: list<array<string, mixed>>, authorization: list<mixed>}
     */
    public static function of(array $operation, ?array $documentSecurity): array
    {
        $stated = $operation['security'] ?? $documentSecurity;

        $security = [];
        foreach (is_array($stated) ? $stated : [] as $requirement) {
            /** @var array<string, mixed> $requirement */
            $requirement = (array) $requirement;
            ksort($requirement, SORT_STRING);
            if (! in_array($requirement, $security, true)) {
                $security[] = $requirement;
            }
        }

        return ['security' => $security, 'authorization' => AuthorizationFact::requirementsOf($operation)];
    }
}
