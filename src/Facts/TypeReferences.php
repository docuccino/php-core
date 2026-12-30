<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Contract\Pointer;
use Docuccino\Core\Document\DocumentMembers;
use Docuccino\Core\Extensions\Schema\ComponentNames;
use stdClass;

/**
 * The references a literal schema makes to the types of its bundle, in the one form a bundle allows.
 *
 * @internal
 */
final class TypeReferences
{
    private const string PREFIX = '#/components/schemas/';

    /** Keywords that point somewhere, or move what a pointer means, in a way nothing here follows. */
    private const array UNRESOLVED = ['$id', '$anchor', '$dynamicAnchor', '$dynamicRef', '$recursiveAnchor', '$recursiveRef', 'defaultMapping', 'dependencies'];

    /** How a schema names the type under $key. */
    public static function to(string $key): string
    {
        return self::PREFIX.Pointer::escape($key);
    }

    /** The key of the type a reference names. */
    public static function keyOf(string $reference): string
    {
        return Pointer::unescape(substr($reference, strlen(self::PREFIX)));
    }

    /**
     * What a schema says that cannot be resolved, or null.
     *
     * @param  array<string, mixed>  $schema
     */
    public static function unresolved(array $schema): ?string
    {
        foreach (ComponentNames::references($schema) as $reference) {
            if (! str_starts_with($reference, self::PREFIX) || str_contains(substr($reference, strlen(self::PREFIX)), '/')) {
                return $reference;
            }
        }

        return self::unresolvedKeyword($schema, null);
    }

    /** @param  array<array-key, mixed>  $node */
    private static function unresolvedKeyword(array $node, ?string $inNameMap): ?string
    {
        foreach ($node as $key => $value) {
            $member = (string) $key;
            if ($inNameMap === null && (in_array($member, self::UNRESOLVED, true) || ($member === '$ref' && ! is_string($value)))) {
                return $member;
            }

            $found = (is_array($value) || $value instanceof stdClass) && ! DocumentMembers::holdsData($member, $value, $inNameMap)
                ? self::unresolvedKeyword((array) $value, DocumentMembers::nameMap($member, $inNameMap))
                : null;
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * The schemas that lead to a type which is not among them, directly or through others, each with the
     * reference it is lost at. Such a schema has to become `{}` whole: what a part of it accepts decides, under
     * `not` or `oneOf`, what the rest refuses, so no smaller change is sure to refuse nothing new.
     *
     * @param  array<string, array<string, mixed>>  $schemas  by what refers to each ({@see to()}), or by any
     *                                                        other key for a literal that is no type
     * @return array<string, string>
     */
    public static function lost(array $schemas): array
    {
        $referrers = [];
        foreach ($schemas as $at => $schema) {
            foreach (ComponentNames::references($schema) as $reference) {
                $referrers[$reference][] = $at;
            }
        }

        $lost = [];
        $queue = array_keys(array_diff_key($referrers, $schemas));
        for ($i = 0; $i < count($queue); $i++) {
            foreach ($referrers[$queue[$i]] ?? [] as $at) {
                if (! isset($lost[$at])) {
                    $lost[$at] = $lost[$queue[$i]] ?? $queue[$i];
                    $queue[] = $at;
                }
            }
        }

        return $lost;
    }
}
