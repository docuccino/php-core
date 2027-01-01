<?php

declare(strict_types=1);

namespace Docuccino\Core\Diff;

use Docuccino\Core\Document\Content\Page;
use Docuccino\Core\Document\NodeIdentity;
use Docuccino\Core\Document\Operation;
use Docuccino\Core\Document\Parameter;
use Docuccino\Core\Document\PathItem;
use Docuccino\Core\Document\ResponseObject;
use Docuccino\Core\Document\UirDocument;
use Docuccino\Core\Support\Arr;
use Docuccino\Core\Support\Hydrate;
use Docuccino\Core\Support\Json;

/**
 * The semantic diff engine: compares two {@see UirDocument}s by their stable `x-docuccino.id`s,
 * so a path-parameter rename (same op id) reads as no change while a URI change reads as
 * remove + add. Walks operations — under `paths` and under `webhooks`, which are one contract and are
 * diffed by one machinery, at a fixed method or a custom one ({@see PathOperations}) — their
 * parameters/responses/request bodies, named component schemas, security schemes and content pages,
 * delegating field-level schema comparison to {@see SchemaComparator}, and flags each {@see Change}
 * breaking or not. Each names its subject ({@see ChangeSubject}) off the side its path is read from.
 *
 * Responses, parameters, request bodies, path items and SCHEMAS are read through {@see ComponentRefs} on
 * both sides, so where one lives — inline or hoisted into `components` — is not itself a change, while a
 * shared one's content is compared under every operation that `$ref`s it. A schema is the one of those
 * that may reach itself, so the resolution beneath it is bounded rather than exhaustive and
 * {@see SchemaComparator} owns how. An operation's parameters are its own plus the ones its path item
 * declares for every operation under it, minus any the operation restates for the same `in` + `name`.
 * Each of those reads is paid for once per use, against a {@see ReferenceBudget} per document.
 *
 * Breaking: a removed operation/parameter/response/status, a parameter becoming required, an
 * added required parameter, a security scheme a requirement still names changing or going away,
 * plus the schema-level rules SchemaComparator owns. Additions, prose edits and deprecations
 * aren't — and since only modelled fields and schema structure are compared, a provenance-only
 * delta yields an empty changeset. That includes a component only provenance reaches, which each side
 * drops before anything is compared ({@see PublishedSide}). A component nothing reaches is the one
 * place a rule is stood down; {@see diffComponentSchemas()} owns why.
 *
 * Identities carry an algorithm version (`op:v1:…`); documents minted by different algo versions
 * can't be paired safely, so the differ throws {@see IncomparableDocumentsException} rather than
 * mis-report.
 *
 * Identity pairing needs identities on BOTH sides. An artifact exported with ids dropped, or a spec from
 * another tool, has none, so the differ falls back to method + path on both sides and reports which it
 * used ({@see Pairing}) — see {@see pairing()} for why the one-sided case can't be paired by id at all.
 * Every node's id is read through {@see NodeIdentity}, which knows both forms an artifact can carry, and
 * keyed through {@see IdentityKeys}, which owns what happens when two nodes claim one key.
 *
 * @phpstan-type OperationEntry array{label: string, op: Operation, shared: list<Parameter>, subject: ChangeSubject, received: bool, within: array<string, true>}
 */
final class DocumentDiffer
{
    /** Security-scheme members that say something ABOUT the scheme rather than how to satisfy it. */
    private const array SCHEME_PROSE = ['summary', 'description', 'deprecated'];

    public function __construct(
        private readonly SchemaComparator $schemas = new SchemaComparator,
    ) {}

    public function diff(UirDocument $old, UirDocument $new): Changeset
    {
        [$old, $new] = CommonDialect::of(PublishedSide::of($old), PublishedSide::of($new));

        $oldRefs = ComponentRefs::of($old);
        $newRefs = ComponentRefs::of($new);

        $pairing = $this->pairing($old, $new, $oldRefs, $newRefs);

        /** @var list<Change> $changes */
        $changes = [];

        /** @var array<string, true> $unreferenced */
        $unreferenced = [];

        $this->diffOperations($old, $new, $oldRefs, $newRefs, $changes, $pairing);
        $this->diffComponentSchemas($old, $new, $oldRefs, $newRefs, $changes, $unreferenced, $pairing);
        $this->diffSecuritySchemes($old, $new, $oldRefs, $newRefs, $changes, $unreferenced);
        $this->diffPages($old, $new, $changes);

        usort($changes, static fn (Change $a, Change $b): int => $a->sortKey() <=> $b->sortKey());
        ksort($unreferenced);

        $disjoint = $pairing === Pairing::Identity ? IdentityOverlap::disjointKinds($old, $new) : [];

        return new Changeset($changes, $pairing, $disjoint, array_keys($unreferenced));
    }

    /**
     * One side carrying identities and the other not is the shape an artifact exported with `--drop-ids`
     * makes (and every artifact written before ids were kept by default). Pairing it against a freshly
     * built document by id would put the two sides in disjoint key spaces, reporting every operation
     * removed AND re-added. Falling back to method + path on both sides is what every other OpenAPI
     * differ does: weaker (a rename reads as remove + add) but never phantom.
     */
    private function pairing(UirDocument $old, UirDocument $new, ComponentRefs $oldRefs, ComponentRefs $newRefs): Pairing
    {
        $oldAlgo = $this->firstAlgoVersion($old, $oldRefs);
        $newAlgo = $this->firstAlgoVersion($new, $newRefs);

        if ($oldAlgo === null || $newAlgo === null) {
            return Pairing::Structural;
        }

        if ($oldAlgo !== $newAlgo) {
            throw IncomparableDocumentsException::algoMismatch($oldAlgo, $newAlgo);
        }

        return Pairing::Identity;
    }

    private function firstAlgoVersion(UirDocument $document, ComponentRefs $refs): ?string
    {
        foreach ($this->operations($document, $refs) as [$op]) {
            $algo = self::algoVersionOf(self::operationId($op));
            if ($algo !== null) {
                return $algo;
            }
        }

        $components = $document->components;
        if ($components !== null) {
            foreach ($components->schemaValues() as $schema) {
                // A boolean schema carries no `x-docuccino`, so it names no algorithm version.
                $algo = is_array($schema) ? self::algoVersionOf(self::schemaId($schema)) : null;
                if ($algo !== null) {
                    return $algo;
                }
            }
        }

        return null;
    }

