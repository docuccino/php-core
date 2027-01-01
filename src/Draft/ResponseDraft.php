<?php

declare(strict_types=1);

namespace Docuccino\Core\Draft;

use Docuccino\Core\Document\NodeExtension;
use Docuccino\Core\Document\ResponseObject;
use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Facts\ErrorName;
use Docuccino\Core\Facts\Fact;
use Docuccino\Core\Facts\FactLog;
use Docuccino\Core\Facts\OpenApiFact;
use Docuccino\Core\Facts\ResponseExamplesFact;
use Docuccino\Core\Facts\ResponseFact;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Patch\Layer;
use Docuccino\Core\Patch\PatchGuard;
use Docuccino\Core\Patch\PatchResult;
use Docuccino\Core\Support\Hydrate;
use LogicException;

/**
 * A mutable OAS response builder, keyed in its parent operation by status. Description and `$ref`
 * are guarded; content merges by media type, each media type owning one {@see SchemaDraft}.
 * Content under a bodyless status is dropped ({@see BODYLESS_STATUS}).
 */
final class ResponseDraft
{
    /**
     * Statuses RFC 9110 forbids content on: 1xx, 204, 205 and 304, plus the OAS `1XX` range key. Every
     * producer registers response content here, so enforcing it once at the write means none of them
     * can document a body the wire cannot carry — inference folding `response()->json(null, 204)` to a
     * `null` payload, an attribute or an integration naming a bodyless status directly. `$/D` so a
     * trailing newline can't sneak past the anchor.
     */
    private const BODYLESS_STATUS = '/^(1\d\d|1XX|204|205|304)$/D';

    /**
     * The guarded field {@see claimComponentName()} writes to, and the `x-docuccino.facts` member it
     * freezes into so the hoist can read it back off the finished document. Public because it is that
     * wire contract: whoever reads the fact back names it from here rather than spelling it again.
     */
    public const COMPONENT = ResponseObject::COMPONENT;

    /**
     * What a USE of a shared response says about its claim once the response is hoisted: the name it
     * asked for, present only where the component its `$ref` points at is called something else — a
     * collision sent it up the ladder, the name was not a legal one, or the response offered several
     * representations and the claim named none of them. Where the claim landed, the `$ref` already says
     * so and this is absent. {@see COMPONENT} itself never reaches a use: it is the claim the hoist
     * reads, and once the response is shared, which component the use resolves to is the `$ref`'s answer
     * alone.
     */
    public const CLAIMED_COMPONENT = ResponseObject::CLAIMED_COMPONENT;

    /**
     * {@see COMPONENT_DESCRIPTION}'s counterpart on a use of a shared response: the sentence its claimer
     * said the error is, present only where the schema the use resolves to publishes something else —
     * claimers that disagreed leave the schema with no description at all — or where the claim never
     * reached a schema. Where the sentence landed, the schema publishes it and this is absent.
     */
    public const CLAIMED_COMPONENT_DESCRIPTION = 'claimedComponentDescription';

    /**
     * Frozen beside {@see COMPONENT} when the standing claim names the WHOLE response — every
     * representation the status answers with — rather than the one body its claimer built. Public for the
     * same reason: the shared-error hoist reads it back off the finished document.
     */
    public const COMPONENT_NAMES_RESPONSE = 'componentNamesResponse';

    /**
     * Frozen beside {@see COMPONENT} when the claimer also said what the error it named IS — the sentence
     * the shared component publishes as its schema `description`. Public for the same reason: the
     * shared-error hoist reads it back off the finished document.
     *
     * It travels with the NAME and never apart from it. A description is prose about one kind of error,
     * and the only thing that says which kind a body is, is the claim naming it — so a sentence settled
     * anywhere else could end up describing a cause that did not name the component.
     */
    public const COMPONENT_DESCRIPTION = 'componentDescription';

    /**
     * Frozen under `x-docuccino.facts` as `media type → the sentences said about the schema that media
     * type's body references` ({@see describeReferencedSchema()}). It travels on the response, never in
     * the schema: a schema is shared by its content, so a sentence written into it would split one name
     * in two wherever two declarations differ, and would be carried in another route's cached body after
     * the route that wrote it is gone. Settled across the document by {@see ReferencedSchemaDescriptions},
     * which removes it.
     */
    public const SCHEMA_DESCRIPTIONS = 'schemaDescriptions';

    /**
     * Frozen under `x-docuccino.facts` as `media type → the members of that media type's `example` that
     * came from a declared TYPE and nothing else` ({@see setExample()}). Public for the same reason as
     * the two above: the shared-error hoist reads it back off the finished document.
     */
    public const EXAMPLE_PLACEHOLDERS = 'examplePlaceholders';

