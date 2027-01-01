<?php

declare(strict_types=1);

namespace Docuccino\Core\Versioning;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Support\ParameterLocations;

/**
 * The order one change's verbs are applied in, stated once and only here.
 *
 * It has to be stated somewhere, because the author's written order is not recoverable: a change's
 * edits arrive ordered only within one kind, so one carrying two kinds has already lost which was
 * written first by the time anything can ask.
 *
 * **The rule: a rename goes last, and everything else goes before it.** Every other verb names its
 * field the way the code spells it TODAY — that is the direction the whole vocabulary runs in — and a
 * rename is the one verb that changes what a field is called. Run a rename first and the property it
 * moved is standing under the older version's name, so a verb naming the same field finds nothing
 * there, edits nothing, and reports a declaration that is perfectly correct as rotted. Run the rename
 * last and every other verb sees the spelling it was written against, and the rename re-spells
 * `properties` and `required` together at the end.
 *
 * The two verbs that name something the code does NOT spell — a removed field and a removed enum
 * value — are not covered by that sentence, and they still go before the rename. A removal PUTS a
 * member back, and where it lands is counted against the names already standing ({@see MemberOrder});
 * run the rename first and that count is taken against names this change itself invented, so the
 * position of a re-added field would be a function of another of the change's own verbs. Run it
 * before, and every insertion is counted against the schema the CODE publishes.
 *
 * The value-set verbs move no name at all — a value is not a key, and the enum a rename could collide
 * with is a class rather than a field — so nothing orders them against the renames but the rule itself,
 * which is the reason to have stated it as a rule.
 *
 * **After even the rename goes the operation removal**, which is the one verb that deletes rather than
 * edits. Every other verb names a node this change may also be deleting, and one that ran afterwards
 * would find its target gone and report a declaration that is perfectly correct as rotted — a report
 * about the change's own doing. Run it last and every other verb sees the document the CODE publishes,
 * which is the same sentence the rename's rule is, one level up.
 *
 * The rule holds unchanged for the renames that reach a REQUEST body and a parameter, and it holds for
 * the same reason rather than by extension. `#[RenamedRequestField]` renames a property of the request
 * shape, which `#[MadeRequestFieldOptional]` names as the code spells it today — the identical
 * before/after problem on the other half of the wire — so it goes last with its sibling.
 * `#[RenamedParameter]` moves a name no other verb in the vocabulary can address at all: nothing today
 * names a parameter, so there is no verb it could rot, and it is placed with the renames because that
 * is where a verb that changes what something is CALLED belongs the day one does. Ordering it by that
 * rule now rather than by its current independence is the whole point of stating the rule here.
 *
 * Within one type the author's order stands: a change renaming two fields renames them as written.
 * Between the required-ness verbs and the removal the order is not observable — each names one field
 * of one shape, and a change declaring two contradictory things about one field is a change to fix
 * rather than a precedence to define — but it is fixed here anyway, because "not observable today" is
 * not a property to leave to whichever call site is read first.
 *
 * `VersionChangeOrderTest` is the executed guard: swap the two halves of `read()` and it goes red.
 *
 * **Every author-written word is normalised here, once, before anything compares or stores it.** A
 * schema, a field and a rename's two ends are words somebody typed, and a factory that compared one as
 * typed while storing it trimmed reads that word twice and gets two answers: `from: 'q', to: ' q'`
 * moves nothing, and used to pass the self-rename refusal only to surface later as "would collapse two
 * parameters into one" about a parameter the author never renamed. Each factory below trims first and
 * every read after that is of the trimmed value, and the rename pair comes back out of
 * {@see renameable()} already normalised so a caller cannot re-derive it a third way.
 *
 * @internal
 */