    /**
     * A path item whose `$ref` reached no path item states no operations, so nothing under that path can be
     * compared — on EITHER side, since the operations the other side spells out have nothing to pair
     * against. Naming each one removed would claim knowledge the differ hasn't got, and reporting nothing
     * would claim the opposite. So the path drops out of the comparison and the changeset says so once,
     * with {@see unresolvedBreaks()} deciding what the unknown costs — except where both sides carry the
     * same pointer for the same reason, which is a document that did not change here and is reported as
     * unchanged for the same reason an unresolved response or parameter `$ref` is.
     *
     * @param  list<Change>  $changes
     */
    private function diffOperations(UirDocument $old, UirDocument $new, ComponentRefs $oldRefs, ComponentRefs $newRefs, array &$changes, Pairing $pairing): void
    {
        $oldUnresolved = $this->unresolvedPathItems($old, $oldRefs);
        $newUnresolved = $this->unresolvedPathItems($new, $newRefs);

        foreach (Arr::sortedUnion(array_keys($oldUnresolved), array_keys($newUnresolved)) as $path) {
            [$oldRef, $oldSubject] = $oldUnresolved[$path] ?? [null, null];
            [$newRef, $newSubject] = $newUnresolved[$path] ?? [null, null];
            $subject = $newSubject ?? $oldSubject;

            if (! UnresolvedRef::same($oldRef, $newRef)) {
                $changes[] = new Change(ChangeKind::Changed, ChangeTarget::Operation, 'pathItem:'.$path, $path, self::unresolvedBreaks($oldRef, $newRef), 'pathItem.unresolved-ref', [new FieldChange('$ref', $oldRef?->ref, $newRef?->ref)], $subject);
            }
        }

        $skip = $oldUnresolved + $newUnresolved;

        [$oldOps, $newOps] = IdentityKeys::pair(
            $this->operationEntries($old, $oldRefs, $pairing, $skip),
            $this->operationEntries($new, $newRefs, $pairing, $skip),
        );

        foreach (Arr::sortedUnion(array_keys($oldOps), array_keys($newOps)) as $key) {
            $inOld = array_key_exists($key, $oldOps);
            $inNew = array_key_exists($key, $newOps);

            if (! $inNew) {
                $changes[] = new Change(ChangeKind::Removed, ChangeTarget::Operation, $key, $oldOps[$key]['label'], true, 'operation.removed', subject: $oldOps[$key]['subject']);
            } elseif (! $inOld) {
                $changes[] = new Change(ChangeKind::Added, ChangeTarget::Operation, $key, $newOps[$key]['label'], false, 'operation.added', subject: $newOps[$key]['subject']);
            } else {
                $this->diffOperationPair($key, $oldOps[$key], $newOps[$key], $oldRefs, $newRefs, $changes, $pairing);
            }
        }
    }

    /**
     * @param  OperationEntry  $old
     * @param  OperationEntry  $new
     * @param  list<Change>  $changes
     */
    private function diffOperationPair(string $id, array $old, array $new, ComponentRefs $oldRefs, ComponentRefs $newRefs, array &$changes, Pairing $pairing): void
    {
        $path = $new['label'];
        $subject = $new['subject'];
        $oldOp = $old['op'];
        $newOp = $new['op'];

        $this->scalarChange($changes, ChangeTarget::Operation, $id, $path, $subject, 'operation.operationId-changed', 'operationId', $oldOp->operationId, $newOp->operationId);
        $this->scalarChange($changes, ChangeTarget::Operation, $id, $path, $subject, 'operation.summary-changed', 'summary', $oldOp->summary, $newOp->summary);
        $this->scalarChange($changes, ChangeTarget::Operation, $id, $path, $subject, 'operation.description-changed', 'description', $oldOp->description, $newOp->description);
        $this->scalarChange($changes, ChangeTarget::Operation, $id, $path, $subject, 'operation.deprecated-changed', 'deprecated', $oldOp->deprecated, $newOp->deprecated);

        if ($oldOp->tags !== $newOp->tags) {
            $changes[] = new Change(ChangeKind::Changed, ChangeTarget::Operation, $id, $path, false, 'operation.tags-changed', [new FieldChange('tags', $oldOp->tags, $newOp->tags)], $subject);
        }

        $this->diffSecurity($id, $path, $subject, $oldOp, $newOp, $changes);
        $this->diffParameters($id, $path, $subject, $old, $new, $oldRefs, $newRefs, $changes, $pairing);
        $this->diffResponses($id, $path, $subject, $oldOp, $newOp, $new['received'], $oldRefs, $newRefs, $changes);
        $this->diffRequestBody($id, $path, $subject, $oldOp, $newOp, $new['received'], $oldRefs, $newRefs, $changes);
        $this->diffCallbacks($id, $path, $subject, $old, $new, $oldRefs, $newRefs, $changes, $pairing);
    }

    /**
     * The calls an operation makes the API make, each compared as the webhook it is. Only what both sides can
     * be read at is: a pointer to nothing is said once, as a path item's is.
     *
     * @param  OperationEntry  $old
     * @param  OperationEntry  $new
     * @param  list<Change>  $changes
     */
    private function diffCallbacks(string $opId, string $path, ChangeSubject $subject, array $old, array $new, ComponentRefs $oldRefs, ComponentRefs $newRefs, array &$changes, Pairing $pairing): void
    {
        if (! isset($old['op']->rest['callbacks']) && ! isset($new['op']->rest['callbacks'])) {
            return;
        }

        [$oldOps, $oldUnread] = self::callbackEntries($old, $oldRefs);
        [$newOps, $newUnread] = self::callbackEntries($new, $newRefs);
        $unread = Arr::sortedUnion(array_keys($oldUnread), array_keys($newUnread));

        foreach ($unread as $at) {
            [$oldRef, $newRef] = [$oldUnread[$at] ?? null, $newUnread[$at] ?? null];
            if (! UnresolvedRef::same($oldRef, $newRef)) {
                $changes[] = new Change(ChangeKind::Changed, ChangeTarget::Operation, $opId, $path.' callbacks '.self::spaced($at), self::unresolvedBreaks($oldRef, $newRef), 'callback.unresolved-ref', [new FieldChange('$ref', $oldRef?->ref, $newRef?->ref)], $subject);
            }
        }

        foreach (Arr::sortedUnion(array_keys($oldOps), array_keys($newOps)) as $key) {
            if (array_filter($unread, static fn (string $at): bool => str_starts_with($key, $at)) !== []) {
                continue;
            }

            $was = $oldOps[$key] ?? null;
            $is = $newOps[$key] ?? null;
            $id = $opId.'#callbacks '.self::spaced($key);

            if ($was !== null && $is !== null) {
                $this->diffOperationPair($id, $was, $is, $oldRefs, $newRefs, $changes, $pairing);
            } elseif ($was !== null) {
                $changes[] = new Change(ChangeKind::Removed, ChangeTarget::Operation, $id, $was['label'], true, 'callback.removed', subject: $subject);
            } elseif ($is !== null) {
                $changes[] = new Change(ChangeKind::Added, ChangeTarget::Operation, $id, $is['label'], false, 'callback.added', subject: $subject);
            }
        }
    }

    private static function spaced(string $key): string
    {
        return rtrim(str_replace("\0", ' ', $key));
    }