    /**
     * Frozen under `x-docuccino.facts` when this response's status is a STAND-IN — a key the document
     * cannot do without rather than a number anything read. Public because it is that wire contract:
     * it is what lets a reader, and a build gate, tell a status the code stated from one nothing did
     * ({@see recordStatusPlacement()}).
     */
    public const STATUS_UNPLACED = 'statusUnplaced';

    /** The fields {@see facts()} states. */
    private const array STATED = [self::COMPONENT, '$ref', 'description', 'headers'];

    private PatchGuard $guard;

    private ?FactLog $log = null;

    /** Whether EVERY producer that keyed this response called its status a stand-in; null until one does. */
    private ?bool $statusUnplaced = null;

    /**
     * @var array<string, SchemaDraft>
     */
    private array $content = [];

    /**
     * The detached drafts {@see content()} hands out under a bodyless status, kept only so a media type
     * still maps to one draft per response rather than a fresh one per call.
     *
     * @var array<string, SchemaDraft>
     */
    private array $discarded = [];

    /**
     * Per-media-type example bodies (the OAS media-type `example`, sibling of `schema`). Producers
     * build these from statically-known values only, never fabricated, and they're emitted verbatim
     * — the canonicalizer treats an `example` as opaque, so insertion order is the producer's job.
     *
     * @var array<string, mixed>
     */
    private array $examples = [];

    /**
     * Which members of each {@see $examples} body its producer filled from a declared type rather than
     * read ({@see setExample()}), name-sorted. Kept in lockstep with {@see $examples}, so the set always
     * belongs to the body that won the media type.
     *
     * @var array<string, list<string>>
     */
    private array $examplePlaceholders = [];

    /**
     * The named Example Objects an author declared per media type ({@see declareExamples()}), kept
     * sorted by name so adding one never moves another.
     *
     * @var array<string, array<string, array<string, mixed>>>
     */
    private array $declaredExamples = [];

    /**
     * The named Example Objects a PRODUCER illustrated a media type with ({@see illustrateExamples()}),
     * kept sorted by name for the same reason. Separate from {@see $declaredExamples} because a
     * declaration wins a name they both carry, and separate from {@see $examples} because a set of
     * named illustrations is what OpenAPI spells `examples` rather than `example`.
     *
     * @var array<string, array<string, array<string, mixed>>>
     */
    private array $illustratedExamples = [];

    /**
     * The singular example an author declared per media type. Separate from {@see $examples} because
     * a declaration outranks an illustration: this is someone saying what the body looks like, that is
     * a producer showing what it worked out.
     *
     * @var array<string, mixed>
     */
    private array $declaredExample = [];

    /** What the error that sends the body is called, where that is not {@see claimComponentName()}'s to say. */
    private ?ErrorName $bodyName = null;

    /** @var array<string, Contribution> who named each media type ({@see supersedeMediaRange()}) */
    private array $namedMediaTypes = [];

    private ?string $id = null;

    /** Tracks the winning {@see claimComponentName()} write, so it turns over with the name it belongs to. */
    private bool $componentIsStatusDefault = false;

    /** The other half of that write ({@see COMPONENT_NAMES_RESPONSE}), turning over with it. */
    private bool $componentNamesResponse = false;

    /** The sentence that write carried ({@see COMPONENT_DESCRIPTION}), turning over with it. */
    private ?string $componentDescription = null;

    /**
     * Every sentence said about the schema each media type's body references ({@see SCHEMA_DESCRIPTIONS}).
     * A set, never a guarded field: agreement is decided over the whole document, so this keeps every
     * sentence rather than letting precedence pick one here.
     *
     * @var array<string, array<string, true>>
     */
    private array $schemaDescriptions = [];

    public function __construct(
        public readonly string $status,
    ) {
        $this->guard = new PatchGuard;
    }

    /**
     * One that is part of an operation, and has what is written to it kept.
     *
     * @internal Made by {@see OperationDraft::response()}.
     */
    public static function loggedAt(string $status, ?FactLog $log): self
    {
        $response = new self($status);
        if ($log !== null) {
            $response->log = $log;
            $response->guard = new PatchGuard($log);
        }

        return $response;
    }

    public function setDescription(?string $value, Contribution $by): PatchResult
    {
        return $this->guard->apply('description', $value, $by);
    }

    public function setRef(?string $value, Contribution $by): PatchResult
    {
        return $this->guard->apply('$ref', $value, $by);
    }

    public function set(string $field, mixed $value, Contribution $by): PatchResult
    {
        return $this->guard->apply($field, $value, $by);
    }

