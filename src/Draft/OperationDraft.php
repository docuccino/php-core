<?php

declare(strict_types=1);

namespace Docuccino\Core\Draft;

use Closure;
use Docuccino\Core\Contract\Pointer;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Document\NodeExtension;
use Docuccino\Core\Document\Operation;
use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Extensions\Validation\DeepObjectMembers;
use Docuccino\Core\Extensions\Validation\FieldPath;
use Docuccino\Core\Facts\Fact;
use Docuccino\Core\Facts\FactLog;
use Docuccino\Core\Facts\OpenApiFact;
use Docuccino\Core\Facts\OperationFact;
use Docuccino\Core\Facts\ParameterFact;
use Docuccino\Core\Facts\ResponseExamplesFact;
use Docuccino\Core\Facts\ResponseFact;
use Docuccino\Core\Facts\SettledStatusFact;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Patch\Layer;
use Docuccino\Core\Patch\PatchGuard;
use Docuccino\Core\Patch\PatchResult;
use Docuccino\Core\Provenance\OverrodeEntry;
use Docuccino\Core\Provenance\Provenance;
use Docuccino\Core\Provenance\ProvenanceRecord;
use Docuccino\Core\Support\Hydrate;
use Docuccino\Core\Support\ReasonPhrase;

/**
 * The mutable operation builder. Scalar fields go through the guard; parameters merge by
 * `(in, name)` and responses by status, each a nested draft with its own guard — so a targeted
 * patch never wipes inferred siblings. {@see freeze()} produces the immutable {@see Operation},
 * provenance assembled into every node's `x-docuccino`.
 */
final class OperationDraft
{
    /**
     * The OAS range key a redirect is published under when nothing names its code. Public because this
     * is the class that retires it ({@see supersedeStatusRange()}), so whoever else reads the key names
     * it from here rather than spelling it again.
     */
    public const string REDIRECT_RANGE = Operation::REDIRECT_RANGE;

    /**
     * The OAS key a body is published under when the code states its status and nothing can read it
     * (`->setStatusCode($request->integer('code'))`): "any status", which is the truth, rather than a code
     * the endpoint may never send. Only a `default` response recorded as a stand-in
     * ({@see ResponseDraft::statusIsUnplaced()}) is this; one a producer publishes as its own catch-all is
     * not, and nothing here retires it ({@see supersedeUnreadStatus()}).
     */
    public const string UNREAD_STATUS = 'default';

    /**
     * The unread-status stand-in once a declaration has retired it. An unread status can be several codes,
     * so every status declared after the first takes its findings too, not just the first.
     */
    private ?ResponseDraft $retiredUnread = null;

    private readonly PatchGuard $guard;

    /**
     * @var array<string, ParameterDraft>
     */
    private array $parameters = [];

    /**
     * @var array<string, ResponseDraft>
     */
    private array $responses = [];

    /**
     * What was written at each key that is no status, where nothing publishes it, and the log that says who wrote.
     *
     * @var array<array-key, array{ResponseDraft, FactLog}>
     */
    private array $refused = [];

    /**
     * Request-body examples per media type ({@see declareRequestBodyExamples()}). The body itself is
     * one guarded field several producers write whole, so examples are merged into it at {@see freeze()}
     * rather than contesting it — an example adds to a body, it never disagrees with one.
     *
     * @var array<string, array<string, array<string, mixed>>>
     */
    private array $requestExamples = [];

    /** @var array<string, mixed> */
    private array $requestExample = [];

    /**
     * The request body's own `description` ({@see declareRequestBodyDescription()}), merged into the
     * winning body at {@see freeze()} for the reason stated on {@see $requestExamples}.
     */
    private ?string $requestDescription = null;

    private ?string $routeOperationId = null;

    private readonly DescriptionNotes $descriptionNotes;

    /** Null where nobody asked for them, as in every build that writes no bundle. */
    private readonly ?FactLog $facts;

    private ?string $id = null;

    private bool $validatesInput = false;

    /** @param  RepresentationPolicy  $representation  how the document publishes what is stated here */
    public function __construct(
        private readonly RepresentationPolicy $representation = new RepresentationPolicy,
        bool $keepsFacts = false,
    ) {
        $this->facts = $keepsFacts ? new FactLog : null;
        $this->guard = new PatchGuard($this->facts);
        $this->descriptionNotes = new DescriptionNotes;
    }