    /**
     * Every call the callbacks of an operation state, by callback, address and method, and every pointer among
     * them that reached nothing. A callback that leads back to itself is read once.
     *
     * @param  OperationEntry  $entry
     * @return array{0: array<string, OperationEntry>, 1: array<string, UnresolvedRef>}
     */
    private static function callbackEntries(array $entry, ComponentRefs $refs): array
    {
        $operations = [];
        $unread = [];

        foreach (Hydrate::mapOfArrays($entry['op']->rest['callbacks'] ?? null) as $name => $callback) {
            $ref = Hydrate::stringOrNull($callback['$ref'] ?? null);
            if ($ref !== null && isset($entry['within'][$ref])) {
                continue;
            }

            [$callback, $unresolved] = $refs->resolveCallback($callback);
            if ($unresolved !== null) {
                $unread[$name."\0"] = $unresolved;

                continue;
            }

            foreach ($callback as $address => $item) {
                if (! is_array($item) || str_starts_with((string) $address, 'x-')) {
                    continue;
                }

                $through = Hydrate::stringOrNull($item['$ref'] ?? null);
                if ($through !== null && isset($entry['within'][$through])) {
                    continue;
                }

                [$item, $unresolved] = $refs->resolvePathItem(PathItem::fromArray(Arr::stringKeyed($item)));
                if ($unresolved !== null) {
                    $unread[$name."\0".$address."\0"] = $unresolved;

                    continue;
                }

                $within = $entry['within'] + array_fill_keys(array_filter([$ref, $through], is_string(...)), true);
                foreach (PathOperations::of($item) as [$method, $written, $op]) {
                    $operations[$name."\0".$address."\0".$written] = ['label' => $entry['label'].' callbacks '.$name.' '.$method.' '.$address, 'op' => $op, 'shared' => $item->parameters, 'subject' => $entry['subject'], 'received' => true, 'within' => $within];
                }
            }
        }

        return [$operations, $unread];
    }

    /**
     * Adding a `security` requirement forces clients to authenticate where they didn't before
     * (breaking); removing one relaxes access. Requirements compare whole, by canonical JSON, so
     * a reordered scheme map isn't a change.
     *
     * @param  list<Change>  $changes
     */
    private function diffSecurity(string $opId, string $path, ChangeSubject $subject, Operation $old, Operation $new, array &$changes): void
    {
        $oldReqs = self::securityRequirementKeys($old);
        $newReqs = self::securityRequirementKeys($new);

        foreach (array_keys($newReqs) as $key) {
            if (! array_key_exists($key, $oldReqs)) {
                $changes[] = new Change(ChangeKind::Added, ChangeTarget::Operation, $opId, $path.' security', true, 'operation.security-added', [new FieldChange('security', null, $newReqs[$key])], $subject);
            }
        }

        foreach (array_keys($oldReqs) as $key) {
            if (! array_key_exists($key, $newReqs)) {
                $changes[] = new Change(ChangeKind::Removed, ChangeTarget::Operation, $opId, $path.' security', false, 'operation.security-removed', [new FieldChange('security', $oldReqs[$key], null)], $subject);
            }
        }
    }

    /**
     * Canonical key → requirement, so added/removed are set differences insensitive to ordering.
     * Keyed through {@see ValueKey}, which ignores member order and keeps two requirements JSON cannot
     * spell apart.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function securityRequirementKeys(Operation $op): array
    {
        $out = [];

        foreach ($op->security ?? [] as $requirement) {
            $out[ValueKey::of($requirement)] = $requirement;
        }

        return $out;
    }

    /**
     * Paired by identity, then what that left over by `in` + `name` ({@see IdentityKeys::pairLeftoversByStructure()}),
     * which OAS makes unique within an operation — so two leftovers spelling one are one parameter. The
     * identity a shared parameter's use site carries in the UIR does not survive an export, because a
     * Reference Object takes no extension to carry it: the artifact names the component's instead, and by
     * identity alone every use of one read as removed and re-added.
     *
     * @param  OperationEntry  $old
     * @param  OperationEntry  $new
     * @param  list<Change>  $changes
     */
    private function diffParameters(string $opId, string $path, ChangeSubject $subject, array $old, array $new, ComponentRefs $oldRefs, ComponentRefs $newRefs, array &$changes, Pairing $pairing): void
    {
        [$oldParams, $newParams] = IdentityKeys::pairLeftoversByStructure(
            $this->parameterEntries($old, $oldRefs, $pairing),
            $this->parameterEntries($new, $newRefs, $pairing),
        );

        foreach (Arr::sortedUnion(array_keys($oldParams), array_keys($newParams)) as $key) {
            $inOld = array_key_exists($key, $oldParams);
            $inNew = array_key_exists($key, $newParams);

            if (! $inNew) {
                $param = $oldParams[$key];
                $changes[] = new Change(ChangeKind::Removed, ChangeTarget::Parameter, self::nodeId(self::parameterId($param), $opId, $key), $path.' parameters '.self::paramLabel($param), true, 'parameter.removed', subject: $subject);
            } elseif (! $inOld) {
                $param = $newParams[$key];
                $breaking = self::requires($param) && ! $new['received'];
                $code = self::requires($param) ? 'parameter.added-required' : 'parameter.added';
                $changes[] = new Change(ChangeKind::Added, ChangeTarget::Parameter, self::nodeId(self::parameterId($param), $opId, $key), $path.' parameters '.self::paramLabel($param), $breaking, $code, subject: $subject);
            } else {
                $this->diffParameterPair($opId, $path, $subject, $key, $oldParams[$key], $newParams[$key], $new['received'], $oldRefs, $newRefs, $changes);
            }
        }
    }

    /**
     * Whether a request must send the parameter. A path parameter always must — every OpenAPI version
     * requires `required: true` of one, since the path holds it — so a document that said `false` of one
     * never made it optional, and correcting the flag changes nothing a client could send.
     */
    private static function requires(Parameter $parameter): bool
    {
        return $parameter->in === 'path' || $parameter->required === true;
    }

    /**
     * @param  list<Change>  $changes
     */
    private function diffParameterPair(string $opId, string $path, ChangeSubject $subject, string $key, Parameter $old, Parameter $new, bool $received, ComponentRefs $oldRefs, ComponentRefs $newRefs, array &$changes): void
    {
        $id = self::nodeId(self::parameterId($new), $opId, $key);
        $paramPath = $path.' parameters '.self::paramLabel($new);

        if (! self::requires($old) && self::requires($new)) {
            $changes[] = new Change(ChangeKind::Changed, ChangeTarget::Parameter, $id, $paramPath, ! $received, 'parameter.became-required', [new FieldChange('required', $old->required, $new->required)], $subject);
        } elseif (self::requires($old) && ! self::requires($new)) {
            $changes[] = new Change(ChangeKind::Changed, ChangeTarget::Parameter, $id, $paramPath, $received, 'parameter.became-optional', [new FieldChange('required', $old->required, $new->required)], $subject);
        }

        $this->scalarChange($changes, ChangeTarget::Parameter, $id, $paramPath, $subject, 'parameter.description-changed', 'description', $old->description, $new->description);

        // A boolean travels to the comparator as itself: `false` is the one schema value compared as
        // itself, and flattening it to `[]` reads "nothing is valid" as "anything is". An ABSENT schema
        // is the empty one, which is what `true` means anyway.
        $oldSchema = is_bool($old->schema) ? $old->schema : $old->schema?->toArray() ?? [];
        $newSchema = is_bool($new->schema) ? $new->schema : $new->schema?->toArray() ?? [];

        foreach ($this->schemas->compare($oldSchema, $newSchema, $paramPath.' schema', $id, request: ! $received, oldRefs: $oldRefs, newRefs: $newRefs, subject: $subject) as $change) {
            $changes[] = $change;
        }
    }