    /**
     * Declare the component name this error response is published under when it hoists — for a producer
     * that speaks for ONE kind of error and can name it better than `Error<status>`, which is what a
     * generated client's type ends up called. Guarded like any other field, so two producers naming one
     * response settle by precedence; two different BODIES claiming one name is a contest the hoist
     * settles, not this.
     *
     * A name no component key could carry ({@see ComponentNames::isLegal()}) is read as no declaration
     * at all and answers `NoOp`, the same as `null`. Enforced at the write like {@see BODYLESS_STATUS}
     * above it, so a name a `$ref` cannot point at never reaches the document — whether or not the
     * shared-error hoist, which is the only thing that would have refused it, is switched on.
     *
     * Both flags are statements only the WRITER can make, which is why they travel with the write rather
     * than being computed back off the finished response. `$isStatusDefault`: the name is the one derived
     * from the status, not one anything chose — a reader cannot tell a deliberate
     * `#[ErrorComponent("NotFound")]` on a 404 from the default it happens to spell. `$namesResponse`:
     * the name describes every representation the status answers with, which is what lets the hoist take
     * it to a response stating several ({@see COMPONENT_NAMES_RESPONSE}, and the design doc's
     * "Shared error components" for why a producer can never say it).
     *
     * `$description` is what the named error IS, in a sentence an API consumer reads ({@see
     * COMPONENT_DESCRIPTION}). It belongs to the claim rather than to the body, so it turns over with the
     * name: a producer whose claim is shadowed describes nothing, and no sentence outlives the name it
     * was written about.
     */
    public function claimComponentName(?string $name, Contribution $by, bool $isStatusDefault = false, bool $namesResponse = false, ?string $description = null): PatchResult
    {
        $name = $name !== null && ComponentNames::isLegal($name) ? $name : null;
        $result = PatchResult::NoOp;
        $claim = function () use ($name, $by, &$result): void {
            $result = $this->guard->apply(self::COMPONENT, $name, $by);
        };
        if ($this->log === null || $name === null) {
            $claim();
        } else {
            $said = new ErrorName($name, $isStatusDefault, $namesResponse, $description);
            $this->log->at('x-docuccino', 'facts', self::COMPONENT)->wrote($said->toArray(), $by, $claim);
        }

        if ($result === PatchResult::Accepted) {
            $this->componentIsStatusDefault = $isStatusDefault;
            $this->componentNamesResponse = $namesResponse;
            $this->componentDescription = $description;
        }

        return $result;
    }

    /**
     * What the one body here is called where another shares its status, and so its response takes no name.
     *
     * @internal
     */
    public function bodyName(?ErrorName $name = null): ?ErrorName
    {
        $this->bodyName = $name ?? $this->bodyName;

        return count($this->content) > 1 ? null : $this->bodyName ?? $this->claim();
    }

    /**
     * Answer with either body, this one or `$other`'s, where one error may be sent as both.
     *
     * @internal
     */
    public function orSends(self $other): void
    {
        $name = $this->bodyName();
        foreach ($other->content as $mediaType => $body) {
            $own = $this->content[$mediaType] ?? null;
            if ($own === null) {
                $this->content[$mediaType] = $body;

                continue;
            }

            $joined = JoinedBody::of(null, array_map(static fn (SchemaDraft $sent, ?ErrorName $called): array => [
                'schema' => array_diff_key($sent->freeze()->toArray(), ['x-docuccino' => true]),
                'by' => Contribution::integration(''),
                'name' => $called,
            ], [$own, $body], [$name, $other->bodyName()]));
            $this->content[$mediaType] = new SchemaDraft;
            $this->content[$mediaType]->declareShape($joined->schema, Contribution::integration(''));
            $this->bodyName = null;
            $this->claimComponentName($joined->name?->name, Contribution::config(), $joined->name?->isStatusDefault === true, description: $joined->name?->description);
        }
    }

    private function claim(): ?ErrorName
    {
        $name = $this->componentClaim();

        return $name === null ? null : new ErrorName($name, $this->componentIsStatusDefault, $this->componentNamesResponse, $this->componentDescription);
    }

    /** The component name a producer declared for this response, or null when none did. */
    public function componentClaim(): ?string
    {
        return Hydrate::stringOrNull($this->guard->resolved()[self::COMPONENT] ?? null);
    }

    /** Whether the standing claim is a status default rather than a name something chose. */
    public function componentClaimIsStatusDefault(): bool
    {
        return $this->componentIsStatusDefault;
    }

    /** Whether the standing claim names the whole response ({@see COMPONENT_NAMES_RESPONSE}). */
    public function componentClaimNamesResponse(): bool
    {
        return $this->componentNamesResponse;
    }

    /** What the standing claim says the error it names IS, or null when it said nothing. */
    public function componentClaimDescription(): ?string
    {
        return $this->componentDescription;
    }