final class VerbOrder
{
    /**
     * One change's verbs, in the order they apply. Written as a run of explicit reads rather than a
     * loop over a table of class names: the table would be the order too, and this way the sequence is
     * legible in the file that owns it.
     *
     * @param  list<VersionEdit>  $edits
     * @param  list<Diagnostic>  $diagnostics
     * @return list<VersionVerb|OperationVerb|OperationSetVerb>
     */
    public static function read(array $edits, string $class, array &$diagnostics): array
    {
        $verbs = [];

        foreach (self::of($edits, VersionEdit::RESPONSE_FIELD_MADE_REQUIRED) as $declaration) {
            $verbs[] = self::required($declaration, SchemaFacet::Response, false, '#[MadeResponseFieldRequired]', $class, $diagnostics);
        }

        foreach (self::of($edits, VersionEdit::REQUEST_FIELD_MADE_OPTIONAL) as $declaration) {
            $verbs[] = self::required($declaration, SchemaFacet::Request, true, '#[MadeRequestFieldOptional]', $class, $diagnostics);
        }

        foreach (self::of($edits, VersionEdit::RESPONSE_FIELD_MADE_OPTIONAL) as $declaration) {
            $verbs[] = self::required($declaration, SchemaFacet::Response, true, '#[MadeResponseFieldOptional]', $class, $diagnostics);
        }

        foreach (self::of($edits, VersionEdit::RESPONSE_FIELD_REMOVED) as $declaration) {
            $verbs[] = self::removal($declaration, $class, $diagnostics);
        }

        foreach (self::of($edits, VersionEdit::ENUM_VALUE_ADDED) as $declaration) {
            $verbs[] = self::enumValue($declaration, false, '#[AddedEnumValue]', $class, $diagnostics);
        }

        foreach (self::of($edits, VersionEdit::ENUM_VALUE_REMOVED) as $declaration) {
            $verbs[] = self::enumValue($declaration, true, '#[RemovedEnumValue]', $class, $diagnostics);
        }

        foreach (self::of($edits, VersionEdit::RESPONSE_FIELD_RENAMED) as $declaration) {
            $verbs[] = self::rename($declaration, SchemaFacet::Response, '#[RenamedResponseField]', $class, $diagnostics);
        }

        foreach (self::of($edits, VersionEdit::REQUEST_FIELD_RENAMED) as $declaration) {
            $verbs[] = self::rename($declaration, SchemaFacet::Request, '#[RenamedRequestField]', $class, $diagnostics);
        }

        foreach (self::of($edits, VersionEdit::PARAMETER_RENAMED) as $declaration) {
            $verbs[] = self::parameterRename($declaration, $class, $diagnostics);
        }

        foreach (self::of($edits, VersionEdit::OPERATION_ADDED) as $declaration) {
            $verbs[] = self::addedOperation($declaration, $class, $diagnostics);
        }

        return array_values(array_filter($verbs));
    }

    /**
     * @param  list<VersionEdit>  $edits
     * @return list<VersionEdit>
     */
    private static function of(array $edits, string $kind): array
    {
        return array_values(array_filter($edits, static fn (VersionEdit $edit): bool => $edit->edit === $kind));
    }

    /**
     * @param  list<Diagnostic>  $diagnostics
     */
    private static function required(VersionEdit $edit, SchemaFacet $facet, bool $requiredBefore, string $declaration, string $class, array &$diagnostics): ?RequiredEdit
    {
        $schema = trim($edit->schema);
        $field = trim($edit->field);

        if ($field === '' || $schema === '') {
            $diagnostics[] = VerbDiagnostics::unapplicable(
                $class,
                sprintf('one of its %s declarations leaves `schema:` or `field:` empty', $declaration),
                'A change declares what the API did BEFORE its version, and every verb but the rename names its field exactly as the code spells it today.',
            );

            return null;
        }

        return new RequiredEdit($schema, $field, $facet, $requiredBefore, $declaration, $edit->schemaId);
    }

    /**
     * @param  list<Diagnostic>  $diagnostics
     */
    private static function removal(VersionEdit $removal, string $class, array &$diagnostics): ?RemovedEdit
    {
        $schema = trim($removal->schema);
        $field = trim($removal->field);

        if ($field === '' || $schema === '') {
            $diagnostics[] = VerbDiagnostics::unapplicable(
                $class,
                'one of its #[RemovedResponseField] declarations leaves `schema:` or `field:` empty',
                'A change declares what the API did BEFORE its version, and a removal names the field as the versions before it published it.',
            );

            return null;
        }

        return new RemovedEdit(
            $schema,
            $field,
            $removal->type,
            $removal->required,
            $removal->description,
            $removal->schemaId,
            $removal->typeId,
        );
    }

    /**
     * The value-set pair. The class name is normalised like every other word an author typed; the VALUE
     * is not, because it is not a word but a datum — the set can publish `" draft"` and `"draft"` side
     * by side, and trimming would silently name the wrong member of it.
     *
     * @param  list<Diagnostic>  $diagnostics
     */
    private static function enumValue(VersionEdit $edit, bool $publishedBefore, string $declaration, string $class, array &$diagnostics): ?EnumValueEdit
    {
        $enum = trim($edit->schema);

        if ($enum === '') {
            $diagnostics[] = VerbDiagnostics::unapplicable(
                $class,
                sprintf('one of its %s declarations leaves `enum:` empty', $declaration),
                'A value belongs to a set, and the set is named by the enum class the document publishes it for.',
            );

            return null;
        }

        return new EnumValueEdit($enum, $edit->value, $publishedBefore, $edit->name, $edit->description, $edit->schemaId);
    }