    /**
     * @param  list<Change>  $changes
     */
    private function diffResponses(string $opId, string $path, ChangeSubject $subject, Operation $old, Operation $new, bool $received, ComponentRefs $oldRefs, ComponentRefs $newRefs, array &$changes): void
    {
        $oldResponses = array_map($oldRefs->resolveResponse(...), $old->responses);
        $newResponses = array_map($newRefs->resolveResponse(...), $new->responses);

        foreach (Arr::sortedUnion(array_keys($oldResponses), array_keys($newResponses)) as $status) {
            $inOld = array_key_exists($status, $oldResponses);
            $inNew = array_key_exists($status, $newResponses);

            if (! $inNew) {
                $response = $oldResponses[$status];
                $changes[] = new Change(ChangeKind::Removed, ChangeTarget::Response, self::nodeId(self::responseId($response), $opId, $status), $path.' responses '.$status, true, 'response.removed', subject: $subject);
            } elseif (! $inOld) {
                $response = $newResponses[$status];
                $changes[] = new Change(ChangeKind::Added, ChangeTarget::Response, self::nodeId(self::responseId($response), $opId, $status), $path.' responses '.$status, false, 'response.added', subject: $subject);
            } else {
                $this->diffResponsePair($opId, $path, $subject, $status, $oldResponses[$status], $newResponses[$status], $received, $oldRefs, $newRefs, $changes);
            }
        }
    }

    /**
     * @param  list<Change>  $changes
     */
    private function diffResponsePair(string $opId, string $path, ChangeSubject $subject, string $status, ResponseObject $old, ResponseObject $new, bool $received, ComponentRefs $oldRefs, ComponentRefs $newRefs, array &$changes): void
    {
        $id = self::nodeId(self::responseId($new), $opId, $status);
        $responsePath = $path.' responses '.$status;

        $this->scalarChange($changes, ChangeTarget::Response, $id, $responsePath, $subject, 'response.description-changed', 'description', $old->description, $new->description);

        $oldContent = self::contentSchemas($old->content);
        $newContent = self::contentSchemas($new->content);

        foreach (Arr::sortedUnion(array_keys($oldContent), array_keys($newContent)) as $media) {
            $mediaPath = $responsePath.' '.$media;
            $inOld = array_key_exists($media, $oldContent);
            $inNew = array_key_exists($media, $newContent);

            if (! $inNew) {
                // Dropping a media type a response used to offer breaks consumers negotiating it.
                $changes[] = new Change(ChangeKind::Removed, ChangeTarget::Response, $id, $mediaPath, true, 'response.content-removed', subject: $subject);
            } elseif (! $inOld) {
                $changes[] = new Change(ChangeKind::Added, ChangeTarget::Response, $id, $mediaPath, false, 'response.content-added', subject: $subject);
            } else {
                foreach ($this->schemas->compare($oldContent[$media], $newContent[$media], $mediaPath.' schema', $id, request: $received, oldRefs: $oldRefs, newRefs: $newRefs, subject: $subject) as $change) {
                    $changes[] = $change;
                }
            }
        }

        $this->diffHeaders($id, $responsePath, $subject, $old->headers, $new->headers, $received, $oldRefs, $newRefs, $changes);
        $this->diffLinks($id, $responsePath, $subject, $old->rest['links'] ?? null, $new->rest['links'] ?? null, $changes);
    }

    /**
     * A response's `headers`, read from the client's side: a header the server sends is something a client
     * may rely on, so it is breaking to stop promising one — a `required` header removed, or made optional
     * — and never breaking to promise more. A header that was only ever optional goes without breaking
     * anything, since a client already had to cope with its absence. The schema compares as a response
     * body's does.
     *
     * Paired by name without regard to case, as HTTP names them, and a `Content-Type` is not read at all:
     * OAS says a response header of that name SHALL be ignored, since the media type is what states it.
     *
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     * @param  list<Change>  $changes
     */
    private function diffHeaders(string $id, string $responsePath, ChangeSubject $subject, ?array $old, ?array $new, bool $received, ComponentRefs $oldRefs, ComponentRefs $newRefs, array &$changes): void
    {
        $oldHeaders = self::headers($old);
        $newHeaders = self::headers($new);

        foreach (Arr::sortedUnion(array_keys($oldHeaders), array_keys($newHeaders)) as $key) {
            if (! array_key_exists($key, $newHeaders)) {
                [$name, $header] = $oldHeaders[$key];
                [$read] = $oldRefs->resolveHeader($header);
                $required = ($read['required'] ?? false) === true;
                $changes[] = new Change(ChangeKind::Removed, ChangeTarget::Response, $id, $responsePath.' headers '.$name, $required && ! $received, $required ? 'response.required-header-removed' : 'response.header-removed', subject: $subject);

                continue;
            }

            [$name, $header] = $newHeaders[$key];
            $headerPath = $responsePath.' headers '.$name;

            if (! array_key_exists($key, $oldHeaders)) {
                [$read] = $newRefs->resolveHeader($header);
                $changes[] = new Change(ChangeKind::Added, ChangeTarget::Response, $id, $headerPath, $received && ($read['required'] ?? false) === true, 'response.header-added', subject: $subject);

                continue;
            }

            [$was, $wasRef] = $oldRefs->resolveHeader($oldHeaders[$key][1]);
            [$is, $isRef] = $newRefs->resolveHeader($header);

            // A pointer that reached no header says what an unfollowable request body's does: the
            // comparison could not be made, and reading the pointer as a header would report one that
            // states nothing — optional, any value — in its place.
            if (! UnresolvedRef::same($wasRef, $isRef)) {
                $changes[] = new Change(ChangeKind::Changed, ChangeTarget::Response, $id, $headerPath, self::unresolvedBreaks($wasRef, $isRef), 'response.header-unresolved-ref', [new FieldChange('$ref', $wasRef?->ref, $isRef?->ref)], $subject);

                continue;
            }

            $wasRequired = ($was['required'] ?? false) === true;
            $isRequired = ($is['required'] ?? false) === true;
            if ($wasRequired !== $isRequired) {
                $changes[] = new Change(ChangeKind::Changed, ChangeTarget::Response, $id, $headerPath, $wasRequired !== $received, $wasRequired ? 'response.header-became-optional' : 'response.header-became-required', [new FieldChange('required', $was['required'] ?? null, $is['required'] ?? null)], $subject);
            }

            $this->scalarChange($changes, ChangeTarget::Response, $id, $headerPath, $subject, 'response.header-description-changed', 'description', $was['description'] ?? null, $is['description'] ?? null);

            foreach ($this->schemas->compare(self::headerSchema($was), self::headerSchema($is), $headerPath.' schema', $id, request: $received, oldRefs: $oldRefs, newRefs: $newRefs, subject: $subject) as $change) {
                $changes[] = $change;
            }
        }
    }