    /**
     * One that keeps what it is told, for whoever writes the facts of a build down.
     *
     * @internal The shape of a fact is still a draft.
     */
    public static function keepingFacts(RepresentationPolicy $representation = new RepresentationPolicy): self
    {
        return new self($representation, keepsFacts: true);
    }

    public function setOperationId(?string $value, Contribution $by): PatchResult
    {
        return $this->guard->apply('operationId', $value, $by);
    }

    /**
     * Say which id another method of this operation's route keeps, where its own is named after that.
     *
     * @internal Stated as a fact, whose shape is still a draft.
     */
    public function shareRouteOperationId(string $operationId): void
    {
        $this->routeOperationId = $operationId;
    }

    public function setSummary(?string $value, Contribution $by): PatchResult
    {
        return $this->guard->apply('summary', $value, $by);
    }

    public function setDescription(?string $value, Contribution $by): PatchResult
    {
        return $this->guard->apply('description', $value, $by);
    }

    public function setDeprecated(?bool $value, Contribution $by): PatchResult
    {
        return $this->guard->apply('deprecated', $value, $by);
    }

    /**
     * @param  list<string>|null  $tags
     */
    public function setTags(?array $tags, Contribution $by): PatchResult
    {
        return $this->guard->apply('tags', $tags, $by);
    }

    /**
     * @param  list<array<string, mixed>>|null  $security
     */
    public function setSecurity(?array $security, Contribution $by): PatchResult
    {
        return $this->guard->apply('security', $security, $by);
    }

    public function set(string $field, mixed $value, Contribution $by): PatchResult
    {
        return $this->guard->apply($field, $value, $by);
    }

    public function parameter(string $in, string $name): ParameterDraft
    {
        $key = ParameterDraft::keyFor($in, $name);

        if (! isset($this->parameters[$key])) {
            $log = $this->facts?->part('parameters', $key);
            $this->parameters[$key] = $made = new ParameterDraft($in, $name, $log);
            $log?->while(fn (): bool => in_array($made, $this->parameters, true));
        }

        return $this->parameters[$key];
    }

    public function hasParameter(string $in, string $name): bool
    {
        return isset($this->parameters[ParameterDraft::keyFor($in, $name)]);
    }

    public function removeParameter(string $in, string $name): void
    {
        $key = ParameterDraft::keyFor($in, $name);
        unset($this->parameters[$key]);

        // What was stated about it goes too, or a replay of the facts would bring it back. So does what was stated
        // about its members, which had no parameter of their own and would now be given one.
        if ($this->facts === null) {
            return;
        }
        $place = Pointer::of(['parameters', $key]);
        $this->facts->facts = array_values(array_filter($this->facts->facts, function (Fact $fact) use ($in, $name, $key, $place): bool {
            if ($fact instanceof OpenApiFact) {
                return ! $fact->isIn($place);
            }
            if (! $fact instanceof ParameterFact || $fact->in !== $in) {
                return true;
            }

            if ($fact->memberOf !== null && $this->representation->filtersDeepObject()) {
                return $fact->memberOf !== $name && ! self::isInside(FieldPath::toQueryName([$fact->memberOf, $fact->name]), $name);
            }

            $published = $fact->parameterName();
            $stated = ParameterDraft::keyFor($fact->in, $published);

            return $stated !== $key && (isset($this->parameters[$stated]) || $in !== 'query' || ! self::isInside($published, $name));
        }));
    }

    /**
     * Whether a bracketed query name is a member of a parameter published as one object ({@see DeepObjectMembers}).
     *
     * @internal Asked by whoever states facts, which are still a draft.
     */
    public function hasMember(string $name): bool
    {
        return (new DeepObjectMembers($this))->claims($name);
    }

    /**
     * What kind of value a parameter, or one key of an object, is found to be so far. Empty where nothing says.
     *
     * @internal Asked by whoever states facts, which are still a draft.
     *
     * @return array<string, mixed>
     */
    public function shapeFound(string $in, string $name): array
    {
        $schema = match (true) {
            $in === 'query' && $this->hasMember($name) => (new DeepObjectMembers($this))->found($name),
            $this->hasParameter($in, $name) => $this->parameter($in, $name)->schema(),
            default => null,
        };

        return $schema === null ? [] : SchemaKeywords::shapeOf($schema->guard()->resolved());
    }

