<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Support\Arr;

/**
 * Reads the facts about a response. One whose status, rank or body cannot be read is left out, and
 * {@see FactsBundle} says what the operation may still promise. Prose, a name, an example or a header that
 * cannot be read is left out alone, since saying nothing of it promises nothing.
 *
 * @internal
 */
final class ResponseFactReader
{
    private const array MEMBERS = ['status', 'statusRead', 'sharedResponse', 'component', 'componentChosen', 'componentCovers', 'componentDescription', 'description', 'headers', 'mediaType', 'type', 'constraints', 'schema', 'isWhole', 'namesMediaType', 'typeDescription', 'isThrown'];

    /** @param  array<array-key, mixed>  $fact */
    public static function read(array $fact, string $at, ValueReader $reader): ?ResponseFact
    {
        $reader->reportUnread($fact, [...FactReader::MEMBERS, ...self::MEMBERS], $at);

        $by = $reader->contribution($fact, $at);
        $status = self::affected($fact, $at, $reader);
        $isWhole = $reader->flag($fact, 'isWhole', $at);
        $namesMediaType = $reader->flag($fact, 'namesMediaType', $at);
        $isThrown = $reader->flag($fact, 'isThrown', $at);
        $mediaType = $reader->optionalText($fact, 'mediaType', $at);
        $schema = FactType::stated($fact, $at, $reader);
        $shared = $reader->optionalText($fact, 'sharedResponse', $at);
        if ($shared !== null && ! ComponentNames::isLegal($shared)) {
            $reader->report($at.'.sharedResponse', 'is not a key a shared response can have');
            $shared = null;
        }

        if ($by === null || $status === null
            || ($isWhole === null && array_key_exists('isWhole', $fact))
            || ($namesMediaType === null && array_key_exists('namesMediaType', $fact))
            || ($isThrown === null && array_key_exists('isThrown', $fact))
            || ($mediaType === null && array_key_exists('mediaType', $fact))
            || ($schema === null && (array_key_exists('type', $fact) || array_key_exists('schema', $fact)))
            || ($shared === null && array_key_exists('sharedResponse', $fact))) {
            return null;
        }

        if ($schema !== null && $mediaType === null) {
            $reader->report($at, 'has a body and no media type');

            return null;
        }
        if ($schema === null && $mediaType !== null) {
            $reader->report($at, 'says what its body is sent as and not what it is, so it may be anything');
            $schema = [];
        }
        $schema = $schema === null ? null : TypeReader::forDraft($schema, $at.'.schema', $reader);

        return new ResponseFact(
            status: $status,
            by: $by,
            description: $reader->optionalProse($fact, 'description', $at),
            statusRead: $reader->flag($fact, 'statusRead', $at),
            component: self::component($fact, $at, $reader),
            reference: $shared === null ? null : ResponseFact::SHARED.$shared,
            headers: array_key_exists('headers', $fact) ? self::headers($fact['headers'], $at.'.headers', $reader) : null,
            mediaType: $mediaType,
            schema: $schema,
            isWhole: $isWhole === true,
            namesMediaType: $namesMediaType === true,
            typeDescription: $reader->optionalProse($fact, 'typeDescription', $at),
            isThrown: $isThrown === true,
        );
    }

    /** @param  array<array-key, mixed>  $fact */
    public static function examples(array $fact, string $at, ValueReader $reader): ?ResponseExamplesFact
    {
        $reader->reportUnread($fact, [...FactReader::MEMBERS, 'status', 'mediaType', 'example', 'filled', 'examples'], $at);
        $by = $reader->contribution($fact, $at);
        $status = self::affected($fact, $at, $reader);
        $mediaType = $reader->text($fact, 'mediaType', $at);
        if ($by === null || $status === null || $mediaType === null) {
            return null;
        }

        $named = [];
        foreach (array_key_exists('examples', $fact) ? $reader->object($fact['examples'], $at.'.examples') ?? [] : [] as $name => $sent) {
            $example = $reader->object($sent, "{$at}.examples.{$name}");
            if ($example !== null) {
                $named[(string) $name] = Arr::stringKeyed($example);
            }
        }
        $filled = array_key_exists('filled', $fact) ? $reader->names($fact['filled'], $at.'.filled') ?? [] : [];

        return new ResponseExamplesFact($status, $mediaType, $by, array_key_exists('example', $fact) ? ['example' => $fact['example']] : [], $filled, $named);
    }

