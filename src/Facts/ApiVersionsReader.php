<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Versioning\DeclaredChange;
use Docuccino\Core\Versioning\DeclaredVersions;
use Docuccino\Core\Versioning\VersionEdit;

/**
 * Reads the `apiVersions` of a bundle. An edit that cannot be read is left out on its own, and a change whose scope
 * cannot be is left out whole: it would reach operations it was written to leave alone.
 *
 * @internal
 */
final class ApiVersionsReader
{
    /** How many changes one API may declare, and how many edits one of them. */
    private const int MAX = 10_000;

    public static function read(mixed $value, string $at, ValueReader $reader): DeclaredVersions
    {
        $sent = $reader->object($value, $at);
        if ($sent === null) {
            return new DeclaredVersions;
        }
        $reader->reportUnread($sent, ['published', 'changes'], $at);

        $changes = [];
        foreach (self::entries($sent, 'changes', $at, $reader) as $index => $change) {
            $changes[] = self::change($change, "{$at}.changes[{$index}]", $reader);
        }

        return new DeclaredVersions(
            array_values(array_filter($changes)),
            array_key_exists('published', $sent) ? $reader->proses($sent['published'], $at.'.published') ?? [] : [],
        );
    }

    private static function change(mixed $value, string $at, ValueReader $reader): ?DeclaredChange
    {
        $sent = $reader->object($value, $at);
        if ($sent === null) {
            return null;
        }
        $isWhole = $reader->reportUnread($sent, ['name', 'since', 'description', 'appliesTo', 'edits'], $at);
        $name = $reader->text($sent, 'name', $at);
        $since = self::prose($sent, 'since', $at, $reader);
        $appliesTo = array_key_exists('appliesTo', $sent) ? $reader->proses($sent['appliesTo'], $at.'.appliesTo') : [];
        if (! $isWhole || $name === null || $since === null || $appliesTo === null) {
            $reader->report($at, 'is left out, so no older version is given it');

            return null;
        }

        $edits = [];
        foreach (self::entries($sent, 'edits', $at, $reader) as $index => $edit) {
            $edits[] = self::edit($edit, "{$at}.edits[{$index}]", $reader);
        }

        return new DeclaredChange($name, $since, $reader->optionalProse($sent, 'description', $at) ?? '', $appliesTo, array_values(array_filter($edits)));
    }

    private static function edit(mixed $value, string $at, ValueReader $reader): ?VersionEdit
    {
        $sent = $reader->object($value, $at);
        $kind = $sent === null ? null : $reader->oneOf($sent, 'edit', array_keys(VersionEdit::KINDS), $at);
        if ($sent === null || $kind === null) {
            return null;
        }

        [$required, $optional] = VersionEdit::KINDS[$kind];
        $losses = $reader->losses();
        $reader->reportUnread($sent, ['edit', ...$required, ...$optional], $at);
        $texts = [];
        foreach (array_diff([...$required, ...$optional], ['value', 'required']) as $member) {
            $text = in_array($member, $required, true) ? self::prose($sent, $member, $at, $reader) : $reader->optionalProse($sent, $member, $at);
            if ($text !== null) {
                $texts[$member] = $text;
            }
        }
        $isRequired = $reader->flag($sent, 'required', $at) ?? false;
        $value = $sent['value'] ?? null;
        // JSON has one kind of number, so `1.0` is whole.
        $value = is_float($value) && $value === (float) (int) $value ? (int) $value : $value;
        if (in_array('value', $required, true) && ! is_string($value) && ! is_int($value)) {
            $reader->report($at.'.value', 'is not text or a whole number');
        }

        if ($reader->losses() !== $losses) {
            $reader->report($at, 'is left out of its change');

            return null;
        }

        return new VersionEdit(
            $kind,
            schema: $texts['schema'] ?? '',
            field: $texts['field'] ?? '',
            from: $texts['from'] ?? '',
            to: $texts['to'] ?? '',
            in: $texts['in'] ?? '',
            value: is_int($value) || is_string($value) ? $value : '',
            type: $texts['type'] ?? '',
            required: $isRequired,
            name: $texts['name'] ?? '',
            description: $texts['description'] ?? '',
            operation: $texts['operation'] ?? '',
            schemaId: $texts['schemaId'] ?? null,
            typeId: $texts['typeId'] ?? null,
        );
    }

    /**
     * Text of any kind, which has to be there. Whether it says anything is for {@see DeclaredVersions} to ask.
     *
     * @param  array<array-key, mixed>  $sent
     */
    private static function prose(array $sent, string $member, string $at, ValueReader $reader): ?string
    {
        if (! array_key_exists($member, $sent)) {
            $reader->report("{$at}.{$member}", 'is missing');
        }

        return $reader->optionalProse($sent, $member, $at);
    }

    /**
     * @param  array<array-key, mixed>  $sent
     * @return list<mixed>
     */
    private static function entries(array $sent, string $member, string $at, ValueReader $reader): array
    {
        $entries = array_key_exists($member, $sent) ? $reader->list($sent[$member], "{$at}.{$member}") : [];
        if (count($entries) > self::MAX) {
            $reader->report("{$at}.{$member}", 'has more than '.self::MAX.' of them, so none is read');

            return [];
        }

        return $entries;
    }
}