    /**
     * The schema one key of a query parameter is published with, wherever the document puts it: in one object, or on a
     * parameter of its own. Null where it publishes none.
     *
     * @internal Asked by whoever states facts, which are still a draft.
     */
    public function memberSchema(string $of, string $name): ?SchemaDraft
    {
        $published = $this->representation->filtersDeepObject() ? $of : ParameterFact::memberName($of, $name);
        if (! $this->hasParameter('query', $published)) {
            return null;
        }

        $schema = $this->parameter('query', $published)->schema();
        if ($published !== $of) {
            return $schema;
        }

        return $schema->hasProperty($name) ? $schema->property($name) : null;
    }

    /**
     * How the document publishes what is stated here.
     *
     * @internal Read by the facts: an adapter states what a request may send, whatever the document makes of it.
     */
    public function representation(): RepresentationPolicy
    {
        return $this->representation;
    }

    /** Whether one bracketed query name is under another, `filter[status]` under `filter`. */
    private static function isInside(string $name, string $container): bool
    {
        $under = FieldPath::fromQueryName($container);

        return $under !== null && array_slice(FieldPath::fromQueryName($name) ?? [], 0, count($under)) === $under;
    }

    /**
     * The response at a status, there from now on, and written to in place. It is what an application's own extension
     * uses. One of this product uses {@see answer()}, and {@see responseAt()} to read.
     *
     * At a key that is no status, `4xx` in lower case included, what is written is not published but reported.
     */
    public function response(string $status): ResponseDraft
    {
        if (! self::isStatus($status)) {
            $log = new FactLog;

            return ($this->refused[$status] ??= [ResponseDraft::loggedAt($status, $log), $log])[0];
        }
        if (! isset($this->responses[$status])) {
            $log = $this->facts?->part('responses', $status);
            $this->responses[$status] = $made = ResponseDraft::loggedAt($status, $log);
            $log?->while(fn (): bool => in_array($made, $this->responses, true));
        }

        return $this->responses[$status];
    }

    /**
     * Whether an answer can be published at a key: the one statement of it, which whoever reads facts asks too.
     *
     * @internal
     */
    public static function isStatus(string $key): bool
    {
        return preg_match('/^([1-5](\d\d|XX)|default)$/D', $key) === 1;
    }

    /**
     * A report for each key that is no status and was written at.
     *
     * @internal Asked once the operation is written, by whoever builds it.
     *
     * @return list<Diagnostic>
     */
    public function refusedStatuses(string $routeSignature): array
    {
        $reports = [];
        foreach ($this->refused as $status => [, $log]) {
            $by = null;
            foreach ($log->facts as $fact) {
                // What nobody signed is kept as a fallback, and says nothing of who wrote.
                if ($fact instanceof OpenApiFact && $fact->by->layer !== Layer::Fallback) {
                    $by = $fact->by;
                    break;
                }
            }
            $reports[] = new Diagnostic(
                severity: Severity::Warning,
                code: 'response.status-invalid',
                message: sprintf('%s gives an answer at `%s`, which is no status, so it is left out.', $by === null ? 'Something that did not say what it is' : "`{$by->producer}`", $status),
                source: $by?->source,
                routeSignature: $routeSignature,
                help: 'Give it at a status from `100` to `599`, at a whole class of them, `1XX` to `5XX` in capitals, or at `default`.',
            );
        }

        return $reports;
    }

    public function hasResponse(string $status): bool
    {
        return isset($this->responses[$status]);
    }

    /**
     * What is answered at a status so far, or null where nothing is.
     *
     * @internal For the extensions of this product, as {@see answer()} is.
     */
    public function responseAt(string $status): ?StandingResponse
    {
        return isset($this->responses[$status]) ? new StandingResponse($this->responses[$status]) : null;
    }

