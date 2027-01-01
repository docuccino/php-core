<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Contract\Pointer;
use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Draft\ResponseDraft;
use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Extensions\Schema\EnumDecoration;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Support\Arr;
use stdClass;

/**
 * Something of what an operation answers with at one status: the `response` and `error` facts of
 * docs/design/multi-language.md §4. An error is stated as the application sends it, once its own exception
 * handling is through with it. A part left null is not stated, so several facts can each supply some.
 *
 * @internal
 */
final readonly class ResponseFact implements TypedFact
{
    public const string KIND = 'response';

    /** What {@see KIND} is called where the status says the request failed. The two are read alike. */
    public const string ERROR = 'error';

    /** What refers to a shared response, before its key. */
    public const string SHARED = '#/components/responses/';

    private const string HEADER = 'header:';

    /**
     * @param  bool|null  $statusRead  whether the status was read, or stands in for one nobody could; null says neither
     * @param  ErrorName|null  $component  what the error is called where its body is shared
     * @param  string|null  $reference  the shared response this is, as a `$ref` spells it. It states no body beside it
     * @param  array<string, mixed>|null  $headers  all those sent, by name: they replace a lower layer's together
     * @param  string|null  $mediaType  what the body is sent as, and null where the fact is of none
     * @param  array<string, mixed>|null  $schema  the body, stated wherever `$mediaType` is; `[]` may be anything
     * @param  bool  $isWhole  whether that is the whole shape, not something to add to a lower layer's
     * @param  bool  $namesMediaType  whether a lower layer's range, such as `*`+`/*`, only stood in for `$mediaType`
     * @param  string|null  $typeDescription  what the type the body names is, where it is no class that could say
     * @param  bool  $isThrown  whether an error sends the body, which `$component` is then the name of
     */
    public function __construct(
        public string $status,
        public Contribution $by,
        public ?string $description = null,
        public ?bool $statusRead = null,
        public ?ErrorName $component = null,
        public ?string $reference = null,
        public ?array $headers = null,
        public ?string $mediaType = null,
        public ?array $schema = null,
        public bool $isWhole = false,
        public bool $namesMediaType = false,
        public ?string $typeDescription = null,
        public bool $isThrown = false,
    ) {}

    /** @return list<string> the key of the shared response it is */
    public function sharedResponses(): array
    {
        return $this->reference === null ? [] : [substr($this->reference, strlen(self::SHARED))];
    }

    public function schemas(): array
    {
        $schemas = $this->schema === null ? [] : ['' => $this->schema];
        foreach ($this->headers ?? [] as $name => $header) {
            // A header that names its `schema` keeps it there. Otherwise the header is the schema.
            $header = is_array($header) ? $header : [];
            $schemas[self::HEADER.$name] = Arr::stringKeyed(is_array($header['schema'] ?? null) ? $header['schema'] : $header);
        }

        return $schemas;
    }

    public function withSchemas(array $schemas): static
    {
        $headers = $this->headers;
        foreach ($headers ?? [] as $name => $header) {
            if (isset($schemas[self::HEADER.$name])) {
                $headers[$name] = [...array_diff_key((array) $header, ['content' => true]), 'schema' => $schemas[self::HEADER.$name]];
            }
        }

        return new self(
            $this->status, $this->by, $this->description, $this->statusRead, $this->component, $this->reference, $headers,
            $this->mediaType, $schemas[''] ?? $this->schema, $this->isWhole, $this->namesMediaType, $this->typeDescription, $this->isThrown,
        );
    }

    public function applyTo(OperationDraft $operation): void
    {
        // A closed list comes with its names or has none, and the document says only how they are spelled.
        $naming = $operation->representation()->enumNaming;
        $headers = $this->headers;
        foreach ($headers ?? [] as $name => $header) {
            if (is_array($header) && is_array($header['schema'] ?? null)) {
                $headers[$name] = [...$header, 'schema' => EnumDecoration::named(Arr::stringKeyed($header['schema']), $naming, derive: false)];
            }
        }

        $response = $operation->response($this->status);
        if ($this->statusRead !== null) {
            $response->recordStatusPlacement(! $this->statusRead);
        }
        $response->setRef($this->reference, $this->by);
        if ($this->component !== null && ! $this->isThrown) {
            $response->claimComponentName($this->component->name, $this->by, $this->component->isStatusDefault, $this->component->namesResponse, $this->component->description);
        }
        $response->setDescription($this->description, $this->by);
        $response->set('headers', $headers, $this->by);

        if ($this->mediaType !== null) {
            $this->applyBody($response, $this->mediaType, EnumDecoration::named($this->schema ?? [], $naming, derive: false));
        }
    }

    /** @param  array<string, mixed>  $schema */
    private function applyBody(ResponseDraft $response, string $mediaType, array $schema): void
    {
        if ($this->namesMediaType) {
            $response->supersedeMediaRange($mediaType, $this->by);
        }
        if ($this->typeDescription !== null) {
            $response->describeReferencedSchema($mediaType, $this->typeDescription);
        }

        // Asked for even where the schema is empty: a body of any shape is not no body.
        $content = $response->content($mediaType);
        if ($this->isThrown) {
            $content->throwing($schema, $this->by, $this->component);

            return;
        }
        if ($schema === []) {
            $content->answered();
        }
        if ($this->isWhole) {
            $content->declareShape($schema, $this->by);

            return;
        }
        foreach ($schema as $keyword => $value) {
            $content->set((string) $keyword, $value, $this->by);
        }
    }

    /**
     * A fact as data with the types its headers name and the shared response it is renamed, whatever kind of fact it is.
     *
     * @param  array<string, mixed>  $fact
     * @param  array<string, string>  $schemas  as {@see ComponentNames::rename()} takes them, and the others alike
     * @param  array<string, string>  $responses
     * @return array<string, mixed>
     */
    public static function renamedIn(array $fact, array $schemas, array $responses): array
    {
        if ($schemas !== [] && is_array($fact['headers'] ?? null)) {
            $fact['headers'] = array_map(static fn (mixed $header): mixed => is_array($header) ? self::renamedHeader(Arr::stringKeyed($header), $schemas) : $header, $fact['headers']);
        }

        $shared = $fact['sharedResponse'] ?? null;
        $renamed = is_string($shared) ? $responses[Pointer::escape($shared)] ?? null : null;

        return $renamed === null ? $fact : [...$fact, 'sharedResponse' => Pointer::unescape($renamed)];
    }

    /**
     * @param  array<string, mixed>  $header
     * @param  array<string, string>  $renames
     * @return array<string, mixed>
     */
    private static function renamedHeader(array $header, array $renames): array
    {
        $literal = $header['openapi'] ?? null;
        if (! is_array($literal) && ! $literal instanceof stdClass) {
            return FactType::renamedIn($header, $renames);
        }

        $held = LiteralObjects::held(Arr::stringKeyed((array) $literal), LiteralObjects::HOLDER);

        return [...$header, 'openapi' => (object) LiteralObjects::sent(ComponentNames::rename($held, $renames), LiteralObjects::HOLDER)];
    }

    public function toArray(): array
    {
        return [
            ...FactReader::envelope(preg_match('/^[45]/', $this->status) === 1 ? self::ERROR : self::KIND, 'response:'.$this->status, $this->by),
            'status' => ctype_digit($this->status) ? (int) $this->status : $this->status,
            ...($this->statusRead === null ? [] : ['statusRead' => $this->statusRead]),
            ...($this->reference === null ? [] : ['sharedResponse' => str_starts_with($this->reference, self::SHARED) ? Pointer::unescape(substr($this->reference, strlen(self::SHARED))) : $this->reference]),
            ...($this->component?->toArray() ?? []),
            ...($this->description === null ? [] : ['description' => $this->description]),
            ...($this->headers === null ? [] : ['headers' => self::headersAsData($this->headers)]),
            ...($this->mediaType === null ? [] : ['mediaType' => $this->mediaType, ...FactType::toArray($this->schema ?? [])]),
            ...($this->isWhole ? ['isWhole' => true] : []),
            ...($this->isThrown ? ['isThrown' => true] : []),
            ...($this->namesMediaType ? ['namesMediaType' => true] : []),
            ...($this->typeDescription === null ? [] : ['typeDescription' => $this->typeDescription]),
        ];
    }

    /**
     * @param  array<string, mixed>  $headers
     * @return list<array<string, mixed>>
     */
    private static function headersAsData(array $headers): array
    {
        $data = [];
        foreach ($headers as $name => $header) {
            $header = is_array($header) ? $header : [];
            $schema = is_array($header['schema'] ?? null) ? $header['schema'] : null;
            $data[] = ['name' => (string) $name] + ($schema === null || array_diff_key($header, ['schema' => true, 'description' => true, 'required' => true, 'example' => true]) !== []
                ? ['openapi' => (object) LiteralObjects::sent($header, LiteralObjects::HOLDER)]
                : [
                    ...FactType::toArray(Arr::stringKeyed($schema)),
                    ...(is_bool($header['required'] ?? null) ? ['presence' => $header['required'] ? 'required' : 'optional'] : []),
                    ...array_intersect_key($header, ['description' => true, 'example' => true]),
                ]);
        }

        return $data;
    }
}