    /**
     * Say what the schema this response's `$mediaType` body references IS — the description of a component
     * that is no class, which a producer named and so is the only one able to describe. Every response
     * naming one schema is a statement about the same thing, so the sentences are settled together once the
     * document is whole ({@see SCHEMA_DESCRIPTIONS}): one sentence is published on the schema, two different
     * ones publish neither. An empty sentence says nothing.
     */
    public function describeReferencedSchema(string $mediaType, string $description): void
    {
        if ($description !== '') {
            $this->log?->at('x-docuccino', 'facts', self::SCHEMA_DESCRIPTIONS, $mediaType)->wrote($description);
            $this->schemaDescriptions[$mediaType][$description] = true;
        }
    }

    /**
     * Whether the status this response is keyed at was READ or stood in for — recorded once per producer
     * that reaches the status, and true only where every one of them stood in. A status two producers
     * meet at, one having read it, is a status something read.
     *
     * Not a guarded field, and that is the whole point of the accumulation: precedence keeps the first
     * writer at a tie, so a guarded flag would answer whichever of two equal producers arrived first and
     * make what the document says a function of throw order. An `and` over the set is a function of the
     * set.
     */
    public function recordStatusPlacement(bool $unplaced): void
    {
        $this->log?->at('x-docuccino', 'facts', self::STATUS_UNPLACED)->wrote($unplaced);
        if (! $unplaced) {
            $this->statusUnplaced = false;

            return;
        }

        if ($this->statusUnplaced === null) {
            $this->statusUnplaced = true;
        }
    }

    /** Whether the status is a stand-in ({@see recordStatusPlacement()}); false until something says so. */
    public function statusIsUnplaced(): bool
    {
        return $this->statusUnplaced === true;
    }

    public function content(string $mediaType): SchemaDraft
    {
        // A bodyless status hands back a detached draft: callers write into it as usual, but nothing
        // survives to the frozen response — including its media type, so the response stays id-less
        // exactly as an always-empty `noContent()` 204 did.
        if ($this->isBodyless()) {
            return $this->discarded[$mediaType] ??= new SchemaDraft;
        }

        if (! isset($this->content[$mediaType])) {
            $log = $this->log?->part('content', $mediaType);
            $this->content[$mediaType] = $made = new SchemaDraft($log?->at('schema'));
            $log?->while(fn (): bool => in_array($made, $this->content, true));
        }

        return $this->content[$mediaType];
    }

    /**
     * Take over another response's facts, each at the contribution that wrote it — how
     * {@see OperationDraft::supersedeStatusRange()} hands a retired range's findings to the status that
     * retired it. Every field, body and example arrives as if its original producer had written it here,
     * so this response keeps whatever it already states at a higher layer and inherits the rest with its
     * provenance intact. Content aimed at a bodyless status is dropped at the write like any other
     * ({@see BODYLESS_STATUS}).
     *
     * @internal Core-only; extensions build drafts rather than move them about.
     */
    public function absorb(self $other): void
    {
        foreach ($other->guard->contributions() as $field => $write) {
            if ($field === self::COMPONENT) {
                $this->claimComponentName(Hydrate::stringOrNull($write['value']), $write['by'], $other->componentIsStatusDefault, $other->componentNamesResponse, $other->componentDescription);

                continue;
            }

            $this->guard->apply((string) $field, $write['value'], $write['by']);
        }

        foreach ($other->content as $mediaType => $draft) {
            $this->content((string) $mediaType)->absorb($draft);
        }

        foreach ($other->schemaDescriptions as $mediaType => $sentences) {
            foreach (array_keys($sentences) as $sentence) {
                $this->describeReferencedSchema((string) $mediaType, (string) $sentence);
            }
        }

        foreach ($other->declaredExamples as $mediaType => $named) {
            $this->declareExamples((string) $mediaType, $named);
        }

        foreach ($other->declaredExample as $mediaType => $example) {
            $this->declareExample((string) $mediaType, $example);
        }

        foreach ($other->illustratedExamples as $mediaType => $named) {
            $this->illustrateExamples((string) $mediaType, $named);
        }

        foreach ($other->examples as $mediaType => $example) {
            $this->setExample((string) $mediaType, $example, $other->examplePlaceholders[$mediaType] ?? []);
        }

        $this->recordStatusPlacement($other->statusIsUnplaced());
    }