    /**
     * State what is answered at a status: `$write` is given an empty response, and each part it writes there is stated
     * at the contribution it gave. What is answered at the status already keeps whatever ranks as high.
     *
     * `$declaredBy` is for an author who named the status. What only stood in for it is settled before anything is
     * written ({@see supersedeStatusRange()}, {@see supersedeUnreadStatus()}).
     *
     * @internal It is stated as facts, whose shape is still a draft.
     *
     * @param  Closure(ResponseDraft): mixed  $write
     */
    public function answer(string $status, Closure $write, ?Contribution $declaredBy = null): void
    {
        if ($declaredBy !== null) {
            // First, or it would be described by the words of the stand-in.
            $this->state(new ResponseFact($status, Contribution::fallback(), description: ReasonPhrase::of($status)));
            $this->supersedeStatusRange($status, $declaredBy);
            $this->supersedeUnreadStatus($status, $declaredBy);
        }

        $response = new ResponseDraft($status);
        $write($response);
        foreach ($response->facts() as $fact) {
            $this->state($fact);
        }
    }

    /**
     * Describe each response that nobody described, since OpenAPI requires a description. One whose description was
     * taken away stays without.
     *
     * @internal
     */
    public function describeResponses(): void
    {
        foreach ($this->responses as $status => $response) {
            if (! $response->guard()->has('description') && $response->resolvedField('$ref') === null) {
                $this->state(new ResponseFact((string) $status, Contribution::fallback(), description: ReasonPhrase::of((string) $status)));
            }
        }
    }

    public function removeResponse(string $status): void
    {
        unset($this->refused[$status]);
        if (! isset($this->responses[$status])) {
            return;
        }
        unset($this->responses[$status]);

        // What was stated about it goes too, or a replay of the facts would bring it back. That a stand-in for it
        // is settled holds whether or not it is still there.
        if ($this->facts === null) {
            return;
        }
        $facts = [];
        foreach ($this->facts->facts as $fact) {
            if ($fact instanceof SettledStatusFact && $fact->status === $status) {
                $facts[] = new SettledStatusFact($fact->standIn, null, $fact->by);
            } elseif (self::answeredBy($fact) !== $status) {
                $facts[] = $fact;
            }
        }
        $this->facts->facts = $facts;
    }

    /** The key of the answer that a fact is about, if it is about one. */
    private static function answeredBy(Fact $fact): ?string
    {
        return match (true) {
            $fact instanceof ResponseFact, $fact instanceof ResponseExamplesFact => $fact->status,
            $fact instanceof OpenApiFact => $fact->status(),
            default => null,
        };
    }

    /**
     * What a declared status can settle: each key of the document that may only be standing in for it.
     *
     * @internal
     *
     * @return list<self::REDIRECT_RANGE|self::UNREAD_STATUS>
     */
    public static function standInsFor(string $status): array
    {
        return [
            ...(preg_match('/^3\d\d$/D', $status) === 1 ? [self::REDIRECT_RANGE] : []),
            ...(self::retiresUnreadStatus($status) ? [self::UNREAD_STATUS] : []),
        ];
    }

    /**
     * The one place a stand-in is retired and what it found handed on, for {@see supersedeStatusRange()} and
     * {@see supersedeUnreadStatus()}, which say when and why. With no status to have it, it only goes.
     *
     * @internal Called only by {@see SettledStatusFact}.
     */
    public function settle(string $standIn, ?string $status, Contribution $by): void
    {
        $isUnread = $standIn === self::UNREAD_STATUS;
        $found = $this->responses[$standIn] ?? null;
        if ($found !== null && $found->isSupersededBy($by) && (! $isUnread || $found->statusIsUnplaced())) {
            unset($this->responses[$standIn]);
        } else {
            $found = null;
        }

        // A range stood for one status, and an unread one for as many as are declared. What it found is copied, as
        // whoever still holds it writes to nothing.
        if ($isUnread && $found !== null) {
            $this->retiredUnread = new ResponseDraft($standIn);
            $this->retiredUnread->absorb($found);
        }
        $found = $isUnread ? $this->retiredUnread : $found;

        if ($found !== null && $status !== null) {
            $declared = $this->response($status);
            if ($isUnread) {
                $declared->recordStatusPlacement(false);
            }
            $declared->absorb($found);
        }
    }