    /**
     * The declaration itself rather than its three strings: `from` and `to` are adjacent, same-typed
     * and transposable, and a caller spelling them the wrong way round would declare the reverse of the
     * change with nothing to catch it.
     *
     * @param  list<Diagnostic>  $diagnostics
     */
    private static function rename(VersionEdit $rename, SchemaFacet $facet, string $declaration, string $class, array &$diagnostics): ?RenameEdit
    {
        $pair = self::renameable($rename->from, $rename->to, $declaration, $class, $diagnostics);

        if ($pair === null) {
            return null;
        }

        return new RenameEdit(trim($rename->schema), $pair['from'], $pair['to'], $facet, $rename->schemaId);
    }

    /**
     * @param  list<Diagnostic>  $diagnostics
     */
    private static function parameterRename(VersionEdit $rename, string $class, array &$diagnostics): ?ParameterRenameEdit
    {
        $pair = self::renameable($rename->from, $rename->to, '#[RenamedParameter]', $class, $diagnostics);

        if ($pair === null) {
            return null;
        }

        // A location OpenAPI has not got names nothing to look for, and a parameter cannot be found by
        // name alone: two operations can carry `page` in the query and in the path, and renaming
        // whichever was met first would move a parameter the author did not name.
        $in = ParameterLocations::read($rename->in);

        if ($in === null) {
            $diagnostics[] = VerbDiagnostics::unapplicable($class, sprintf(
                'one of its #[RenamedParameter] declarations says `in: "%s"`, which names no parameter location',
                $rename->in,
            ), sprintf('A parameter is in one of %s, spelled in any case.', ParameterLocations::quoted()));

            return null;
        }

        // A path parameter is the one location whose name is stated TWICE — once on the parameter and
        // once as the `{expression}` of the path it stands under — and only the parameter is something
        // a version change can address. Renaming it alone publishes a template whose expression names
        // no parameter beside a parameter no expression names, which is invalid in both directions and
        // costs a generated client the operation or its URL builder. Refused rather than half-applied,
        // and refused rather than rewritten: nothing on the wire carries a path parameter's name — a
        // client sends `/things/42` — so no older version ever accepted another one, and moving the
        // expression would re-spell the path every id under that operation is minted from.
        if ($in === 'path') {
            $diagnostics[] = VerbDiagnostics::unapplicable($class, sprintf(
                'one of its #[RenamedParameter] declarations renames the path parameter "%s", and a path parameter is named by the URL template it stands under rather than by anything a client sends',
                $pair['to'],
            ), 'Nothing on the wire carries a path parameter\'s name, so no older version accepted it under another one. Rename a `query`, `header` or `cookie` parameter, and where the URL itself changed, publish the older one as a route of its own.');

            return null;
        }

        return new ParameterRenameEdit($in, $pair['from'], $pair['to']);
    }

    /**
     * The operation-set verb. Its selector is the whole declaration, so an empty one names nothing and
     * would otherwise be a `*` by accident — which would take every operation out of the document.
     *
     * @param  list<Diagnostic>  $diagnostics
     */
    private static function addedOperation(VersionEdit $added, string $class, array &$diagnostics): ?AddedOperationEdit
    {
        $operation = trim($added->operation);

        if ($operation === '') {
            $diagnostics[] = VerbDiagnostics::unapplicable(
                $class,
                'one of its #[AddedOperation] declarations names no operation',
                'Write the operation the way the document names it — `POST /api/things`, an operationId, or either with a `*`.',
            );

            return null;
        }

        return new AddedOperationEdit($operation);
    }

    /**
     * The two ends of a rename, normalised — or null where the pair names nothing to move. The two
     * refusals every rename shares: a pair with an empty end names nothing, and a pair with two equal
     * ends declares a change nobody made.
     *
     * @param  list<Diagnostic>  $diagnostics
     * @return array{from: string, to: string}|null
     */
    private static function renameable(string $from, string $to, string $declaration, string $class, array &$diagnostics): ?array
    {
        $from = trim($from);
        $to = trim($to);

        if ($from === '' || $to === '') {
            $diagnostics[] = VerbDiagnostics::unapplicable($class, sprintf(
                'one of its %s declarations leaves `from:` or `to:` empty',
                $declaration,
            ));

            return null;
        }

        if ($from === $to) {
            $diagnostics[] = VerbDiagnostics::unapplicable($class, sprintf(
                'one of its %s declarations renames "%s" to itself',
                $declaration,
                $from,
            ));

            return null;
        }

        return ['from' => $from, 'to' => $to];
    }
}