    /**
     * Everything written here as facts, for {@see OperationDraft::answer()}. The value that stands in each place is
     * stated, and none it stood in the way of, so two things that contest one are answered one after the other.
     *
     * @internal
     *
     * @return list<Fact>
     */
    public function facts(): array
    {
        if (array_diff($this->guard->fields(), self::STATED) !== []) {
            throw new LogicException('A response has a field no fact carries: '.implode(', ', array_diff($this->guard->fields(), self::STATED)));
        }

        $status = $this->status;
        $statusRead = $this->statusUnplaced === null ? null : ! $this->statusUnplaced;
        $facts = [];
        $said = $this->guard->contributionsTogether();
        if ($said === [] && ($statusRead !== null || ! $this->saysWhatIsSent())) {
            $said = [['by' => Contribution::fallback(), 'fields' => []]];
        }
        foreach ($said as ['by' => $by, 'fields' => $fields]) {
            /** @var array<string, mixed>|null $headers */
            $headers = $fields['headers'] ?? null;
            $facts[] = new ResponseFact(
                $status,
                $by,
                description: Hydrate::stringOrNull($fields['description'] ?? null),
                statusRead: $facts === [] ? $statusRead : null,
                component: isset($fields[self::COMPONENT]) ? $this->claim() : null,
                reference: Hydrate::stringOrNull($fields['$ref'] ?? null),
                headers: $headers,
            );
        }

        foreach ($this->content as $mediaType => $body) {
            foreach ($body->thrown() as ['schema' => $schema, 'by' => $by, 'name' => $name]) {
                $facts[] = new ResponseFact($status, $by, component: $name, mediaType: (string) $mediaType, schema: $schema, isThrown: true);
            }
            if ($body->thrown() !== []) {
                continue;
            }

            // One nothing constrains is stated all the same: it is a body of any shape, which is not no body.
            $unsaid = ['by' => $this->namedMediaTypes[$mediaType] ?? Contribution::fallback(), 'schema' => [], 'isWhole' => false];
            $sentences = array_keys($this->schemaDescriptions[$mediaType] ?? []);
            foreach (array_pad($body->statements(), max(1, count($sentences)), $unsaid) as $at => ['by' => $by, 'schema' => $schema, 'isWhole' => $isWhole]) {
                $facts[] = new ResponseFact(
                    $status,
                    $by,
                    mediaType: (string) $mediaType,
                    schema: $schema,
                    isWhole: $isWhole,
                    namesMediaType: isset($this->namedMediaTypes[$mediaType]),
                    typeDescription: isset($sentences[$at]) ? (string) $sentences[$at] : null,
                );
            }
        }

        foreach (array_keys($this->declaredExamples + $this->declaredExample) as $mediaType) {
            $facts[] = new ResponseExamplesFact($status, (string) $mediaType, Contribution::attribute(), self::exampleIn($this->declaredExample, (string) $mediaType), named: $this->declaredExamples[$mediaType] ?? []);
        }
        foreach (array_keys($this->illustratedExamples + $this->examples) as $mediaType) {
            $facts[] = new ResponseExamplesFact($status, (string) $mediaType, Contribution::fallback(), self::exampleIn($this->examples, (string) $mediaType), $this->examplePlaceholders[$mediaType] ?? [], $this->illustratedExamples[$mediaType] ?? []);
        }

        return $facts;
    }

    /**
     * @param  array<string, mixed>  $examples
     * @return array{example?: mixed}
     */
    private static function exampleIn(array $examples, string $mediaType): array
    {
        return array_key_exists($mediaType, $examples) ? ['example' => $examples[$mediaType]] : [];
    }

    /** Whether there is a body or an example here, either of which says there is an answer. */
    private function saysWhatIsSent(): bool
    {
        return [...$this->content, ...$this->declaredExamples, ...$this->declaredExample, ...$this->illustratedExamples, ...$this->examples] !== [];
    }

    /**
     * One response that is any of `$parts` — every one at a single status, each what the server sends on
     * some requests. Fields and claims merge as {@see absorb()} merges them, first part first. A media type
     * only one part sends keeps that part's body; one that several parts send, with bodies this cannot
     * show are one, is published under an empty schema with no example — the representation is known,
     * and which shape it carries is not. A single part is returned as is.
     *
     * @internal Core-only; the error-response finalization is the one caller.
     */
    public static function eitherOf(self $first, self ...$rest): self
    {
        if ($rest === []) {
            return $first;
        }

        $parts = [$first, ...$rest];

        /** @var array<string, int> $carriers */
        $carriers = [];
        foreach ($parts as $part) {
            foreach (array_keys($part->content) as $mediaType) {
                $carriers[(string) $mediaType] = ($carriers[(string) $mediaType] ?? 0) + 1;
            }
        }

        // Media types registered first, in the order the parts carry them, so the merged response's primary
        // media type is the first part's whatever the collisions.
        $either = new self($first->status);
        foreach (array_keys($carriers) as $mediaType) {
            $either->content((string) $mediaType);
        }

        foreach ($parts as $part) {
            $single = clone $part;
            foreach ($carriers as $mediaType => $count) {
                if ($count > 1) {
                    unset(
                        $single->content[$mediaType],
                        $single->examples[$mediaType],
                        $single->examplePlaceholders[$mediaType],
                        $single->declaredExamples[$mediaType],
                        $single->declaredExample[$mediaType],
                        $single->illustratedExamples[$mediaType],
                    );
                }
            }
            $either->absorb($single);
        }

        return $either;
    }

