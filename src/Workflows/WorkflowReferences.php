<?php

declare(strict_types=1);

namespace Docuccino\Core\Workflows;

use Docuccino\Core\Contract\Pointer;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Document\Workflow\Workflow;
use Docuccino\Core\Document\Workflow\WorkflowStep;
use stdClass;

/**
 * What a workflow reads by a name that nothing has: `$inputs.<name>` and `$steps.<id>.outputs.<name>`. It is the one
 * report that makes authoring a workflow across several files safe, as a runner only meets a null.
 *
 * Only what is certainly wrong is reported. A workflow need not say what it takes, and a step can be in another document.
 *
 * @internal
 */
final class WorkflowReferences
{
    /** What a schema can say without taking a member that its `properties` do not name. Any other keyword might. */
    private const array CLOSED = ['$schema', '$id', '$comment', 'title', 'description', 'type', 'properties', 'required', 'default', 'examples', 'deprecated'];

    /** @var array<string, true> every reported expression with who reads it, as one mistake is one report */
    private array $reported = [];

    /** @var list<Diagnostic> */
    private array $diagnostics = [];

    /** @var array<string, true> the outputs a step can read, as an expression spells them */
    private array $available = [];

    /**
     * @param  list<string>|null  $inputs  what the workflow takes, or null where that is not settled
     * @param  array<string, true>  $here  the steps of the workflow in this document
     */
    private function __construct(
        private readonly string $workflow,
        private readonly ?array $inputs,
        private readonly array $here,
        private readonly bool $isWhole,
    ) {}

    /**
     * @param  bool  $isWhole  whether a step that is not in $workflow is nowhere else either
     * @return list<Diagnostic>
     */
    public static function audit(Workflow $workflow, bool $isWhole): array
    {
        $here = [];
        foreach ($workflow->steps as $step) {
            $here[$step->id] = true;
        }

        $audit = new self($workflow->id, self::inputs($workflow->inputs), $here, $isWhole);

        foreach ($workflow->steps as $step) {
            $audit->step($step);
        }
        foreach ($workflow->outputs as $name => $expression) {
            $audit->read(null, sprintf('its output `%s`', $name), $expression);
        }

        return $audit->diagnostics;
    }

    private function step(WorkflowStep $step): void
    {
        foreach ($step->parameters as $parameter) {
            $this->read($step->id, sprintf('its parameter `%s`', $parameter->name), $parameter->value);
        }
        if ($step->body !== null) {
            $this->body($step->id, $step->body->payload, []);
        }
        foreach ($step->outputs as $name => $expression) {
            $this->read($step->id, sprintf('its output `%s`', $name), $expression);
        }

        // Only now: a step cannot read what it has yet to answer.
        foreach (array_keys($step->outputs) as $name) {
            $this->available['$steps.'.$step->id.'.outputs.'.$name] = true;
        }
    }

    /** @param  list<string>  $path */
    private function body(string $step, mixed $value, array $path): void
    {
        if (is_array($value) || $value instanceof stdClass) {
            foreach ((array) $value as $key => $member) {
                $this->body($step, $member, [...$path, (string) $key]);
            }

            return;
        }

        $this->read($step, sprintf('its body at `%s`', Pointer::of($path)), $value);
    }

    private function read(?string $step, string $place, mixed $value): void
    {
        foreach (is_string($value) ? self::expressions($value) : [] as $expression) {
            $diagnostic = $this->judged($step, $place, $expression);

            if ($diagnostic !== null && ! isset($this->reported[$step.' '.$expression])) {
                $this->reported[$step.' '.$expression] = true;
                $this->diagnostics[] = $diagnostic;
            }
        }
    }

    private function judged(?string $step, string $place, string $expression): ?Diagnostic
    {
        $reader = $step === null ? sprintf('The workflow "%s"', $this->workflow) : sprintf('The step "%s" of the workflow "%s"', $step, $this->workflow);

        if (str_starts_with($expression, '$inputs.')) {
            $known = array_map(static fn (string $name): string => '$inputs.'.$name, $this->inputs ?? []);

            return $this->inputs === null || self::names($known, $expression) ? null : new Diagnostic(
                severity: Severity::Warning,
                code: 'workflow.input-undeclared',
                message: sprintf('%s reads `%s` in %s, which is no input the workflow describes.', $reader, $expression, $place),
                help: sprintf('Correct the name, or describe the input under `inputs` of the workflow in docuccino.yaml. It describes %s.', self::listed($known)),
            );
        }

        $known = array_map(strval(...), array_keys($this->available));
        $isHere = isset($this->here[explode('.', $expression)[1]]);

        return self::names($known, $expression) || (! $isHere && ! $this->isWhole) ? null : new Diagnostic(
            severity: Severity::Warning,
            code: 'workflow.output-unresolved',
            message: sprintf('%s reads `%s` in %s, which no %s of it produces.', $reader, $expression, $place, $step === null ? 'step' : 'earlier step'),
            help: sprintf(
                'An output is readable only after the step that declares it has run. Check the id of the step and the name of the output, and that the step comes earlier in the order. %s',
                $known === [] ? 'No step before this one declares an output.' : sprintf('What there is to read here: %s.', self::listed($known)),
            ),
        );
    }

    /**
     * The inputs and outputs a text reads: the whole of it, or each part in braces. In any other place Arazzo leaves
     * the text as it is.
     *
     * @return list<string>
     */
    private static function expressions(string $text): array
    {
        $name = '(\$inputs\.[A-Za-z0-9._-]+|\$steps\.[A-Za-z0-9_-]+\.outputs\.[A-Za-z0-9._-]+)(?:#[^{}]*)?';

        if (preg_match('/^'.$name.'$/D', $text, $whole) === 1) {
            return [$whole[1]];
        }

        preg_match_all('/\{'.$name.'\}/', $text, $parts);

        return $parts[1];
    }

    /**
     * Whether one of $known is what $expression reads, or what it reads a part of: a name may hold a dot itself, so
     * `a.b` can be either.
     *
     * @param  list<string>  $known
     */
    private static function names(array $known, string $expression): bool
    {
        return array_any($known, static fn (string $name): bool => $expression === $name || str_starts_with($expression, $name.'.'));
    }

    /**
     * What the workflow takes, or null where its schema names nothing, or takes more than it names.
     *
     * @param  array<string, mixed>  $schema
     * @return list<string>|null
     */
    private static function inputs(array $schema): ?array
    {
        $properties = $schema['properties'] ?? null;
        // `additionalProperties: false` takes nothing more either.
        $opening = array_filter(array_diff_key($schema, array_flip(self::CLOSED)), static fn (mixed $value): bool => $value !== false);

        if (! is_array($properties) || $properties === [] || $opening !== []) {
            return null;
        }

        $required = is_array($schema['required'] ?? null) ? array_filter($schema['required'], is_string(...)) : [];

        return array_values(array_unique([...array_map(strval(...), array_keys($properties)), ...$required]));
    }

    /** @param  list<string>  $names */
    private static function listed(array $names): string
    {
        sort($names);

        return implode(', ', array_map(static fn (string $name): string => sprintf('`%s`', $name), $names));
    }
}