    /** @param  array<array-key, mixed>  $fact */
    public static function settled(array $fact, string $at, ValueReader $reader): ?SettledStatusFact
    {
        $reader->reportUnread($fact, [...FactReader::MEMBERS, 'status', 'standIn'], $at);
        $by = $reader->contribution($fact, $at, asWritten: true);
        $standIn = $reader->oneOf($fact, 'standIn', [OperationDraft::REDIRECT_RANGE, OperationDraft::UNREAD_STATUS], $at);
        $status = array_key_exists('status', $fact) ? self::affected($fact, $at, $reader) : null;
        if ($by === null || $standIn === null || ($status === null && array_key_exists('status', $fact))) {
            return null;
        }
        if ($status !== null && ! in_array($standIn, OperationDraft::standInsFor($status), true)) {
            $reader->report($at.'.status', "is not one that `{$standIn}` stands in for");

            return null;
        }

        return new SettledStatusFact($standIn, $status, $by);
    }

    /**
     * The status a fact is about, which it says twice.
     *
     * @param  array<array-key, mixed>  $fact
     */
    private static function affected(array $fact, string $at, ValueReader $reader): ?string
    {
        $status = self::status($fact['status'] ?? null);
        if ($status === null || ! in_array($fact['affects'] ?? null, ['response', 'response:'.$status], true)) {
            $reader->report($at.'.status', 'is not a status, or not the one it says it affects');

            return null;
        }

        return $status;
    }

    /**
     * The key an answer is given at, a number where it is a code. Null where it is not written as one, which is not to
     * say that it is a status: the draft decides that, and reports one that is none.
     */
    public static function status(mixed $value): ?string
    {
        return is_int($value) || (is_string($value) && ! ctype_digit($value) && ValueReader::isSpelling($value)) ? (string) $value : null;
    }

    /** @param  array<array-key, mixed>  $fact */
    private static function component(array $fact, string $at, ValueReader $reader): ?ErrorName
    {
        $name = $reader->optionalText($fact, 'component', $at);
        if ($name === null) {
            return null;
        }

        if (! ComponentNames::isLegal($name)) {
            $reader->report($at.'.component', 'is not a name a component can have');

            return null;
        }

        return new ErrorName(
            $name,
            isStatusDefault: $reader->flag($fact, 'componentChosen', $at) === false,
            namesResponse: array_key_exists('componentCovers', $fact) && $reader->oneOf($fact, 'componentCovers', ['response'], $at) !== null,
            description: $reader->optionalProse($fact, 'componentDescription', $at),
        );
    }

    /** @return array<string, array<string, mixed>>|null */
    private static function headers(mixed $value, string $at, ValueReader $reader): ?array
    {
        $headers = [];
        foreach ($reader->list($value, $at) as $index => $sent) {
            $where = "{$at}[{$index}]";
            $header = $reader->object($sent, $where);
            $name = $header === null ? null : $reader->text($header, 'name', $where);
            if ($header === null || $name === null) {
                continue;
            }

            if (! ParameterFact::canBeNamed('header', $name) || isset($headers[$name])) {
                $reader->report($where.'.name', 'is not the name of a header, or is a second one');

                continue;
            }

            $read = self::header($header, $where, $reader);
            if ($read !== null) {
                $headers[$name] = $read;
            }
        }

        return $headers === [] ? null : $headers;
    }

    /**
     * @param  array<array-key, mixed>  $header
     * @return array<string, mixed>|null
     */
    private static function header(array $header, string $at, ValueReader $reader): ?array
    {
        if (array_key_exists('openapi', $header)) {
            $reader->reportUnread($header, ['name', 'openapi'], $at);
            $literal = $reader->object($header['openapi'], $at.'.openapi');
            if ($literal === null || TypeReferences::unresolved(Arr::stringKeyed($literal)) !== null) {
                $reader->report($at.'.openapi', 'is not a header this can publish');

                return null;
            }

            return LiteralObjects::held(Arr::stringKeyed($literal), LiteralObjects::HOLDER);
        }

        $reader->reportUnread($header, ['name', 'type', 'constraints', 'schema', 'presence', 'description', 'example'], $at);
        $description = $reader->optionalProse($header, 'description', $at);
        $presence = array_key_exists('presence', $header) ? $reader->oneOf($header, 'presence', ['required', 'optional'], $at) : null;

        return [
            ...($description === null ? [] : ['description' => $description]),
            ...($presence === null ? [] : ['required' => $presence === 'required']),
            // Sent, and nothing known of its value, where that cannot be read.
            'schema' => FactType::stated($header, $at, $reader) ?? [],
            ...(array_key_exists('example', $header) ? ['example' => $header['example']] : []),
        ];
    }
}