    /**
     * Retract the media RANGE body a named media type supersedes — the response half of the retraction
     * rule stated in full at {@see OperationDraft::supersedeStatusRange()}. The any-media-type range is
     * what a producer documents a stream it could not read under; it also captures
     * {@see primaryMediaType()}, and with it the response's identity and whatever an unnamed example
     * illustrates, so leaving it beside a declared type erases the declaration.
     *
     * Unlike the status range there is nothing to reparent: the range body IS the shape being replaced,
     * and a producer's guess at a stream's bytes says nothing about the type just named.
     *
     * A range covers a concrete type when its type half matches — the any-media-type range covers
     * everything, `text/` + `*` covers `text/csv`.
     */
    public function supersedeMediaRange(string $mediaType, Contribution $by): void
    {
        if (str_contains($mediaType, '*')) {
            return;
        }

        $this->namedMediaTypes[$mediaType] = $by;
        foreach (array_keys($this->content) as $key) {
            if (self::covers((string) $key, $mediaType)) {
                $this->retireContent((string) $key, $by);
            }
        }
    }

    /**
     * Take away the body in one media type, where `$by` outranks everything said of it.
     *
     * @internal Called only by {@see supersedeMediaRange()} and {@see OpenApiFact}.
     */
    public function retireContent(string $mediaType, Contribution $by): void
    {
        if (($this->content[$mediaType] ?? null)?->isSupersededBy($by) === true) {
            $this->log?->at('content', $mediaType)->wrote(null, $by);
            unset($this->content[$mediaType]);
        }
    }

    /**
     * Whether a content key is a media RANGE that covers a concrete media type. Only the two shapes
     * OpenAPI defines are ranges: the any-media-type key, and a type half followed by a wildcard.
     * Anything else — a concrete type, a key carrying parameters — covers nothing but itself, so it is
     * never retired by this.
     */
    private static function covers(string $key, string $mediaType): bool
    {
        if ($key === '*/*') {
            return true;
        }

        if (! str_ends_with($key, '/*')) {
            return false;
        }

        return str_starts_with($mediaType, substr($key, 0, -1));
    }

    /**
     * Whether HTTP forbids this response a body ({@see BODYLESS_STATUS}) — ask before converting a payload,
     * since a component hoisted for content that then gets dropped is left orphaned.
     */
    public function isBodyless(): bool
    {
        return preg_match(self::BODYLESS_STATUS, $this->status) === 1;
    }

    /**
     * Attach an example body to a media type; only emitted if that media type also carries a schema.
     * First writer wins, so extension evaluation order can't change the result.
     *
     * `$placeholders` names the members of that body the producer FILLED from a declared type rather than
     * read from the code — the one fact about an example nothing downstream can work out again, since a
     * filled `"string"` and a returned `"string"` are the same bytes. It travels because the shared-error
     * hoist needs it: two arms of one contract whose bodies differ only where one of them filled in are
     * one illustration, and telling that from two genuinely different bodies is exactly this set.
     * Producers that read every member they publish — a recording, an author's own example — pass none,
     * which is what makes such a body one the hoist may never drop.
     *
     * @param  list<string>  $placeholders
     */
    public function setExample(string $mediaType, mixed $example, array $placeholders = []): void
    {
        $this->log?->keep(new ResponseExamplesFact($this->status, $mediaType, Contribution::fallback(), ['example' => $example], $placeholders));
        // `??=` exactly as it always was, so a first writer of `null` is still no writer at all; the set
        // is recorded only where the body it describes is the one that landed.
        $taken = ! isset($this->examples[$mediaType]);
        $this->examples[$mediaType] ??= $example;

        if ($taken) {
            sort($placeholders, SORT_STRING);
            $this->examplePlaceholders[$mediaType] = $placeholders;
        }
    }

    /**
     * The filled members of the example this media type actually PUBLISHES, or none where what it
     * publishes is a declaration or a named illustration instead ({@see illustration()}, which is the one
     * place that is decided). Read by whoever copies a frozen body into another response, so the set
     * arrives with the body it belongs to rather than being lost at the hop.
     *
     * @return list<string>
     */
    public function examplePlaceholders(string $mediaType): array
    {
        [, $generated] = $this->illustration($mediaType);

        return $this->filled($mediaType, $generated);
    }

    /**
     * The same answer for a caller that has already walked the ladder ({@see freeze()} has), so the two
     * cannot come to different conclusions about one media type and the walk happens once.
     *
     * @return list<string>
     */
    private function filled(string $mediaType, bool $generated): array
    {
        return $generated ? ($this->examplePlaceholders[$mediaType] ?? []) : [];
    }

