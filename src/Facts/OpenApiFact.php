<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Closure;
use Docuccino\Core\Contract\Pointer;
use Docuccino\Core\Document\Parameter;
use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Draft\ParameterDraft;
use Docuccino\Core\Draft\ResponseDraft;
use Docuccino\Core\Draft\SchemaDraft;
use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Patch\Remove;
use Docuccino\Core\Support\Arr;
use stdClass;

/**
 * A literal piece of OpenAPI and where in the operation it goes: the `openapi` fact of docs/design/multi-language.md §4,
 * which lists the places. A null takes away what is there, wherever a null could not itself be published.
 *
 * @internal
 */
final readonly class OpenApiFact implements TypedFact
{
    public const string KIND = 'openapi';

    private const string SECURITY = '/security';

    /** The members a draft reads as a value of one type, and would drop where they were of another. */
    private const array READ_AS = [
        'operation' => ['operationId' => 'text', 'summary' => 'text', 'description' => 'text', 'deprecated' => 'flag', 'tags' => 'names', 'security' => 'objects'],
        'parameter' => ['description' => 'text', 'required' => 'flag', 'deprecated' => 'flag'],
        'response' => ['$ref' => 'text', 'description' => 'text', 'headers' => 'object'],
        'schema' => ['description' => 'text', 'required' => 'names'],
    ];

    /**
     * @param  string  $target  a JSON Pointer into the operation, with a parameter named `in:name` in place of a number
     * @param  bool  $isWhole  whether a schema is the whole shape, not something to add to a lower layer's
     * @param  bool  $isNote  whether the value goes beneath whatever description wins, contesting none
     * @param  bool  $inDescription  whether the description of the same producer says that note already
     */
    public function __construct(
        public string $target,
        public mixed $value,
        public Contribution $by,
        public bool $isWhole = false,
        public bool $isNote = false,
        public bool $inDescription = false,
    ) {}

    /** What a fact with this target is about, in the words of `affects`. */
    public static function affects(string $target): string
    {
        [$member, $key] = [...self::segments($target), '', ''];

        return match (true) {
            $member === 'parameters' && self::location($key) !== null => (string) self::location($key),
            $member === 'requestBody' => 'body',
            $member === 'responses' && self::statusOf($key) !== null => 'response:'.$key,
            $member === 'responses' => 'response',
            $member === 'security' => 'security',
            default => 'operation',
        };
    }

    /** The status it is about, or null where it is about something else. */
    public function status(): ?string
    {
        $segments = self::segments($this->target);

        return $segments[0] === 'responses' && isset($segments[1]) ? $segments[1] : null;
    }

    /** @return list<string> the security schemes it asks for */
    public function schemes(): array
    {
        return $this->target === self::SECURITY ? (new SecurityFact(self::requirements($this->value), $this->by))->schemes() : [];
    }

    /** @return list<string> the key of each shared response it refers to */
    public function sharedResponses(): array
    {
        return ComponentNames::referenced((array) self::nested(self::segments($this->target), $this->value), 'responses');
    }

    /** @return list<array<string, mixed>> */
    private static function requirements(mixed $value): array
    {
        return array_map(static fn (mixed $requirement): array => Arr::stringKeyed((array) $requirement), is_array($value) ? array_values($value) : []);
    }

    /** Whether it is written at a place or inside it. */
    public function isIn(string $place): bool
    {
        return $this->target === $place || str_starts_with($this->target, $place.'/');
    }

    /** Whether there is such a place, and the value is one that can go there. */
    public function canApply(): bool
    {
        return $this->write() !== null;
    }

    public function applyTo(OperationDraft $operation): void
    {
        ($this->write() ?? static fn (): null => null)($operation);
    }

    public function schemas(): array
    {
        return $this->value === null ? [] : ['' => Arr::stringKeyed(self::nested(self::segments($this->target), $this->value))];
    }

    public function withSchemas(array $schemas): static
    {
        $value = isset($schemas['']) ? Arr::valueAt($schemas[''], self::segments($this->target)) : $this->value;

        return new self($this->target, $value, $this->by, $this->isWhole && $value !== null, $this->isNote, $this->inDescription);
    }

    public function toArray(): array
    {
        return [
            ...FactReader::envelope(self::KIND, self::affects($this->target), $this->by),
            'target' => $this->target,
            'value' => self::spelled($this->target, $this->value, sent: true),
            ...($this->isWhole ? ['isWhole' => true] : []),
            ...($this->isNote ? ['isNote' => true] : []),
            ...($this->inDescription ? ['inDescription' => true] : []),
        ];
    }

    /**
     * A fact as data with the components it refers to renamed, whatever kind of fact it is.
     *
     * @param  array<string, mixed>  $fact
     * @param  array<string, string>  $schemas  as {@see ComponentNames::rename()} takes them
     * @param  array<string, string>  $responses
     * @param  array<string, string>  $securitySchemes
     * @return array<string, mixed>
     */
    public static function renamedIn(array $fact, array $schemas, array $responses, array $securitySchemes): array
    {
        if ($schemas + $responses + $securitySchemes === [] || ($fact['fact'] ?? null) !== self::KIND || ! is_string($fact['target'] ?? null)) {
            return $fact;
        }
        if ($fact['target'] === self::SECURITY && is_array($fact['value'] ?? null)) {
            return [...$fact, 'value' => SecurityFact::asObjects(SecurityFact::renamed(self::requirements($fact['value']), $securitySchemes))];
        }
        $segments = self::segments($fact['target']);
        $renamed = ComponentNames::rename(self::nested($segments, $fact['value'] ?? null), $schemas);

        return [...$fact, 'value' => Arr::valueAt(ComponentNames::rename($renamed, $responses, 'responses'), $segments)];
    }

    /** The value with each object in it spelled as a bundle sends it, or as a draft holds it ({@see LiteralObjects}). */
    public static function spelled(string $target, mixed $value, bool $sent): mixed
    {
        if ($target === self::SECURITY && is_array($value)) {
            $areObjects = array_filter($value, self::isObject(...)) === $value;

            return match (true) {
                ! $areObjects => $value,
                $sent => SecurityFact::asObjects(self::requirements($value)),
                default => self::requirements($value),
            };
        }

        $segments = self::segments($target);
        [$in, $within] = match ($segments[0]) {
            'parameters' => [LiteralObjects::HOLDER, array_slice($segments, 2)],
            'responses' => [LiteralObjects::RESPONSE, array_slice($segments, 2)],
            'requestBody' => [LiteralObjects::RESPONSE, array_slice($segments, 1)],
            default => [null, []],
        };
        if ($in === null || ! self::isObject($value) && ! is_array($value)) {
            return $value;
        }

        $spell = $sent ? LiteralObjects::sent(...) : LiteralObjects::held(...);
        if ($within === []) {
            $node = $spell((array) $value, $in);

            return $sent && self::isObject($value) ? (object) $node : $node;
        }

        // It is spelled by where it is, so it goes there first.
        return Pointer::readGraph((object) $spell(self::nested($within, $value), $in), $within);
    }

    /**
     * @param  list<string>  $segments
     * @return ($segments is non-empty-list ? array<array-key, mixed> : mixed)
     */
    private static function nested(array $segments, mixed $value): mixed
    {
        foreach (array_reverse($segments) as $segment) {
            $value = [$segment => $value];
        }

        return $value;
    }

    /**
     * What it writes, or null where it has no place or a value that cannot go there.
     *
     * @return (Closure(OperationDraft): mixed)|null
     */
    private function write(): ?Closure
    {
        $segments = self::segments($this->target);
        [$member, $key] = [...$segments, null, null];
        $value = $this->value;

        return match (true) {
            $member === null || $member === '' => null,
            $key === null && $this->isNote => $member === 'description' && is_string($value) ? fn (OperationDraft $on) => $on->declareDescriptionNote($value, $this->by) : null,
            $key === null => $this->member('operation', $member, static fn (OperationDraft $on): OperationDraft => $on),
            $member === 'parameters' => $this->parameter($key, array_slice($segments, 2)),
            $member === 'responses' => $this->response($key, array_slice($segments, 2)),
            $member === 'requestBody' => $this->requestExample(array_slice($segments, 1)),
            default => null,
        };
    }

    /**
     * Whether a member that a draft reads as one type is of it. A draft takes any other member as it is, and
     * the finished document is checked.
     *
     * @param  'operation'|'parameter'|'response'|'schema'  $of
     * @param  Closure(OperationDraft): (OperationDraft|ParameterDraft|ResponseDraft|SchemaDraft)  $draft
     * @return (Closure(OperationDraft): mixed)|null
     */
    private function member(string $of, string $member, Closure $draft): ?Closure
    {
        $isRead = $this->value === null || match (self::READ_AS[$of][$member] ?? null) {
            'text' => is_string($this->value),
            'flag' => is_bool($this->value),
            'object' => self::isObject($this->value),
            'names' => is_array($this->value) && array_is_list($this->value) && array_filter($this->value, is_string(...)) === $this->value,
            'objects' => is_array($this->value) && array_is_list($this->value) && array_filter($this->value, self::isObject(...)) === $this->value,
            null => true,
        };

        return $isRead ? fn (OperationDraft $on) => $draft($on)->set($member, $this->value ?? Remove::value(), $this->by) : null;
    }

    /**
     * @param  list<string>  $within
     * @return (Closure(OperationDraft): mixed)|null
     */
    private function parameter(string $named, array $within): ?Closure
    {
        $in = self::location($named);
        if ($in === null) {
            return null;
        }
        $name = substr($named, strlen($in) + 1);
        $parameter = static fn (OperationDraft $on): ParameterDraft => $on->parameter($in, $name);
        [$member, $key] = [...$within, null, null];

        return match (true) {
            $member === null && $this->value === null => static fn (OperationDraft $on) => $on->removeParameter($in, $name),
            $member === null => $this->isNothing() ? $parameter : null,
            $member === 'schema' => $this->schema(static fn (OperationDraft $on): SchemaDraft => $parameter($on)->schema(), array_slice($within, 1)),
            $member === 'description' && $this->isNote => $this->note($parameter),
            $member === 'examples' && $key !== null => count($within) === 2 && is_array($this->value) ? fn (OperationDraft $on) => $parameter($on)->declareExamples([$key => $this->members()]) : null,
            $member === 'x-docuccino' && $key === 'facts' => count($within) === 3 ? fn (OperationDraft $on) => $parameter($on)->setDocuccinoFact($within[2], $this->value) : null,
            default => $key === null ? $this->member('parameter', $member, $parameter) : null,
        };
    }

    /**
     * @param  list<string>  $within
     * @return (Closure(OperationDraft): mixed)|null
     */
    private function response(string $status, array $within): ?Closure
    {
        if (self::statusOf($status) === null) {
            return null;
        }
        $response = static fn (OperationDraft $on): ResponseDraft => $on->response($status);
        [$member, $key, $part] = [...$within, null, null, null];

        return match (true) {
            $member === null && $this->value === null => static fn (OperationDraft $on) => $on->removeResponse($status),
            $member === null => $this->isNothing() ? $response : null,
            $member === 'content' && $key !== null => match (true) {
                $part === 'schema' => $this->schema(static fn (OperationDraft $on): SchemaDraft => $response($on)->content($key), array_slice($within, 3)),
                $part !== null => null,
                $this->value === null => fn (OperationDraft $on) => $response($on)->retireContent($key, $this->by),
                default => $this->isNothing() ? static fn (OperationDraft $on) => $response($on)->content($key) : null,
            },
            $member === 'x-docuccino' && $key === 'facts' => $this->responseFact($response, (string) $part, array_slice($within, 3)),
            default => $key === null ? $this->member('response', $member, $response) : null,
        };
    }

    /**
     * @param  Closure(OperationDraft): ResponseDraft  $response
     * @param  list<string>  $within
     * @return (Closure(OperationDraft): mixed)|null
     */
    private function responseFact(Closure $response, string $fact, array $within): ?Closure
    {
        $value = $this->value;

        return match ($fact) {
            ResponseDraft::COMPONENT => $within === [] ? $this->componentClaim($response) : null,
            ResponseDraft::STATUS_UNPLACED => $within === [] && is_bool($value) ? static fn (OperationDraft $on) => $response($on)->recordStatusPlacement($value) : null,
            ResponseDraft::SCHEMA_DESCRIPTIONS => count($within) === 1 && is_string($value) ? static fn (OperationDraft $on) => $response($on)->describeReferencedSchema($within[0], $value) : null,
            default => null,
        };
    }

    /**
     * What the error is called, in the members a `response` fact says it in ({@see ErrorName::toArray()}).
     *
     * @param  Closure(OperationDraft): ResponseDraft  $response
     * @return (Closure(OperationDraft): mixed)|null
     */
    private function componentClaim(Closure $response): ?Closure
    {
        $claim = is_array($this->value) ? $this->value : [];
        $name = $claim['component'] ?? null;
        $description = $claim['componentDescription'] ?? null;

        return is_string($name) ? fn (OperationDraft $on) => $response($on)->claimComponentName(
            $name,
            $this->by,
            isStatusDefault: ($claim['componentChosen'] ?? null) === false,
            namesResponse: ($claim['componentCovers'] ?? null) === 'response',
            description: is_string($description) ? $description : null,
        ) : null;
    }

    /**
     * An example of the body, which is written whole and so has no other place inside it.
     *
     * @param  list<string>  $within
     * @return (Closure(OperationDraft): mixed)|null
     */
    private function requestExample(array $within): ?Closure
    {
        [$content, $mediaType, $member, $name] = [...$within, '', '', '', ''];

        return $content !== 'content' ? null : match ([$member, count($within)]) {
            ['example', 3] => fn (OperationDraft $on) => $on->declareRequestBodyExamples($mediaType, [], $this->value),
            ['examples', 4] => is_array($this->value) ? fn (OperationDraft $on) => $on->declareRequestBodyExamples($mediaType, [$name => $this->members()]) : null,
            default => null,
        };
    }

    /**
     * @param  Closure(OperationDraft): SchemaDraft  $schema
     * @param  list<string>  $within
     * @return (Closure(OperationDraft): mixed)|null
     */
    private function schema(Closure $schema, array $within): ?Closure
    {
        [$keyword, $key] = [...$within, null, null];
        if ($keyword === 'properties' && $key !== null) {
            return count($within) === 2 && $this->value === null
                ? static fn (OperationDraft $on) => $schema($on)->removeProperty($key)
                : $this->schema(static fn (OperationDraft $on): SchemaDraft => $schema($on)->property($key), array_slice($within, 2));
        }
        $value = $this->value;

        return match (true) {
            $keyword === null && $value === null => function (OperationDraft $on) use ($schema): void {
                foreach ($schema($on)->guard()->fields() as $field) {
                    $schema($on)->set($field, Remove::value(), $this->by);
                }
            },
            $keyword === null && $this->isWhole => self::isObject($value) ? fn (OperationDraft $on) => $schema($on)->declareShape($this->members(), $this->by) : null,
            $keyword === null => $this->isNothing() ? $schema : null,
            $keyword === 'required' && $key !== null => count($within) === 2 && is_bool($value) ? fn (OperationDraft $on) => $schema($on)->stateMemberRequired($key, $value, $this->by) : null,
            $keyword === 'description' && $this->isNote => $this->note($schema),
            $keyword === 'x-docuccino' && $key === 'mock' => count($within) === 2 && ($value === null || self::isObject($value)) ? fn (OperationDraft $on) => $schema($on)->assignMock($value === null ? null : $this->members()) : null,
            $keyword === 'x-docuccino' && $key === 'facts' => count($within) === 3 ? static fn (OperationDraft $on) => $schema($on)->setDocuccinoFact($within[2], $value) : null,
            default => $key === null ? $this->member('schema', $keyword, $schema) : null,
        };
    }

    /**
     * @param  Closure(OperationDraft): (ParameterDraft|SchemaDraft)  $to
     * @return (Closure(OperationDraft): mixed)|null
     */
    private function note(Closure $to): ?Closure
    {
        $note = $this->value;

        return is_string($note) ? fn (OperationDraft $on) => $to($on)->declareDescriptionNote($note, $this->by, $this->inDescription) : null;
    }

    /** @return array<string, mixed> */
    private function members(): array
    {
        return Arr::stringKeyed((array) $this->value);
    }

    /** `{}`, which says of a node only that it is there. */
    private function isNothing(): bool
    {
        return self::isObject($this->value) && (array) $this->value === [];
    }

    private static function isObject(mixed $value): bool
    {
        return $value instanceof stdClass || (is_array($value) && ($value === [] || ! array_is_list($value)));
    }

    private static function statusOf(string $key): ?string
    {
        return ResponseFactReader::status(ctype_digit($key) ? (int) $key : $key);
    }

    /** @return 'path'|'query'|'header'|'cookie'|null */
    private static function location(string $key): ?string
    {
        $in = explode(':', $key, 2)[0];

        return in_array($in, Parameter::LOCATIONS, true) && str_contains($key, ':') ? $in : null;
    }

    /** @return non-empty-list<string> */
    private static function segments(string $target): array
    {
        $segments = array_map(Pointer::unescape(...), explode('/', $target));

        return array_slice($segments, 1) ?: [''];
    }
}
