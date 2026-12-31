<?php

declare(strict_types=1);

namespace Docuccino\Core\Packs;

use Docuccino\Core\SpecValidation\Finding;
use Docuccino\Core\SpecValidation\SchemaFindings;
use Opis\JsonSchema\Validator;
use RuntimeException;
use stdClass;

/**
 * The pack format's own JSON Schema, and every way a file fails it. The schema refuses what it does not
 * know, so a pack is read whole or not at all.
 *
 * @internal
 */
final class PackSchema
{
    public const string ID = 'https://spec.docuccino.app/pack/1/schema.json';

    private static ?Validator $validator = null;

    public static function path(): string
    {
        return dirname(__DIR__, 2).'/resources/spec/pack/1/schema.json';
    }

    /** @return list<Finding> */
    public static function findings(stdClass $pack): array
    {
        return SchemaFindings::of(self::$validator ??= self::validator(), $pack, self::ID);
    }

    private static function validator(): Validator
    {
        $schema = json_decode((string) file_get_contents(self::path()), flags: JSON_THROW_ON_ERROR);
        if (! $schema instanceof stdClass) {
            throw new RuntimeException('The pack schema is not a JSON object.');
        }

        $validator = SchemaFindings::collecting(new Validator);

        // Plain JSON Schema, without opis's own extensions.
        foreach (['allowDefaults', 'allowFilters', 'allowMappers', 'allowTemplates', 'allowGlobals', 'allowSlots', 'allowPragmas', 'allowDataKeyword', 'allowKeywordValidators', 'allowFormats'] as $option) {
            $validator->parser()->setOption($option, false);
        }

        $validator->resolver()?->registerRaw($schema, self::ID);

        return $validator;
    }
}