    /**
     * Hand the redirect range's findings to a concrete 3xx a producer has just DECLARED — the one full
     * statement of the retraction rule; the other retraction sites point here.
     *
     * `3XX` stands in for ONE status nobody named: a `RedirectResponse` takes any 3xx and the return
     * site says which only sometimes. Once something above the range's own layer names a member of the
     * class, the unknown is known, and publishing both would tell a consumer that any OTHER 3xx may
     * happen too — which is exactly what the declaration denied. The range cannot be narrowed to "301
     * or 302" instead, because a range is not a member set; an endpoint that really answers with
     * several codes declares each of them, and each declaration lands as its own response.
     *
     * Standing in is all the range was for, so it never OWNED what it collected: its fields, bodies and
     * examples move onto the declared status at the contributions that wrote them
     * ({@see ResponseDraft::absorb()}). The `Location` header is the case that matters — a redirect
     * proves it, and it is a fact about the response rather than about the key it was filed under.
     *
     * Only the redirect class is retired. An error range is the other kind of range: `4XX` carrying a
     * problem body says "any 4xx answers like this", which IS a member set, and declaring 404 denies
     * nothing about 409 — so a declared error code adds a response and retires no range. And only a
     * range `$by` outranks whole is retired ({@see ResponseDraft::isSupersededBy()}): one an author
     * published at overlay or config level is their document rather than ours to edit.
     */
    public function supersedeStatusRange(string $status, Contribution $by): void
    {
        if (in_array(self::REDIRECT_RANGE, self::standInsFor($status), true)) {
            $this->state(new SettledStatusFact(self::REDIRECT_RANGE, $status, $by));
        }
    }

    /**
     * Whether declaring `$status` settles the unread-status stand-in — the one statement of that rule, which
     * every site deciding it (the retirement below, a notice about the stand-in, whether a body is still
     * unnamed) asks. A declared status below 400 is one the code could have been setting; an error code
     * speaks for a failure path, and a range or a non-code key names no status at all.
     */
    public static function retiresUnreadStatus(string $status): bool
    {
        return preg_match('/^[1-3]\d\d$/D', $status) === 1;
    }

    /**
     * Hand the unread-status stand-in's findings to a status a producer has just DECLARED — the same kind of
     * retraction {@see supersedeStatusRange()} makes for the redirect range, for a different unknown: the
     * expression nobody could read may take several codes, so EVERY status {@see retiresUnreadStatus()}
     * accepts takes the findings, and the stand-in goes with the first. The declared status is one the
     * declaration read, so it is recorded as placed before it absorbs anything.
     *
     * A bodyless status takes everything but the body, which it may not carry ({@see ResponseDraft::content()}).
     */
    public function supersedeUnreadStatus(string $status, Contribution $by): void
    {
        if (in_array(self::UNREAD_STATUS, self::standInsFor($status), true)) {
            $this->state(new SettledStatusFact(self::UNREAD_STATUS, $status, $by));
        }
    }

    /**
     * Every parameter this operation has a draft for, as its `in:name` key, byte-sorted for the same
     * reason {@see responseStatuses()} is: what this answers must be a function of the parameters and
     * never of the order the producers wrote them.
     *
     * @return list<string>
     */
    public function parameterKeys(): array
    {
        $keys = array_map(strval(...), array_keys($this->parameters));
        sort($keys, SORT_STRING);

        return $keys;
    }

    /**
     * Every status this operation has a response draft for, byte-sorted so the answer is a function of
     * the statuses rather than of the order the producers registered them.
     *
     * @return list<string>
     */
    public function responseStatuses(): array
    {
        $statuses = array_map(strval(...), array_keys($this->responses));
        sort($statuses, SORT_STRING);

        return $statuses;
    }

    /**
     * Attach examples to a request-body media type: a map of named Example Objects, a singular value,
     * or both over several calls. They are merged into whatever body wins ({@see $requestExamples}); a
     * media type the body doesn't carry is left alone, and a non-empty map wins over a singular because
     * OAS makes the two members mutually exclusive.
     *
     * @param  array<string, array<string, mixed>>  $named
     */
    public function declareRequestBodyExamples(string $mediaType, array $named, mixed $singular = null): void
    {
        $log = $this->facts?->at('requestBody', 'content', $mediaType);
        foreach ($log === null ? [] : $named as $name => $example) {
            $log?->at('examples', (string) $name)->wrote($example);
        }
        if ($singular !== null) {
            $log?->at('example')->wrote($singular);
        }

        if ($named !== []) {
            $merged = ($this->requestExamples[$mediaType] ?? []) + $named;
            ksort($merged);
            $this->requestExamples[$mediaType] = $merged;
        }

        if ($singular !== null) {
            $this->requestExample[$mediaType] ??= $singular;
        }
    }