    /**
     * A response's headers keyed by lower-cased name, each with the name as the document spells it.
     *
     * @param  array<string, mixed>|null  $headers
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    private static function headers(?array $headers): array
    {
        $out = [];
        foreach ($headers ?? [] as $name => $header) {
            $key = strtolower((string) $name);
            if ($key !== 'content-type' && is_array($header)) {
                $out[$key] = [(string) $name, Arr::stringKeyed($header)];
            }
        }

        return $out;
    }

    /**
     * What a header's value may be: its `schema`, or the one under its `content`, which OAS lets a header
     * state instead — exactly one media type, holding the schema. Neither is no constraint at all.
     *
     * @param  array<string, mixed>  $header
     * @return array<string, mixed>|bool
     */
    private static function headerSchema(array $header): array|bool
    {
        $schema = $header['schema'] ?? null;
        if (! array_key_exists('schema', $header) && is_array($header['content'] ?? null)) {
            $media = Arr::stringKeyed($header['content']);
            $first = $media === [] ? null : $media[array_key_first($media)];
            $schema = is_array($first) ? ($first['schema'] ?? null) : null;
        }

        return match (true) {
            is_bool($schema) => $schema,
            is_array($schema) => Arr::stringKeyed($schema),
            default => [],
        };
    }

    /**
     * A response's `links`, by name. A link says which value from this response another operation takes; it
     * makes no call fail by going, so none of the three is breaking — an operation a link named that goes
     * is reported, and breaking, on its own. A changed link names the members that moved. Only what the
     * document publishes is compared: a link's `x-docuccino` provenance is not part of the contract.
     *
     * @param  list<Change>  $changes
     */
    private function diffLinks(string $id, string $responsePath, ChangeSubject $subject, mixed $old, mixed $new, array &$changes): void
    {
        $oldLinks = is_array($old) ? Arr::stringKeyed($old) : [];
        $newLinks = is_array($new) ? Arr::stringKeyed($new) : [];

        foreach (Arr::sortedUnion(array_keys($oldLinks), array_keys($newLinks)) as $name) {
            $linkPath = $responsePath.' links '.$name;

            if (! array_key_exists($name, $newLinks)) {
                $changes[] = new Change(ChangeKind::Removed, ChangeTarget::Response, $id, $linkPath, false, 'response.link-removed', subject: $subject);

                continue;
            }

            if (! array_key_exists($name, $oldLinks)) {
                $changes[] = new Change(ChangeKind::Added, ChangeTarget::Response, $id, $linkPath, false, 'response.link-added', subject: $subject);

                continue;
            }

            $was = self::published($oldLinks[$name]);
            $is = self::published($newLinks[$name]);

            $fields = [];
            foreach (Arr::sortedUnion(array_keys($was), array_keys($is)) as $member) {
                if (Json::stable($was[$member] ?? null) !== Json::stable($is[$member] ?? null)) {
                    $fields[] = new FieldChange($member, self::canonical($was[$member] ?? null), self::canonical($is[$member] ?? null));
                }
            }

            if ($fields !== []) {
                $changes[] = new Change(ChangeKind::Changed, ChangeTarget::Response, $id, $linkPath, false, 'response.link-changed', $fields, $subject);
            }
        }
    }

