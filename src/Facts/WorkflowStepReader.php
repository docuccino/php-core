<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Workflows\DeclaredSteps;
use stdClass;

/**
 * Reads the `workflowSteps` of an operation, for {@see DeclaredSteps::record()} to take. Each is read whole or left
 * out: one half read would tell a consumer to make a call that does not work.
 *
 * @internal
 */
final class WorkflowStepReader
{
    /** How many workflows one operation may be a step of, and past any that is. */
    private const int MAX = 1_000;

    /** The largest whole number every reader of JSON keeps. */
    private const int MAX_ORDER = 9_007_199_254_740_991;

    /** @return list<array{workflow: string, step: array<string, mixed>}> */
    public static function read(mixed $value, string $at, ValueReader $reader): array
    {
        $all = $reader->list($value, $at);
        if (count($all) > self::MAX) {
            $reader->report($at, 'has more than '.self::MAX.' of them, so none is read');

            return [];
        }

        $steps = [];
        foreach ($all as $index => $sent) {
            $step = self::step($sent, "{$at}[{$index}]", $reader);
            if ($step !== null) {
                $steps[] = $step;
            }
        }

        return $steps;
    }

    /** @return array{workflow: string, step: array<string, mixed>}|null */
    private static function step(mixed $value, string $at, ValueReader $reader): ?array
    {
        $sent = $reader->object($value, $at);
        if ($sent === null) {
            return null;
        }

        $losses = $reader->losses();
        $workflow = self::words($sent, 'workflow', $at, $reader);
        $step = array_key_exists(DeclaredSteps::UNREADABLE, $sent)
            ? [DeclaredSteps::UNREADABLE => self::words($sent, DeclaredSteps::UNREADABLE, $at, $reader)]
            : self::whole($sent, $at, $reader);

        if ($workflow === null || $reader->losses() !== $losses) {
            $reader->report($at, 'is left out of its workflow');

            return null;
        }
        $reader->reportUnread($sent, ['workflow', ...array_map(strval(...), array_keys($step))], $at);

        return ['workflow' => $workflow, 'step' => $step];
    }

    /**
     * What a step says of itself, each member it leaves out as a declaration that does not state it has it.
     *
     * @param  array<array-key, mixed>  $sent
     * @return array<string, mixed>
     */
    private static function whole(array $sent, string $at, ValueReader $reader): array
    {
        $order = $sent['order'] ?? null;
        // JSON has one kind of number, so `1.0` is whole.
        $isOrder = (is_int($order) || is_float($order)) && abs($order) <= self::MAX_ORDER && $order == (int) $order;
        if (! $isOrder) {
            $reader->report($at.'.order', 'is not a whole number of up to '.self::MAX_ORDER);
        }

        $parameters = array_key_exists('parameters', $sent) ? $reader->object($sent['parameters'], $at.'.parameters') ?? [] : [];
        $body = array_key_exists('body', $sent) ? $sent['body'] : null;
        if (array_key_exists('body', $sent) && ! is_array($body) && ! $body instanceof stdClass) {
            $reader->report($at.'.body', 'is not an object or a list');
        }
        if (TypeReader::nestsPast([$parameters, $body], TypeReader::MAX_NESTING)) {
            $reader->report($at, 'nests more than '.TypeReader::MAX_NESTING.' deep');
        }

        $outputs = array_key_exists('outputs', $sent) ? $reader->object($sent['outputs'], $at.'.outputs') ?? [] : [];
        foreach (array_keys($outputs) as $name) {
            self::words($outputs, (string) $name, $at.'.outputs', $reader);
        }

        return [
            'order' => $isOrder ? (int) $order : null,
            'id' => $reader->optionalProse($sent, 'id', $at) ?? '',
            'description' => $reader->optionalProse($sent, 'description', $at) ?? '',
            'parameters' => $parameters,
            'body' => $body,
            'contentType' => $reader->optionalProse($sent, 'contentType', $at) ?? 'application/json',
            'outputs' => $outputs,
        ];
    }

    /**
     * Text of any kind, which has to be there. Whether it will do as a name is the assembly's to say.
     *
     * @param  array<array-key, mixed>  $object
     */
    private static function words(array $object, string $member, string $at, ValueReader $reader): ?string
    {
        return $reader->optionalProse($object + [$member => null], $member, $at);
    }
}
