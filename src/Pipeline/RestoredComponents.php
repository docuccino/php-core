<?php

declare(strict_types=1);

namespace Docuccino\Core\Pipeline;

use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;

/**
 * Puts the components of a stored fragment back into a build. A slot means whatever took it first in the build that
 * stored it, so no body is compared with one already here until everything it refers to is spelled as it is here.
 *
 * @internal
 */
final class RestoredComponents
{
    /**
     * The fragment on the slots its components landed in. Each asks for its name again rather than for the slot it
     * had: a suffix is earned from this build's registry, and the route that caused the old one may be gone.
     */
    public static function restore(OperationFragment $fragment, ComponentRegistry $components): OperationFragment
    {
        $schemas = self::schemas($fragment, $components);

        $responses = [];
        foreach (self::innermostFirst($fragment->componentResponses, 'responses') as $name) {
            $response = ComponentNames::rename($fragment->componentResponses[$name], $schemas);
            $slot = $components->registerResponse($fragment->componentResponseBases[$name] ?? $name, ComponentNames::rename($response, $responses, 'responses'));
            $responses += $slot === $name ? [] : [$name => $slot];
        }

        $securitySchemes = [];
        foreach ($fragment->componentSecuritySchemes as $key => $scheme) {
            $name = (string) $key;
            $slot = $components->registerSecurityScheme($fragment->componentSecuritySchemeBases[$name] ?? $name, $scheme);
            $securitySchemes += $slot === $name ? [] : [$name => $slot];
        }

        return $fragment->withRenamedComponents($schemas, $responses, $securitySchemes);
    }

    /** @return array<string, string> the slot each schema had → the one it has now, where they differ */
    private static function schemas(OperationFragment $fragment, ComponentRegistry $components): array
    {
        $moved = $filed = [];
        $asked = static fn (string $name): string => $fragment->componentSchemaBases[$name] ?? $name;
        $classes = array_intersect_key($fragment->componentSchemaIds, $fragment->componentSchemas);

        // A class is found by what it is, so its slot is known before its body, which may lead back to it.
        foreach ($classes as $key => $id) {
            $name = (string) $key;
            $slot = $components->reserveSchemaName($asked($name), $id);
            $moved += $slot === $name ? [] : [$name => $slot];
        }

        foreach (self::innermostFirst(array_diff_key($fragment->componentSchemas, $classes), 'schemas') as $name) {
            $filed[$name] = ComponentNames::rename($fragment->componentSchemas[$name], $moved);
            $slot = $components->registerSchema($asked($name), $filed[$name]);
            $moved += $slot === $name ? [] : [$name => $slot];
        }

        foreach ($fragment->componentSchemas as $key => $schema) {
            $name = (string) $key;
            $body = ComponentNames::rename($schema, $moved);
            if (isset($classes[$name])) {
                $components->registerSchema($asked($name), $body, $classes[$name]);
            } elseif ($body !== $filed[$name]) {
                // It leads back to itself, so it was filed before its own slot was known.
                $components->replaceSchema($moved[$name] ?? $name, $body, null);
            }
        }

        return $moved;
    }

    /**
     * The names of a bucket, each after those its body refers to.
     *
     * @param  array<string, array<string, mixed>>  $bucket
     * @return list<string>
     */
    private static function innermostFirst(array $bucket, string $kind): array
    {
        $ordered = $met = [];
        $visit = static function (string $name) use (&$visit, &$ordered, &$met, $bucket, $kind): void {
            if (isset($met[$name]) || ! isset($bucket[$name])) {
                return;
            }

            $met[$name] = true;
            foreach (ComponentNames::referenced($bucket[$name], $kind) as $inner) {
                $visit($inner);
            }
            $ordered[] = $name;
        };
        foreach (array_keys($bucket) as $name) {
            $visit((string) $name);
        }

        return $ordered;
    }
}
