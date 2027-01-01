<?php

declare(strict_types=1);

namespace Docuccino\Core\Diff;

use Docuccino\Core\Contract\Pointer;
use Docuccino\Core\Document\DocumentGraph;
use Docuccino\Core\Document\UirDocument;

/**
 * Which `components.schemas` entries a document actually uses. The roots are the names anything outside
 * `components.schemas` mentions — operations, webhooks, the other component sections — closed transitively
 * over the schemas those reach, so a schema named only by an unreachable one is unreachable too and a cycle
 * between them terminates on the visited set.
 *
 * It reads every string, not only `$ref`, because the two mistakes cost differently: reading a used schema
 * as unused would downgrade a real breaking change, while naming one that a `discriminator` mapping or a
 * description merely mentions costs nothing but a report line.
 *
 * The scan and the transitive closure are shared with {@see SchemaDirection}, which runs them from
 * direction-partitioned roots instead of all of them.
 *
 * @internal
 */
final readonly class SchemaReachability
{
    private const string PREFIX = '#/components/schemas/';

    /**
     * @param  array<array-key, true>  $names
     * @param  array<array-key, array<array-key, true>>  $reachedFrom  the schemas each schema leads to, itself
     */
    private function __construct(private array $names, private array $reachedFrom) {}

    public static function of(UirDocument $document): self
    {
        $reachedFrom = self::reachedFrom($document);

        return new self(self::close(self::rootsOf($document), $reachedFrom), $reachedFrom);
    }

    public function reaches(string $name): bool
    {
        return isset($this->names[$name]);
    }

    /**
     * What each schema names itself, and what a `discriminator` lets stand in for it.
     *
     * @return array<array-key, array<array-key, true>>
     */
    private static function reachedFrom(UirDocument $document): array
    {
        $schemas = array_filter($document->components?->schemaValues() ?? [], is_array(...));
        $reached = array_map(self::namesIn(...), $schemas);
        foreach (self::subtypes($schemas) as $parent => $subtypes) {
            $reached[$parent] += $subtypes;
        }

        return $reached;
    }

    /**
     * $roots and every schema they lead to.
     *
     * @param  array<array-key, true>  $roots
     * @return array<array-key, true>
     */
    public function from(array $roots): array
    {
        return self::close($roots, $this->reachedFrom);
    }

    /**
     * @param  array<array-key, true>  $roots
     * @param  array<array-key, array<array-key, true>>  $reachedFrom
     * @return array<array-key, true>
     */
    private static function close(array $roots, array $reachedFrom): array
    {
        $reached = $roots;
        $pending = array_keys($reached);

        while ($pending !== []) {
            foreach ($reachedFrom[array_pop($pending)] ?? [] as $name => $_) {
                if (! isset($reached[$name])) {
                    $reached[$name] = true;
                    $pending[] = $name;
                }
            }
        }

        return $reached;
    }

    /**
     * What may stand where a schema with a `discriminator` is named without being named itself: every schema that
     * extends it through `allOf`, at any remove. OpenAPI lets the tag be the name of any of those.
     *
     * @param  array<string, array<array-key, mixed>>  $schemas
     * @return array<string, array<string, true>> parent => the schemas beneath it
     */
    private static function subtypes(array $schemas): array
    {
        $children = [];
        foreach ($schemas as $name => $schema) {
            foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $part) {
                $parent = is_array($part) && is_string($part['$ref'] ?? null) ? DocumentGraph::componentParts($part['$ref']) : null;
                if ($parent !== null && $parent[0] === 'schemas') {
                    $children[$parent[1]][$name] = true;
                }
            }
        }

        $out = [];
        foreach (array_keys($children) as $parent) {
            if (is_array($schemas[$parent]['discriminator'] ?? null)) {
                $out[$parent] = $children[$parent];
                for ($pending = $children[$parent]; $pending !== []; $out[$parent] += $pending) {
                    $pending = array_diff_key(array_replace([], ...array_values(array_intersect_key($children, $pending))), $out[$parent]);
                }
            }
        }

        return $out;
    }

    /**
     * @return array<string, true>
     */
    private static function rootsOf(UirDocument $document): array
    {
        $data = $document->toArray();
        $components = $data['components'] ?? null;

        if (is_array($components)) {
            unset($components['schemas']);
            $data['components'] = $components;
        }

        return self::namesIn($data);
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @return array<string, true>
     */
    public static function namesIn(array $node): array
    {
        return self::mentionsIn($node)[0];
    }

    /**
     * The schemas $node names, and the pointers it holds to any other component.
     *
     * @param  array<array-key, mixed>  $node
     * @return array{array<string, true>, array<string, true>}
     */
    public static function mentionsIn(array $node): array
    {
        $names = $pointers = [];
        self::collect($node, $names, $pointers);

        return [$names, $pointers];
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @param  array<string, true>  $out
     * @param  array<string, true>  $pointers
     */
    private static function collect(array $node, array &$out, array &$pointers): void
    {
        foreach ($node as $key => $value) {
            if (is_array($value)) {
                self::collect($value, $out, $pointers);
                // A tag may name its schema without a pointer.
                if ($key === 'discriminator' && is_array($value['mapping'] ?? null)) {
                    $out += array_fill_keys(array_filter($value['mapping'], static fn (mixed $name): bool => is_string($name) && preg_match('/^[\w.-]+$/', $name) === 1), true);
                }
            } elseif ($key === '$ref' && is_string($value) && str_starts_with($value, '#/components/') && ! str_starts_with($value, self::PREFIX)) {
                $pointers[$value] = true;
            } elseif (is_string($value)) {
                self::namesInString($value, $out);
            }
        }
    }

    /**
     * @param  array<string, true>  $out
     */
    private static function namesInString(string $value, array &$out): void
    {
        $offset = 0;

        while (($at = strpos($value, self::PREFIX, $offset)) !== false) {
            $start = $at + strlen(self::PREFIX);
            $end = strpos($value, '/', $start);
            $segment = $end === false ? substr($value, $start) : substr($value, $start, $end - $start);
            $offset = $start;

            if ($segment === '') {
                continue;
            }

            // Both spellings: a pointer escapes `/` and `~`, a URI fragment escapes more again, and which
            // one a hand-written artifact used is not worth guessing at.
            $out[$segment] = true;
            $out[Pointer::unescape(rawurldecode($segment))] = true;
        }
    }
}