    /**
     * Set the request body's own `description` ({@see $requestDescription}). The FIRST call stands, so a
     * caller reading declarations most-specific-first gets the most specific one.
     */
    public function declareRequestBodyDescription(string $description): void
    {
        $this->facts?->keep(new OperationFact(Contribution::attribute(), requestDescription: $description));
        $this->requestDescription ??= $description;
    }

    /**
     * Add a sentence beneath whatever description wins, such as a requirement the route enforces, rather
     * than contesting the description itself ({@see DescriptionNotes}).
     */
    public function declareDescriptionNote(string $note, Contribution $by): void
    {
        $this->facts?->at('description')->wrote($note, $by, isNote: true);
        $this->descriptionNotes->declare($note, $by);
    }

    /**
     * Record that the server validates this operation's input against rules, so it can refuse a request
     * with a 422 — whether the rules were documented as a body or as query parameters, or not at all.
     * Written by whoever applied the rules and read by a later phase; it is a fact about the draft, not a
     * field of the document, so nothing freezes it: what it causes is frozen instead.
     */
    public function declareValidatesInput(): void
    {
        $this->validatesInput = true;
    }

    /** Whether anything declared that this operation validates its input ({@see declareValidatesInput()}). */
    public function validatesInput(): bool
    {
        return $this->validatesInput;
    }

    /** The provenance producer of the currently-winning contribution for a field, or null if unset. */
    public function producerFor(string $field): ?string
    {
        return $this->guard->producerFor($field);
    }

    /**
     * Every provenance producer that has written a field — the winner first, then its trail. What a
     * higher layer has since patched still says who built the thing that was patched, so a consumer
     * asking which KIND of producer settled a field is not answered differently by a body that has
     * since picked up an attribute.
     *
     * @return list<string>
     */
    public function producersFor(string $field): array
    {
        return $this->guard->producersFor($field);
    }

    /** The currently-resolved value of a field (Remove sentinels omitted), or null if unset. */
    public function resolvedField(string $field): mixed
    {
        return $this->guard->resolved()[$field] ?? null;
    }

    /**
     * The request body with the declared examples folded into the media types it already carries. A
     * body shaped like nothing this recognises comes back untouched — an example is never worth
     * rewriting a contract for.
     */
    private function withRequestExamples(mixed $body): mixed
    {
        if (($this->requestExamples === [] && $this->requestExample === []) || ! is_array($body)) {
            return $body;
        }

        $content = $body['content'] ?? null;
        if (! is_array($content)) {
            return $body;
        }

        $updated = [];
        foreach ($content as $mediaType => $media) {
            $key = (string) $mediaType;
            $named = $this->requestExamples[$key] ?? [];

            if (is_array($media) && $named !== []) {
                unset($media['example']);
                $media['examples'] = $named;
            } elseif (is_array($media) && array_key_exists($key, $this->requestExample)) {
                $media['example'] = $this->requestExample[$key];
            }

            $updated[$mediaType] = $media;
        }

        $body['content'] = $updated;

        return $body;
    }

    /**
     * The request body with a declared `description` on it, untouched where the body is shaped like
     * nothing this recognises. Nothing in the build derives request-body prose, so the declaration wins.
     */
    /**
     * The body with the notes its schemas carry beside their descriptions rendered beneath them
     * ({@see SchemaNotes}): every writer that patches a body has had its turn by the time it freezes.
     */
    private static function withRenderedNotes(mixed $body): mixed
    {
        if (! is_array($body) || ! is_array($body['content'] ?? null)) {
            return $body;
        }

        foreach ($body['content'] as $mediaType => $media) {
            if (is_array($media) && is_array($media['schema'] ?? null)) {
                $media['schema'] = SchemaNotes::rendered($media['schema']);
                $body['content'][$mediaType] = $media;
            }
        }

        return $body;
    }

