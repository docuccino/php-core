<?php

declare(strict_types=1);

namespace Docuccino\Core\Packs;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Extensions\Contracts\RuleTransformer;
use Docuccino\Core\Extensions\Contracts\SchemaContext;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;
use Docuccino\Core\Extensions\Schema\EnumDecoration;
use Docuccino\Core\Extensions\Schema\ListValueNames;
use Docuccino\Core\Extensions\Validation\ValidationField;
use Docuccino\Core\Extensions\Validation\ValidationRule;

/**
 * The rules packs describe, last in the chain so any transformer written for a rule is heard first. An entry
 * is applied whole or not at all: a limit this cannot fill in, or one at odds with the field, leaves the
 * field as wide as it was and says so.
 *
 * Its entries are plain arrays on the instance, which is what keys the fragment cache on them.
 *
 * @internal
 *
 * @phpstan-import-type ResolvedEntry from ResolvedPacks
 */
#[ExtensionOrder(priority: Priorities::LAST)]
final readonly class PackRules implements RuleTransformer
{
    private const array SIZES = ['minLength', 'maxLength', 'minItems', 'maxItems'];

    private const array LOWER = ['minLength', 'minItems', 'minimum', 'exclusiveMinimum'];

    private const array UPPER = ['maxLength', 'maxItems', 'maximum', 'exclusiveMaximum'];

    /**
     * @param  array<string, ResolvedEntry>  $entries  by rule name or class
     * @param  list<string>  $fingerprints  {@see ResolvedPacks::$fingerprints}
     */
    public function __construct(
        private array $entries,
        public array $fingerprints = [],
    ) {}

    public function supports(ValidationRule $rule): bool
    {
        return isset($this->entries[$rule->name]);
    }

    public function handledRuleNames(): array
    {
        return array_map(strval(...), array_keys($this->entries));
    }

    public function apply(ValidationRule $rule, ValidationField $field, SchemaContext $context): void
    {
        $resolved = $this->entries[$rule->name];
        /** @var array{schema: array<string, mixed>, description?: string} $entry */
        $entry = $resolved['entry'];

        $schema = [];
        foreach ($entry['schema'] as $keyword => $value) {
            $argument = is_array($value) ? ($value['$arg'] ?? null) : null;
            if (is_string($argument) || is_int($argument)) {
                $value = self::argument($rule, (string) $keyword, $argument);
                if ($value === null) {
                    $this->refuse($rule, $field, $context, sprintf('%s needs %s, which could not be read as %s', $keyword, is_int($argument) ? 'parameter '.$argument : 'the argument $'.$argument, match (true) {
                        $keyword === 'enum' => 'a list of values',
                        in_array($keyword, self::SIZES, true) => 'a whole number from 0',
                        default => 'a number',
                    }), is_int($argument)
                        ? 'Write the parameter in the rule string.'
                        : 'Write the argument by position and as a plain value where the rule is used, rather than by name or from a variable or a call.');

                    return;
                }
            }
            $schema[$keyword] = $value;
        }

        $reversed = PackReader::reversed($schema);
        if ($reversed !== null) {
            $this->refuse($rule, $field, $context, sprintf('its %s would be above its %s', $reversed, PackReader::LIMITS[$reversed]), 'Check which argument the entry gives to which limit.');

            return;
        }

        $types = array_filter((array) ($schema['type'] ?? []), is_string(...));
        $shared = $types === [] || $field->types() === [] ? $types : self::shared($field->types(), array_values($types));
        if ($types !== [] && $shared === []) {
            $this->refuse($rule, $field, $context, sprintf('it says the value is %s, and the field\'s other rules say %s', implode(' or ', $types), implode(' or ', $field->types())), 'Correct the type in the pack, or the rules on the field.');

            return;
        }

        if ($shared !== []) {
            $field->setTypes(array_values($shared));
        }
        unset($schema['type']);
        foreach ($schema as $keyword => $value) {
            self::narrow($field, (string) $keyword, $value, $context);
        }
        // The rule may check more than its schema states, so an example worked out from the schema could be refused.
        $field->proposeExample(null);
        if (isset($entry['description'])) {
            $field->note($entry['description']);
        }
    }

    /** The value an argument gives a keyword, or null where it was not read or is no value for it. */
    private static function argument(ValidationRule $rule, string $keyword, string|int $argument): mixed
    {
        $value = is_int($argument) ? $rule->parameter($argument) : ($rule->arguments[$argument] ?? null);
        if ($keyword === 'enum') {
            return is_array($value) && $value !== [] ? $value : null;
        }

        if (is_string($value) && is_numeric($value)) {
            $value += 0;
        }
        if (! is_int($value) && ! is_float($value)) {
            return null;
        }

        return in_array($keyword, self::SIZES, true) && (! is_int($value) || $value < 0) ? null : $value;
    }

    /**
     * The types both sides admit, an integer being a number too.
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     * @return list<string>
     */
    private static function shared(array $a, array $b): array
    {
        $out = [];
        foreach ($a as $type) {
            if (in_array($type, $b, true) || ($type === 'integer' && in_array('number', $b, true))) {
                $out[] = $type;
            } elseif ($type === 'number' && in_array('integer', $b, true)) {
                $out[] = 'integer';
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Adds one keyword to what the field's other rules left: the tighter of two limits. Of two patterns or
     * lists, which one keyword cannot both state, the standing one is kept, which is wider and true.
     */
    private static function narrow(ValidationField $field, string $keyword, mixed $value, SchemaContext $context): void
    {
        if (! $field->has($keyword)) {
            foreach (is_array($value) ? self::decorated(array_values($value), $context) : [$keyword => $value] as $name => $stated) {
                $field->set((string) $name, $stated);
            }

            return;
        }

        $standing = $field->get($keyword);
        if (is_numeric($standing) && is_numeric($value)) {
            $tighter = in_array($keyword, self::LOWER, true) ? $value > $standing : (in_array($keyword, self::UPPER, true) && $value < $standing);
            if ($tighter) {
                $field->set($keyword, $value);
            }
        }
    }

    /**
     * A value list with the constant names every published list carries.
     *
     * @param  list<mixed>  $values
     * @return array<string, mixed>
     */
    private static function decorated(array $values, SchemaContext $context): array
    {
        $words = array_map(static fn (mixed $value): string => is_bool($value) || ! is_scalar($value) ? var_export($value, true) : (string) $value, $values);

        return EnumDecoration::apply(['enum' => $values], $context->representation()->enumNaming, ListValueNames::names($words), []);
    }

    private function refuse(ValidationRule $rule, ValidationField $field, SchemaContext $context, string $reason, string $help): void
    {
        $context->diagnostic(new Diagnostic(
            severity: Severity::Warning,
            code: 'pack.entry-unapplied',
            message: sprintf('Pack %s says what %s means, but not for the field "%s": %s. The field is documented without that rule.', $this->entries[$rule->name]['label'], $rule->name, $field->path(), $reason),
            help: $help,
        ));
    }
}
