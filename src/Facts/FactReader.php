<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Patch\Contribution;
use stdClass;

/**
 * Hands each fact to the reader of its kind: every kind has a reader class of its own. One with none is
 * reported and left out, because an adapter may be newer than what reads it.
 *
 * @internal
 */
final class FactReader
{
    /** What a fact of any kind may carry. */
    public const array MEMBERS = ['fact', 'affects', 'producer', 'layer', 'specificity', 'confidence', 'source'];

    /** What an adapter saw and could not translate (docs/design/multi-language.md §6). */
    private const string NATIVE = 'native';

    /** The parts a fact can affect that say nothing of who may call the operation. The operation as a whole is not one. */
    private const string OTHER_PARTS = '/\A(path|query|header|cookie|body|response(:([1-5](XX|\d\d)|default))?)\z/';

    /** The same of a JSON Pointer into the operation. */
    private const string OTHER_TARGETS = '#\A/(parameters|requestBody|responses)(/|\z)#';

    public static function read(mixed $value, string $at, ValueReader $reader): ?Fact
    {
        $fact = $reader->object($value, $at);
        if ($fact === null) {
            return null;
        }
        ValueReader::required($fact, ['fact', 'affects', 'producer', 'layer'], $at);
        $kind = $reader->text($fact, 'fact', $at);

        return match ($kind) {
            ParameterFact::KIND => ParameterFactReader::read($fact, $at, $reader),
            BodyFact::KIND => BodyFactReader::read($fact, $at, $reader),
            OperationFact::KIND => OperationFactReader::read($fact, $at, $reader),
            SecurityFact::KIND => SecurityFactReader::read($fact, $at, $reader),
            AuthorizationFact::KIND => AuthorizationFactReader::read($fact, $at, $reader),
            ResponseFact::KIND, ResponseFact::ERROR => ResponseFactReader::read($fact, $at, $reader),
            ResponseExamplesFact::KIND => ResponseFactReader::examples($fact, $at, $reader),
            SettledStatusFact::KIND => ResponseFactReader::settled($fact, $at, $reader),
            OpenApiFact::KIND => OpenApiFactReader::read($fact, $at, $reader),
            self::NATIVE => self::unread($at, $reader),
            default => throw new UnreadableBundleException($at, $kind === null ? 'does not say what kind of fact it is' : "is a `{$kind}` fact, which this version of Docuccino does not know", UnreadableBundleException::UPDATE),
        };
    }

    /**
     * Whether a fact that could not be read may have said who the operation is for. Publishing the operation
     * without it could show as open what is not, so this answers yes unless the fact shows it said something else.
     */
    public static function mayRestrict(mixed $value): bool
    {
        $fact = $value instanceof stdClass ? get_object_vars($value) : $value;
        if (! is_array($fact)) {
            return true;
        }

        $affects = $fact['affects'] ?? null;
        $another = is_string($affects) && preg_match(self::OTHER_PARTS, $affects) === 1;

        return match ($fact['fact'] ?? null) {
            OperationFact::KIND, SecurityFact::KIND, AuthorizationFact::KIND => true,
            BodyFact::KIND, ParameterFact::KIND => $affects === 'operation' || $affects === 'security',
            // It writes where its target says, whatever it says it affects.
            OpenApiFact::KIND => ! $another || ! is_string($fact['target'] ?? null) || preg_match(self::OTHER_TARGETS, $fact['target']) !== 1,
            default => ! $another,
        };
    }

    /**
     * What every kind writes of {@see MEMBERS}.
     *
     * @return array<string, mixed>
     */
    public static function envelope(string $kind, string $affects, Contribution $by): array
    {
        return [
            'fact' => $kind,
            'affects' => $affects,
            'producer' => $by->producer,
            'layer' => $by->layer->label(),
            ...($by->specificity === 0 ? [] : ['specificity' => $by->specificity]),
            ...($by->confidence === null ? [] : ['confidence' => $by->confidence]),
            ...($by->source === null ? [] : ['source' => $by->source->toArray()]),
        ];
    }

    /**
     * A fact as data with each component it names renamed, whatever kind of fact it is.
     *
     * @param  array<string, mixed>  $fact
     * @param  array<string, string>  $schemas  as {@see ComponentNames::rename()} takes them, and the others alike
     * @param  array<string, string>  $responses
     * @param  array<string, string>  $securitySchemes
     * @return array<string, mixed>
     */
    public static function renamedIn(array $fact, array $schemas, array $responses, array $securitySchemes): array
    {
        return OpenApiFact::renamedIn(ResponseFact::renamedIn(FactType::renamedIn(SecurityFact::renamedIn($fact, $securitySchemes), $schemas), $schemas, $responses), $schemas, $responses, $securitySchemes);
    }

    private static function unread(string $at, ValueReader $reader): null
    {
        $reader->report($at, 'is something the adapter could not translate, and nothing here can either');

        return null;
    }
}