    /**
     * The trail with each displaced body as it would have published ({@see withRenderedNotes()}): what a
     * producer lost is read back as the document it would have been.
     */
    private static function withRenderedOverrides(Provenance $provenance): Provenance
    {
        $records = [];
        foreach ($provenance->records as $record) {
            $overrode = array_map(
                static fn (OverrodeEntry $entry): OverrodeEntry => $entry->field === 'requestBody'
                    ? new OverrodeEntry($entry->field, self::withRenderedNotes($entry->value), $entry->producer)
                    : $entry,
                $record->overrode,
            );

            $records[] = new ProvenanceRecord($record->producer, $record->layer, $record->fields, $record->source, $record->confidence, $overrode);
        }

        return new Provenance($records);
    }

    private function withRequestDescription(mixed $body): mixed
    {
        if ($this->requestDescription === null || ! is_array($body)) {
            return $body;
        }

        $body['description'] = $this->requestDescription;

        return $body;
    }

    /**
     * Write a fact here, and record it where facts are kept. An extension that states a fact never applies it
     * itself, so what was recorded and what was written cannot differ.
     *
     * @internal The shape of a fact is still a draft.
     */
    public function state(Fact $fact): void
    {
        // A name no request can carry is in no `parameter` a bundle may have, so what it writes is kept instead. What is
        // at no status is not kept at all.
        if ($this->facts === null || ($fact instanceof ParameterFact && ! $fact->canBeSent()) || ! self::isStatus(self::answeredBy($fact) ?? self::UNREAD_STATUS)) {
            $fact->applyTo($this);

            return;
        }

        $this->facts->keep($fact, fn () => $fact->applyTo($this));
    }

    /**
     * The facts stated so far, in the order they were stated: at equal rank the first one wins, so a replay
     * onto an empty draft owes the same order. Null where none are kept, which is not the same as none stated.
     *
     * @internal The shape of a fact is still a draft.
     *
     * @return list<Fact>|null
     */
    public function facts(): ?array
    {
        return $this->facts?->facts;
    }

    /**
     * The same as data, which is how a fragment and a bundle carry them.
     *
     * @internal The shape of a fact is still a draft.
     *
     * @return list<array<string, mixed>>|null
     */
    public function factData(): ?array
    {
        return $this->facts === null ? null : array_map(static fn (Fact $fact): array => $fact->toArray(), $this->facts->facts);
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
     * @internal Not part of the frozen extension-author surface — it hands back the (also
     * `@internal`) {@see Operation} document model. Extensions hand drafts back to the pipeline,
     * which freezes them.
     */
    public function freeze(): Operation
    {
        $resolved = $this->guard->resolved();

        $operationId = Hydrate::stringOrNull($resolved['operationId'] ?? null);
        $summary = Hydrate::stringOrNull($resolved['summary'] ?? null);
        $description = Hydrate::stringOrNull($resolved['description'] ?? null);
        $deprecated = Hydrate::boolOrNull($resolved['deprecated'] ?? null);
        $tags = Hydrate::stringList($resolved['tags'] ?? null);
        $security = Hydrate::listOfMaps($resolved['security'] ?? null);

        unset(
            $resolved['operationId'], $resolved['summary'], $resolved['description'],
            $resolved['deprecated'], $resolved['tags'], $resolved['security'],
        );

        if (isset($resolved['requestBody'])) {
            $resolved['requestBody'] = self::withRenderedNotes($resolved['requestBody']);
            $resolved['requestBody'] = $this->withRequestExamples($resolved['requestBody']);
            $resolved['requestBody'] = $this->withRequestDescription($resolved['requestBody']);
        }

        $parameters = [];
        foreach ($this->parameters as $draft) {
            $parameters[] = $draft->freeze();
        }

        $responses = [];
        foreach ($this->responses as $status => $draft) {
            $responses[$status] = $draft->freeze();
        }

        $description = $this->descriptionNotes->joinedTo($description);

        $docuccino = new NodeExtension(
            id: $this->id,
            provenance: self::withRenderedOverrides($this->guard->provenance($this->descriptionNotes->provenance())),
            rest: $this->routeOperationId === null ? [] : ['facts' => ['routeOperationId' => $this->routeOperationId]],
        );

        return new Operation(
            operationId: $operationId,
            summary: $summary,
            description: $description,
            tags: $tags,
            deprecated: $deprecated,
            parameters: $parameters,
            responses: $responses,
            security: $security,
            docuccino: $docuccino->isEmpty() ? null : $docuccino,
            rest: $resolved,
        );
    }
}