    /**
     * A member's value with every object's keys in one order, so a link reads the same whichever dialect the
     * document was written in — an export orders a `requestBody`'s keywords its own way.
     */
    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::canonical(...), $value);
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }

    /**
     * A link as the document publishes it: its members without Docuccino's own.
     *
     * @return array<string, mixed>
     */
    private static function published(mixed $link): array
    {
        $members = is_array($link) ? Arr::stringKeyed($link) : [];
        unset($members['x-docuccino']);

        return $members;
    }

    /**
     * A body behind a `$ref` is the same body: hoisting one into `components.requestBodies` is no change,
     * and an edit to a shared one is reported against every operation that points at it. A pointer that
     * reached no request body says the same thing an unfollowable path item's does — the comparison could
     * not be made — and says it once rather than comparing an empty body against a real one.
     *
     * @param  list<Change>  $changes
     */
    private function diffRequestBody(string $opId, string $path, ChangeSubject $subject, Operation $old, Operation $new, bool $received, ComponentRefs $oldRefs, ComponentRefs $newRefs, array &$changes): void
    {
        [$oldContent, $oldRef] = self::requestBody($old, $oldRefs);
        [$newContent, $newRef] = self::requestBody($new, $newRefs);

        if (! UnresolvedRef::same($oldRef, $newRef)) {
            $changes[] = new Change(ChangeKind::Changed, ChangeTarget::Operation, $opId, $path.' requestBody', self::unresolvedBreaks($oldRef, $newRef), 'requestBody.unresolved-ref', [new FieldChange('$ref', $oldRef?->ref, $newRef?->ref)], $subject);

            return;
        }

        foreach (Arr::sortedUnion(array_keys($oldContent), array_keys($newContent)) as $media) {
            if (! array_key_exists($media, $oldContent) || ! array_key_exists($media, $newContent)) {
                continue;
            }

            foreach ($this->schemas->compare($oldContent[$media], $newContent[$media], $path.' requestBody '.$media.' schema', $opId, request: ! $received, oldRefs: $oldRefs, newRefs: $newRefs, subject: $subject) as $change) {
                $changes[] = $change;
            }
        }
    }

    /**
     * A schema nothing in EITHER document reaches ({@see SchemaReachability}) is in no operation's request
     * or response, so no edit to it can break a consumer of the API. It is still reported — a name under
     * `components` becomes a type in a generated client — but never as breaking, and the name is collected
     * so the changeset can say the downgrade happened rather than quietly under-report. Docuccino publishes
     * no unreachable schema; a hand-written or third-party artifact routinely carries several.
     *
     * Deleting one the new document still points at is the mirror image: the pointer is left naming
     * nothing, so the document is invalid AND every client generated from it loses the type that pointer
     * stood for. That is breaking however small the schema was, and it gets its own code — "removed" alone
     * would read as tidying up.
     *
     * Paired through {@see IdentityKeys::pairLeftoversByStructure()}: a hoisted body's id is minted from
     * the bytes it publishes, so an edit re-mints it and identity pairing alone would compare the edited
     * component against nothing at all.
     *
     * A schema BOTH documents reach only from writer positions ({@see SchemaDirection}) compares with
     * request semantics — an enum value added there stays non-breaking, a required property added becomes
     * breaking — while one a response, webhook or callback can reach, in either document, compares with
     * the reader's. One that both documents also send is held to both: a change breaks where it breaks
     * either side.
     *
     * @param  list<Change>  $changes
     * @param  array<string, true>  $unreferenced
     */
    private function diffComponentSchemas(UirDocument $old, UirDocument $new, ComponentRefs $oldRefs, ComponentRefs $newRefs, array &$changes, array &$unreferenced, Pairing $pairing): void
    {
        [$oldSchemas, $newSchemas] = IdentityKeys::pairLeftoversByStructure(
            $this->componentSchemaEntries($old, $pairing),
            $this->componentSchemaEntries($new, $pairing),
        );
        $oldReach = SchemaReachability::of($old);
        $newReach = SchemaReachability::of($new);
        $oldDirection = SchemaDirection::of($old, $oldReach);
        $newDirection = SchemaDirection::of($new, $newReach);
        $declared = self::schemaNames($new);

        foreach (Arr::sortedUnion(array_keys($oldSchemas), array_keys($newSchemas)) as $key) {
            $inOld = array_key_exists($key, $oldSchemas);
            $inNew = array_key_exists($key, $newSchemas);

            if (! $inNew) {
                $entry = $oldSchemas[$key];
                // A schema paired away under another name leaves the name it used to be published under to
                // whatever still declares it, so a removal whose name the new document declares resolves.
                $dangling = $newReach->reaches($entry['name']) && ! isset($declared[$entry['name']]);
                $code = $dangling ? 'schema.removed-still-referenced' : 'schema.removed';
                $changes[] = new Change(ChangeKind::Removed, ChangeTarget::Schema, $key, 'components.schemas.'.$entry['name'], $dangling, $code, subject: ChangeSubject::schema($entry['name']));
            } elseif (! $inOld) {
                $entry = $newSchemas[$key];
                $changes[] = new Change(ChangeKind::Added, ChangeTarget::Schema, $key, 'components.schemas.'.$entry['name'], false, 'schema.added', subject: ChangeSubject::schema($entry['name']));
            } else {
                $entry = $newSchemas[$key];
                $unreachable = ! $oldReach->reaches($oldSchemas[$key]['name']) && ! $newReach->reaches($entry['name']);
                $requestOnly = $oldDirection->requestOnly($oldSchemas[$key]['name']) && $newDirection->requestOnly($entry['name']);
                $written = $oldDirection->written($oldSchemas[$key]['name']) && $newDirection->written($entry['name']);
                $compare = fn (bool $request): array => $this->schemas->compare($oldSchemas[$key]['schema'], $entry['schema'], 'components.schemas.'.$entry['name'], $key, request: $request, oldRefs: $oldRefs, newRefs: $newRefs, subject: ChangeSubject::schema($entry['name']));
                $found = $compare($requestOnly);
                // The direction decides a verdict and never which changes there are, so the two lists pair.
                $sent = $written && ! $requestOnly && $found !== [] ? $compare(true) : [];

                foreach ($found as $i => $change) {
                    if (($sent[$i] ?? $change)->breaking && ! $change->breaking) {
                        $change = $change->withBreaking(true);
                    }

                    if ($unreachable && $change->breaking) {
                        $unreferenced['components.schemas.'.$entry['name']] = true;
                        $change = $change->withBreaking(false);
                    }

                    $changes[] = $change;
                }
            }
        }
    }

    /**
     * `components.securitySchemes` is how a document says what a client must send to be let in, and a
     * `security` requirement names one by key rather than through a `$ref` — so schemes pair by name, and
     * which names are spoken for is {@see SecurityRequirements}'s answer, not reachability's.
     *
     * A scheme a requirement still names is one a client must satisfy: changing how (`type`, `in`, `name`,
     * `flows`, `scheme`, and every other member that is not prose) breaks every client that authenticates
     * the old way, and deleting it leaves them told to authenticate a way the document no longer
     * describes. Neither is anything a consumer can be left to discover at runtime. A scheme nothing names
     * is the security half of {@see diffComponentSchemas()}'s stand-down.
     *
     * @param  list<Change>  $changes
     * @param  array<string, true>  $unreferenced
     */
    private function diffSecuritySchemes(UirDocument $old, UirDocument $new, ComponentRefs $oldRefs, ComponentRefs $newRefs, array &$changes, array &$unreferenced): void
    {
        $oldSchemes = array_map($oldRefs->resolveSecurityScheme(...), self::securitySchemes($old));
        $newSchemes = array_map($newRefs->resolveSecurityScheme(...), self::securitySchemes($new));

        if ($oldSchemes === [] && $newSchemes === []) {
            return;
        }

        $oldRequired = SecurityRequirements::of($old);
        $newRequired = SecurityRequirements::of($new);

        foreach (Arr::sortedUnion(array_keys($oldSchemes), array_keys($newSchemes)) as $name) {
            $path = 'components.securitySchemes.'.$name;
            $subject = ChangeSubject::securityScheme($name);
            $inOld = array_key_exists($name, $oldSchemes);
            $inNew = array_key_exists($name, $newSchemes);

            if (! $inNew) {
                // Only what the NEW document still asks for can be left unsatisfiable. A scheme dropped
                // along with the requirements naming it is an API that stopped asking, which breaks nobody.
                $changes[] = new Change(ChangeKind::Removed, ChangeTarget::SecurityScheme, self::schemeId($oldSchemes[$name], $name), $path, $newRequired->requires($name), 'securityScheme.removed', subject: $subject);
            } elseif (! $inOld) {
                $changes[] = new Change(ChangeKind::Added, ChangeTarget::SecurityScheme, self::schemeId($newSchemes[$name], $name), $path, false, 'securityScheme.added', subject: $subject);
            } else {
                $required = $oldRequired->requires($name) || $newRequired->requires($name);
                $this->diffSecuritySchemePair($name, $path, $subject, $oldSchemes[$name], $newSchemes[$name], $required, $changes, $unreferenced);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  list<Change>  $changes
     * @param  array<string, true>  $unreferenced
     */
    private function diffSecuritySchemePair(string $name, string $path, ChangeSubject $subject, array $old, array $new, bool $required, array &$changes, array &$unreferenced): void
    {
        $id = self::schemeId($new, $name);

        $this->scalarChange($changes, ChangeTarget::SecurityScheme, $id, $path, $subject, 'securityScheme.summary-changed', 'summary', $old['summary'] ?? null, $new['summary'] ?? null);
        $this->scalarChange($changes, ChangeTarget::SecurityScheme, $id, $path, $subject, 'securityScheme.description-changed', 'description', $old['description'] ?? null, $new['description'] ?? null);
        $this->scalarChange($changes, ChangeTarget::SecurityScheme, $id, $path, $subject, 'securityScheme.deprecated-changed', 'deprecated', $old['deprecated'] ?? null, $new['deprecated'] ?? null);

        $oldContract = self::schemeContract($old);
        $newContract = self::schemeContract($new);

        /** @var list<FieldChange> $fields */
        $fields = [];
        foreach (Arr::sortedUnion(array_keys($oldContract), array_keys($newContract)) as $member) {
            if (($oldContract[$member] ?? null) !== ($newContract[$member] ?? null)) {
                $fields[] = new FieldChange($member, $oldContract[$member] ?? null, $newContract[$member] ?? null);
            }
        }

        if ($fields === []) {
            return;
        }

        if (! $required) {
            $unreferenced[$path] = true;
        }

        $changes[] = new Change(ChangeKind::Changed, ChangeTarget::SecurityScheme, $id, $path, $required, 'securityScheme.changed', $fields, $subject);
    }

    /**
     * What a client has to do differently if it changes. Prose and a deprecation announce rather than
     * move a contract, and each is reported on its own above; an extension is a tool's business rather
     * than the contract's. Everything else is contract, a member OAS adds later included — silence about
     * a new way of authenticating is the costlier mistake.
     *
     * @param  array<string, mixed>  $scheme
     * @return array<string, mixed>
     */
    private static function schemeContract(array $scheme): array
    {
        $out = [];

        foreach ($scheme as $member => $value) {
            if (in_array($member, self::SCHEME_PROSE, true) || str_starts_with((string) $member, 'x-')) {
                continue;
            }

            $out[$member] = $value;
        }

        return $out;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function securitySchemes(UirDocument $document): array
    {
        $section = $document->components?->rest['securitySchemes'] ?? null;

        if (! is_array($section)) {
            return [];
        }

        $out = [];
        foreach ($section as $name => $scheme) {
            // A scheme that isn't an object describes nothing, so it is no more a scheme than an absent one.
            if (is_array($scheme)) {
                $out[(string) $name] = Arr::stringKeyed($scheme);
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $scheme
     */
    private static function schemeId(array $scheme, string $name): string
    {
        return NodeIdentity::inArray($scheme) ?? 'name:'.$name;
    }

    /**
     * @return array<string, true>
     */
    private static function schemaNames(UirDocument $document): array
    {
        $out = [];

        foreach (array_keys($document->components->schemas ?? []) as $name) {
            $out[(string) $name] = true;
        }

        return $out;
    }

    /**
     * @param  list<Change>  $changes
     */
    private function diffPages(UirDocument $old, UirDocument $new, array &$changes): void
    {
        [$oldPages, $newPages] = IdentityKeys::pair($this->pageEntries($old), $this->pageEntries($new));

        foreach (Arr::sortedUnion(array_keys($oldPages), array_keys($newPages)) as $key) {
            $inOld = array_key_exists($key, $oldPages);
            $inNew = array_key_exists($key, $newPages);

            if (! $inNew) {
                $slug = self::pageSlug($oldPages[$key]);
                $changes[] = new Change(ChangeKind::Removed, ChangeTarget::ContentPage, $key, 'pages '.$slug, false, 'page.removed', subject: ChangeSubject::page($slug));
            } elseif (! $inOld) {
                $slug = self::pageSlug($newPages[$key]);
                $changes[] = new Change(ChangeKind::Added, ChangeTarget::ContentPage, $key, 'pages '.$slug, false, 'page.added', subject: ChangeSubject::page($slug));
            } else {
                $oldPage = $oldPages[$key];
                $newPage = $newPages[$key];
                $slug = self::pageSlug($newPage);
                $pagePath = 'pages '.$slug;
                $subject = ChangeSubject::page($slug);
                $this->scalarChange($changes, ChangeTarget::ContentPage, $key, $pagePath, $subject, 'page.title-changed', 'title', $oldPage['title'] ?? null, $newPage['title'] ?? null);
                $this->scalarChange($changes, ChangeTarget::ContentPage, $key, $pagePath, $subject, 'page.content-changed', 'content', $oldPage['content'] ?? null, $newPage['content'] ?? null);
            }
        }
    }

    /**
     * @param  list<Change>  $changes
     */
    private function scalarChange(array &$changes, ChangeTarget $target, string $id, string $path, ChangeSubject $subject, string $code, string $field, mixed $old, mixed $new): void
    {
        if ($old !== $new) {
            $changes[] = new Change(ChangeKind::Changed, $target, $id, $path, false, $code, [new FieldChange($field, $old, $new)], $subject);
        }
    }

    /**
     * @param  array<string, array{0: UnresolvedRef, 1: ChangeSubject}>  $skip  paths no comparison can be made at ({@see diffOperations()})
     * @return list<array{0: ?string, 1: string, 2: string, 3: OperationEntry}>
     */
    private function operationEntries(UirDocument $document, ComponentRefs $refs, Pairing $pairing, array $skip): array
    {
        $out = [];

        foreach ($this->operations($document, $refs) as [$op, $method, $written, $path, $shared, $subject]) {
            if (isset($skip[$path])) {
                continue;
            }

            $out[] = [
                $pairing === Pairing::Identity ? self::operationId($op) : null,
                '_'.$written.' '.$path,
                self::fingerprint($op->toArray()),
                ['label' => $method.' '.$path, 'op' => $op, 'shared' => $shared, 'subject' => $subject, 'received' => $subject->webhook !== null, 'within' => []],
            ];
        }

        return $out;
    }

    private static function operationId(Operation $operation): ?string
    {
        return NodeIdentity::of($operation->docuccino, $operation->rest);
    }

    /**
     * Every path item is read through {@see ComponentRefs::resolvePathItem()} first, so a path spelled as a
     * pointer into `components.pathItems` yields the operations it names — the diff is the same whether an
     * author wrote the endpoint inline or hoisted it. One whose pointer reached nothing yields none, and
     * {@see diffOperations()} is what says so.
     *
     * Each with the method a client sends, which is what a change's path names, and where it is written
     * below the item, which is what keys it when there is no identity to pair on ({@see PathOperations}).
     *
     * @return list<array{0: Operation, 1: string, 2: string, 3: string, 4: list<Parameter>, 5: ChangeSubject}>
     */
    private function operations(UirDocument $document, ComponentRefs $refs): array
    {
        $out = [];

        foreach (self::pathItems($document) as $path => [$item, $webhook]) {
            $path = (string) $path;
            [$item] = $refs->resolvePathItem($item);

            foreach (PathOperations::of($item) as [$method, $written, $op]) {
                $subject = $webhook === null ? ChangeSubject::operation($method, $path) : ChangeSubject::webhookOperation($method, $webhook);
                $out[] = [$op, $method, $written, $path, $item->parameters, $subject];
            }
        }

        return $out;
    }

    /**
     * A webhook is an operation the API promises to CALL, which is as much a published contract as one it
     * answers, so it is walked with the paths rather than beside them. It is named by a key instead of a
     * URI, and `webhooks.` keeps that key out of the space a path template occupies — a path always begins
     * with `/`. A change's subject names the webhook by itself ({@see ChangeSubject}), so the key is never
     * read back.
     *
     * @return array<string, array{0: PathItem, 1: ?string}> each item with the webhook it is the item of, null for a path
     */
    private static function pathItems(UirDocument $document): array
    {
        $out = [];

        foreach ($document->paths ?? [] as $template => $item) {
            $out[(string) $template] = [$item, null];
        }

        foreach ($document->webhooks ?? [] as $name => $item) {
            $out['webhooks.'.$name] = [$item, (string) $name];
        }

        return $out;
    }

    /**
     * What a pointer the differ could not follow costs. Unresolved, the change under it is UNKNOWN, and
     * unknown is only safe while the document might still be whole — which a pointer into another file
     * leaves open and a local one does not. A `#/components/…` pointer at a name the NEW document does not
     * declare publishes nothing at that position for any reader of it, so the operations, parameters,
     * schemas and security requirements it stood for are gone from the contract, which is exactly what
     * renaming or dropping a component under a pointer leaves behind. Only the new side's answer decides:
     * a document already broken there published nothing left to break, and repairing one is not a breaking
     * change.
     */
    private static function unresolvedBreaks(?UnresolvedRef $old, ?UnresolvedRef $new): bool
    {
        return $new !== null && $new->undeclared && ($old === null || ! $old->undeclared);
    }

    /**
     * Path → the pointer that reached no path item, and the item as a subject, for every path either document
     * spells with one.
     *
     * @return array<string, array{0: UnresolvedRef, 1: ChangeSubject}>
     */
    private function unresolvedPathItems(UirDocument $document, ComponentRefs $refs): array
    {
        $out = [];

        foreach (self::pathItems($document) as $path => [$item, $webhook]) {
            [, $ref] = $refs->resolvePathItem($item);

            if ($ref !== null) {
                $out[$path] = [$ref, $webhook === null ? ChangeSubject::pathItem((string) $path) : ChangeSubject::webhookPathItem($webhook)];
            }
        }

        return $out;
    }

    /**
     * The operation's own parameters plus the ones its path item declares for every operation under it.
     * Per OAS an operation's entry replaces the path item's for the same `in` + `name`, which is the pair
     * {@see paramLabel} names — so the two are one parameter and only the operation's is compared.
     *
     * @param  OperationEntry  $entry
     * @return list<array{0: ?string, 1: string, 2: string, 3: Parameter}>
     */
    private function parameterEntries(array $entry, ComponentRefs $refs, Pairing $pairing): array
    {
        $own = array_map($refs->resolveParameter(...), $entry['op']->parameters);

        $restated = [];
        foreach ($own as $param) {
            $restated[self::paramLabel($param)] = true;
        }

        $effective = [];
        foreach ($entry['shared'] as $param) {
            $param = $refs->resolveParameter($param);
            if (! isset($restated[self::paramLabel($param)])) {
                $effective[] = $param;
            }
        }

        $out = [];
        foreach ([...$effective, ...$own] as $param) {
            $out[] = [
                $pairing === Pairing::Identity ? self::parameterId($param) : null,
                self::paramLabel($param),
                self::fingerprint($param->toArray()),
                $param,
            ];
        }

        return $out;
    }

    /**
     * @return list<array{0: ?string, 1: string, 2: string, 3: array{name: string, schema: array<string, mixed>|bool}}>
     */
    private function componentSchemaEntries(UirDocument $document, Pairing $pairing): array
    {
        $out = [];

        $components = $document->components;
        if ($components === null) {
            return $out;
        }

        foreach ($components->schemaValues() as $name => $data) {
            $out[] = [
                $pairing === Pairing::Identity && is_array($data) ? self::schemaId($data) : null,
                'name:'.$name,
                self::fingerprint($data),
                ['name' => (string) $name, 'schema' => $data],
            ];
        }

        return $out;
    }

    /**
     * @return list<array{0: ?string, 1: string, 2: string, 3: array<string, mixed>}>
     */
    private function pageEntries(UirDocument $document): array
    {
        $out = [];

        $content = $document->docuccino?->content;
        if ($content === null) {
            return $out;
        }

        foreach ($content->pages as $page) {
            $data = $page->toArray();
            $out[] = [$page->id !== '' ? $page->id : null, self::pageKey($page, $data), self::fingerprint($data), $data];
        }

        return $out;
    }

    /**
     * A page is named by its slug, and where a hand-written one states none, by its title — then by its
     * own content. Never by where it sits in the list: keyed on that, writing a page above another
     * reports the pages below as removed and re-added, and reads their edits onto their neighbours.
     *
     * @param  array<string, mixed>  $data
     */
    private static function pageKey(Page $page, array $data): string
    {
        if ($page->slug !== '') {
            return 'slug:'.$page->slug;
        }

        return $page->title !== null && $page->title !== '' ? 'title:'.$page->title : 'page:'.self::fingerprint($data);
    }

    /**
     * What tells two nodes apart once their identity and their structural key cannot. Identity members are
     * dropped: the id is already in the key, and provenance travels with it — a node whose only delta is
     * where it came from is not a changed node.
     *
     * `mixed`, because a `components.schemas` member may be a BOOLEAN, and `false` has to fingerprint
     * apart from `true` and from every object — it is a schema, and the one that admits nothing.
     */
    private static function fingerprint(mixed $node): string
    {
        if (is_array($node)) {
            unset($node['x-docuccino'], $node[NodeIdentity::FLAT_KEY], $node['provenance']);
        }

        return substr(hash('sha256', Json::stable($node)), 0, 16);
    }

    /**
     * The schema each media type declares, RAW: a boolean is a legal Schema Object at this slot and the
     * one whose meaning a reader cannot afford to lose, so what it is worth is {@see SchemaComparator}'s
     * question. Keeping only the arrays dropped the member, and a comparison that never sees a member
     * reports the media type itself removed.
     *
     * @param  array<string, mixed>|null  $content
     * @return array<string, mixed>
     */
    private static function contentSchemas(?array $content): array
    {
        if ($content === null) {
            return [];
        }

        $out = [];
        foreach ($content as $media => $entry) {
            if (is_array($entry) && array_key_exists('schema', $entry)) {
                $out[(string) $media] = is_array($entry['schema']) ? Arr::stringKeyed($entry['schema']) : $entry['schema'];
            }
        }

        return $out;
    }

    /**
     * The schema each media type of an operation's request body declares, and the pointer that reached no
     * request body. A body is not modelled, so it is read out of the operation's remaining members.
     *
     * @return array{0: array<string, mixed>, 1: UnresolvedRef|null}
     */
    private static function requestBody(Operation $op, ComponentRefs $refs): array
    {
        $requestBody = $op->rest['requestBody'] ?? null;

        if (! is_array($requestBody)) {
            return [[], null];
        }

        [$body, $unresolved] = $refs->resolveRequestBody(Arr::stringKeyed($requestBody));

        if ($unresolved !== null || ! isset($body['content']) || ! is_array($body['content'])) {
            return [[], $unresolved];
        }

        return [self::contentSchemas(Arr::stringKeyed($body['content'])), null];
    }

    /**
     * `in` + `name` is how OAS tells one parameter from another, so it both names a parameter in the
     * report and keys it when there is no id to key on. A Reference Object states neither, so one naming a
     * component the document doesn't declare falls back to its pointer: unresolvable, but still the name of
     * a distinct parameter, where `?:?` is the same key for every one of them.
     */
    private static function paramLabel(Parameter $param): string
    {
        if ($param->name === null && $param->in === null) {
            $ref = $param->rest['$ref'] ?? null;

            if (is_string($ref) && $ref !== '') {
                return $ref;
            }
        }

        return ($param->in ?? '?').':'.($param->name ?? '?');
    }

    /**
     * @param  array<string, mixed>  $page
     */
    private static function pageSlug(array $page): string
    {
        $slug = $page['slug'] ?? null;

        return is_string($slug) ? $slug : '?';
    }

    private static function nodeId(?string $id, string $parent, string $discriminator): string
    {
        return $id ?? $parent.'#'.$discriminator;
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private static function schemaId(array $schema): ?string
    {
        return NodeIdentity::inArray($schema);
    }

    private static function parameterId(Parameter $param): ?string
    {
        return NodeIdentity::of($param->docuccino, $param->rest);
    }

    private static function responseId(ResponseObject $response): ?string
    {
        return NodeIdentity::of($response->docuccino, $response->rest);
    }

    private static function algoVersionOf(?string $id): ?string
    {
        if ($id === null) {
            return null;
        }

        $parts = explode(':', $id);

        return count($parts) === 3 && $parts[1] !== '' ? $parts[1] : null;
    }
}