    /**
     * Attach named Example Objects a producer worked out for a media type — a recording of a scenario a
     * test named, say. First writer of a name wins, the map stays name-sorted, and every one of them
     * steps aside for a declaration of the same name ({@see freeze()}).
     *
     * @param  array<string, array<string, mixed>>  $named
     */
    public function illustrateExamples(string $mediaType, array $named): void
    {
        if ($named === []) {
            return;
        }

        $this->log?->keep(new ResponseExamplesFact($this->status, $mediaType, Contribution::fallback(), named: $named));
        $merged = ($this->illustratedExamples[$mediaType] ?? []) + $named;
        ksort($merged);
        $this->illustratedExamples[$mediaType] = $merged;
    }

    /**
     * Attach the examples an author declared for a media type: a map of named Example Objects, a
     * singular value, or both over several calls. Either outranks whatever {@see setExample()}
     * illustrated the media type with, and OAS makes `example` and `examples` mutually exclusive, so a
     * non-empty map wins over a singular. First declaration of a name wins; the map stays name-sorted.
     *
     * @param  array<string, array<string, mixed>>  $named
     */
    public function declareExamples(string $mediaType, array $named, mixed $singular = null): void
    {
        if ($named !== []) {
            $this->log?->keep(new ResponseExamplesFact($this->status, $mediaType, Contribution::attribute(), named: $named));
            $merged = ($this->declaredExamples[$mediaType] ?? []) + $named;
            ksort($merged);
            $this->declaredExamples[$mediaType] = $merged;
        }

        if ($singular !== null) {
            $this->declareExample($mediaType, $singular);
        }
    }

    /**
     * The singular of {@see declareExamples()}, where null is what the body is and not that there is none.
     *
     * @internal For {@see ResponseExamplesFact}.
     */
    public function declareExample(string $mediaType, mixed $example): void
    {
        $this->log?->keep(new ResponseExamplesFact($this->status, $mediaType, Contribution::attribute(), ['example' => $example]));
        $this->declaredExample[$mediaType] ??= $example;
    }

    /** The first media type registered, or `''` when the response has none. */
    public function primaryMediaType(): string
    {
        return (string) array_key_first($this->content);
    }

    public function hasContent(string $mediaType): bool
    {
        return isset($this->content[$mediaType]);
    }

    /** The provenance producer of the currently-winning contribution for a field, or null if unset. */
    public function producerFor(string $field): ?string
    {
        return $this->guard->producerFor($field);
    }

    /**
     * Whether a contribution outranks everything written here — every guarded field AND every body,
     * down to the nested keywords, since retiring the node moves all of it. The example bags carry no
     * layer of their own, so they simply travel with whatever the bodies decide. Asked before a node is
     * retired ({@see OperationDraft::supersedeStatusRange()}); patching one value is what {@see set()}
     * is for.
     *
     * @internal Core-only; the retraction paths ask this, extensions patch fields.
     */
    public function isSupersededBy(Contribution $by): bool
    {
        if (! $this->guard->outranksAll($by)) {
            return false;
        }

        foreach ($this->content as $draft) {
            if (! $draft->isSupersededBy($by)) {
                return false;
            }
        }

        return true;
    }

    /** The currently-resolved value of a field (Remove sentinels omitted), or null if unset. */
    public function resolvedField(string $field): mixed
    {
        return $this->guard->resolved()[$field] ?? null;
    }

    /**
     * @internal Not part of the frozen extension-author surface — it hands back the (also
     * `@internal`) {@see PatchGuard}. Extensions read winning state via {@see producerFor()} /
     * {@see resolvedField()}.
     */
    public function guard(): PatchGuard
    {
        return $this->guard;
    }

    /**
     * @internal Not part of the frozen extension-author surface — an identity is a function of the
     * assembled document and is stamped on the frozen node, so nothing an extension sees decides one.
     */
    public function assignId(?string $id): self
    {
        $this->id = $id;

        return $this;
    }

    /**
     * What one media type publishes of the four example bags, as OpenAPI spells it — `example` or
     * `examples`, never the two together.
     *
     * A declaration outranks an illustration wherever they meet, and a named declaration outranks a
     * singular one: an author who named their examples meant a map. Where the author's map is what
     * publishes, named illustrations JOIN it — a name a producer was handed at a call site is a name
     * somebody chose — and lose every key the author also spelled. A singular declaration publishes
     * alone: there is no map for an illustration to join, and making one would file the author's own
     * example under a key nobody picked.
     *
     * The second half of the answer is whether what publishes is the {@see setExample()} bag — the one
     * bag whose members may have been filled rather than read — so {@see examplePlaceholders()} and
     * {@see freeze()} both ask this rather than re-deciding the ladder for themselves.
     *
     * @return array{array<string, mixed>, bool}
     */
    private function illustration(string $mediaType): array
    {
        $declared = $this->declaredExamples[$mediaType] ?? [];
        $illustrated = $this->illustratedExamples[$mediaType] ?? [];

        if ($declared !== []) {
            $merged = $declared + $illustrated;
            ksort($merged);

            return [['examples' => $merged], false];
        }

        if (array_key_exists($mediaType, $this->declaredExample)) {
            return [['example' => $this->declaredExample[$mediaType]], false];
        }

        if ($illustrated !== []) {
            return [['examples' => $illustrated], false];
        }

        return array_key_exists($mediaType, $this->examples)
            ? [['example' => $this->examples[$mediaType]], true]
            : [[], false];
    }

