<?php

declare(strict_types=1);

namespace Docuccino\Core\Draft;

use Docuccino\Core\Extensions\Schema\SchemaUnion;
use Docuccino\Core\Facts\ErrorName;
use Docuccino\Core\Support\Arr;
use Docuccino\Core\Support\Json;
use Docuccino\Core\Support\JsonValue;

/**
 * The body of a status an action both returns a response at and throws at. Either is sent, so both are published,
 * and one that takes in another stands for the two: what is true comes before the name of an error.
 *
 * @internal
 */
final readonly class JoinedBody
{
    private const array MEMBERS = ['properties' => true, 'required' => true, 'additionalProperties' => true];

    /**
     * @param  array<string, mixed>  $schema
     * @param  bool  $isThrown  whether it is one thrown body, which `$name` is then the name of
     */
    private function __construct(public array $schema, public bool $isThrown = false, public ?ErrorName $name = null) {}

    /**
     * @param  array<string, mixed>|null  $returned  null where nothing is
     * @param  non-empty-list<array{schema: array<string, mixed>, by: mixed, name: ?ErrorName}>  $thrown  in any order
     */
    public static function of(?array $returned, array $thrown): self
    {
        $names = $errors = [];
        foreach ($thrown as ['schema' => $schema, 'name' => $name]) {
            $names[$key = Json::stable($schema)][] = $name;
            $errors[$key] = $schema;
        }
        ksort($errors, SORT_STRING);
        $answers = $returned === null ? [] : (array_keys($returned) === ['anyOf'] && is_array($returned['anyOf']) ? array_values($returned['anyOf']) : [$returned]);

        // An error first, so that it is the one that stands where the two say the same.
        $stands = [];
        foreach ([...$errors, ...$answers] as $key => $schema) {
            $schema = Arr::stringKeyed((array) $schema);
            foreach ($stands as $other => $standing) {
                if (self::takesIn($standing, $schema)) {
                    continue 2;
                }
                if (self::takesIn($schema, $standing)) {
                    unset($stands[$other]);
                }
            }
            $stands[$key] = $schema;
        }

        $sent = array_intersect_key($stands, $errors);
        if (count($stands) === 1) {
            $key = array_key_first($stands);

            return new self($stands[$key], $sent !== [], self::agreed($names[$key] ?? []));
        }
        foreach ($sent as $key => $schema) {
            $sent[$key] = self::named($schema, self::agreed($names[$key]));
        }

        return new self(SchemaUnion::of(array_values([...array_diff_key($stands, $errors), ...$sent]), false));
    }

    /**
     * A body with the name it asks for where it is shared.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public static function named(array $schema, ?ErrorName $name): array
    {
        $facts = array_filter([ResponseDraft::COMPONENT => $name?->name, ResponseDraft::COMPONENT_DESCRIPTION => $name?->description]);

        return $facts === [] ? $schema : Arr::stringKeyed(array_replace_recursive($schema, ['x-docuccino' => ['facts' => $facts]]));
    }

    /**
     * The name of a body several errors send: the one somebody chose, and none where they chose two.
     *
     * @param  list<?ErrorName>  $names
     */
    private static function agreed(array $names): ?ErrorName
    {
        $names = array_filter($names);
        $names = array_unique(array_filter($names, static fn (ErrorName $name): bool => ! $name->isStatusDefault) ?: $names, SORT_REGULAR);

        return count($names) === 1 ? array_values($names)[0] : null;
    }

    /**
     * Whether `$wide` says every body `$narrow` does. A member it has no word for counts against it: JSON Schema
     * would let one by, and the reader would never hear of it.
     *
     * @param  array<array-key, mixed>  $wide
     * @param  array<array-key, mixed>  $narrow
     */
    private static function takesIn(array $wide, array $narrow): bool
    {
        foreach (array_diff_key($wide, self::MEMBERS) as $keyword => $value) {
            if (! SchemaKeywords::saysNothingAboutTheInstance((string) $keyword) && (! array_key_exists($keyword, $narrow) || ! JsonValue::same($narrow[$keyword], $value))) {
                return false;
            }
        }
        if (array_intersect_key($wide, self::MEMBERS) === []) {
            return true;
        }

        $members = (array) ($narrow['properties'] ?? []) + (isset($narrow['additionalProperties']) ? ["\0" => $narrow['additionalProperties']] : []);
        foreach ($members as $name => $member) {
            $in = ((array) ($wide['properties'] ?? []))[$name] ?? $wide['additionalProperties'] ?? null;
            if ($in !== true && (! is_array($in) || ! is_array($member) || ! self::takesIn($in, $member))) {
                return false;
            }
        }

        return $members !== [] && array_diff(array_filter((array) ($wide['required'] ?? []), is_string(...)), array_filter((array) ($narrow['required'] ?? []), is_string(...))) === [];
    }
}