    /**
     * Whether the response still has the name of an error, and its headers, where the action also returns a response
     * at the status. The name is of one body, and only the error is sent with headers such as `Retry-After`.
     *
     * @param  array<string, mixed>|null  $headers
     * @return array{bool, array<string, mixed>|null}
     */
    private function besideAnswers(?string $component, ?array $headers): array
    {
        $joined = array_filter(array_map(static fn (SchemaDraft $body): ?JoinedBody => $body->joined(), $this->content));
        $thrown = array_filter($this->content, static fn (SchemaDraft $body): bool => $body->thrown() !== []);
        $by = $this->guard->contributions()['headers']['by'] ?? null;

        $sent = $headers;
        if ($thrown !== [] && ($joined !== [] || count($thrown) < count($this->content)) && $by?->outranks(Contribution::integration('')) === false) {
            $sent = array_map(static fn (mixed $header): mixed => is_array($header) ? array_diff_key($header, ['required' => true]) : $header, $headers ?? []);
        }
        $renamed = array_filter($joined, static fn (JoinedBody $body): bool => ! $body->isOfStatus && (! $body->isThrown || ($body->name !== null && $body->name->name !== $component)));

        return [$renamed === [] && $sent === $headers, $sent];
    }

    /**
     * @internal Not part of the frozen extension-author surface — it hands back the (also
     * `@internal`) {@see ResponseObject} document model. Extensions hand drafts back to the pipeline,
     * which freezes them.
     */
    public function freeze(): ResponseObject
    {
        $resolved = $this->guard->resolved();

        $ref = Hydrate::stringOrNull($resolved['$ref'] ?? null);
        $description = Hydrate::stringOrNull($resolved['description'] ?? null);

        $headers = null;
        if (isset($resolved['headers']) && is_array($resolved['headers'])) {
            /** @var array<string, mixed> $headers */
            $headers = $resolved['headers'];
        }

        $component = Hydrate::stringOrNull($resolved[self::COMPONENT] ?? null);
        [$isNamed, $headers] = $this->besideAnswers($component, $headers);

        unset($resolved['$ref'], $resolved['description'], $resolved['headers'], $resolved[self::COMPONENT]);

        $content = null;
        $placeholders = [];
        if ($this->content !== []) {
            $content = [];
            foreach ($this->content as $mediaType => $schema) {
                [$illustration, $generated] = $this->illustration((string) $mediaType);
                // Every writer has had its turn, so the notes a schema carries go beneath whatever
                // description won ({@see SchemaNotes}), as a request body's do when its operation freezes.
                $body = JoinedBody::named($schema->freeze()->toArray(), $isNamed ? null : $schema->joined()?->name);
                $content[$mediaType] = ['schema' => SchemaNotes::rendered($body)] + $illustration;

                $filled = $this->filled((string) $mediaType, $generated);
                if ($filled !== []) {
                    $placeholders[(string) $mediaType] = $filled;
                }
            }
        }

        ksort($placeholders);

        $facts = $component === null || (! $isNamed && ! $this->componentNamesResponse) ? [] : [self::COMPONENT => $component]
            + ($this->componentNamesResponse ? [self::COMPONENT_NAMES_RESPONSE => true] : [])
            + ($this->componentDescription === null ? [] : [self::COMPONENT_DESCRIPTION => $this->componentDescription]);

        if ($placeholders !== []) {
            $facts += [self::EXAMPLE_PLACEHOLDERS => $placeholders];
        }

        if ($this->statusUnplaced === true) {
            $facts += [self::STATUS_UNPLACED => true];
        }

        $described = [];
        foreach ($this->schemaDescriptions as $mediaType => $sentences) {
            $sentences = array_map('strval', array_keys($sentences));
            sort($sentences, SORT_STRING);
            $described[(string) $mediaType] = $sentences;
        }
        if ($described !== []) {
            ksort($described, SORT_STRING);
            $facts += [self::SCHEMA_DESCRIPTIONS => $described];
        }

        $docuccino = new NodeExtension(
            id: $this->id,
            provenance: $this->guard->provenance(),
            rest: $facts === [] ? [] : ['facts' => $facts],
        );

        return new ResponseObject(
            ref: $ref,
            description: $description,
            headers: $headers,
            content: $content,
            docuccino: $docuccino->isEmpty() ? null : $docuccino,
            rest: $resolved,
        );
    }
}
