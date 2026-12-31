<?php

declare(strict_types=1);

namespace Docuccino\Core\Extensions\Validation;

use Docuccino\Attributes\BodyParameter;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Draft\SchemaKeywords;
use Docuccino\Core\Extensions\Context\AttributeSet;
use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Extensions\Contracts\TypeSchemaConverter;
use Docuccino\Core\Extensions\Schema\ClosedList;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Extensions\Schema\EnumDecoration;
use Docuccino\Core\Provenance\Source;
use Docuccino\Core\TypeGrammar\DeclaredTypeParser;

/**
 * Writes `#[BodyParameter]` declarations into a request-body schema. ONE reader, two declaration
 * sites: the adapter's route attribute bag, where a declaration is one operation's, and the request
 * source CLASS, where it is the type's ({@see RecoveredRequest::withDeclarations()}). A second copy of
 * this walk would be a second grammar — a path folding `\.` in one reader and not the other means the
 * same string names two different fields depending on who read it.
 *
 * The name is a field PATH, split by {@see FieldPath}: `meta.validation_overrides` documents
 * `validation_overrides` inside `meta`, `items.*.id` documents `id` on an item, and `\.` names a field
 * whose own name holds a dot. That is the grammar the recovered body was assembled from, so the
 * declaration that patches one of its properties reads a name the way its producer wrote one.
 * Declarations are applied shallowest first, so a parent named by one is in place before a child named
 * by another, whichever order the two were written in. Of several naming one field the first listed is
 * the most specific, so it is written last and wins what it states.
 *
 * Where the field is already in the body, the declaration is written OVER it rather than in its place, by
 * the rule every declared shape follows ({@see SchemaKeywords::declaredOver()}): what it states wins, the
 * rest of the recovered shape goes, and a refinement its type still admits — a `maxLength`, a `format` —
 * stays, with the field's description and facts. One stating no type states no shape, so it only adds what
 * it says. And a declared union a tagged object's rules split under it adopts the split ({@see AdoptedUnion}).
 *
 * A path only reaches somewhere the body can carry it. Where the parent it names is a scalar, a
 * composition, or a `$ref` to a shared component — which every other operation using that component
 * would inherit the new property from — nothing is written and the refusal is reported.
 *
 * Naming a key inside a container also SETTLES what that container is. Laravel has one word for both
 * array shapes, so a bare `array` rule leaves a field a JSON array or a JSON object and the document
 * says both; an author naming a key inside it has answered the question, and a declaration outranks the
 * inference and the integration that left it open, which stops raising `validation.container-undecided`
 * for it. What it settles is only that question — `null` survives the descent, because a field the
 * server takes as null does not stop being one for having a key documented inside it.
 *
 * @phpstan-type BodyPathRefusal array{container: string, says: string, shared: bool}
 * @phpstan-type AdoptionNote array{mismatch: string|null, wider: list<string>, unlisted: list<string>, at: array{string, Source|null, string|null}, unusable: list<Diagnostic>}
 * @phpstan-type BodyFieldsResult array{0: array<string, mixed>, 1: bool, 2: list<Diagnostic>}
 */
final class DeclaredBodyFields
{
    /** What a `$ref` parent is called in the refusal, and the answer that picks its remedy. */
    private const string SHARED = 'a reference to a shared component';

    public function __construct(
        private readonly DeclaredTypeParser $types,
    ) {}

    /**
     * `$schema` with every declaration written into it, whether the body is required, and what could
     * not be written.
     *
     * `$site` is the class a TYPE-level declaration was written on, named in the refusals so the author
     * is sent to the file holding the declaration; null is the operation's own bag, where the source and
     * the route signature already say where to go. `$components` is what a declared union is read
     * through to adopt a tagged object; without it, none is adopted. `$written` is the set the
     * declarations came from, which knows the file each one's short names resolve in; without it a class
     * name is read as written.
     *
     * @param  array<string, mixed>  $schema
     * @param  list<BodyParameter>  $declarations  most specific first
     * @return BodyFieldsResult
     */
    public function apply(array $schema, array $declarations, TypeSchemaConverter $converter, ?string $site = null, ?Source $source = null, ?string $routeSignature = null, ?ComponentRegistry $components = null, ?AttributeSet $written = null, string $enumNaming = RepresentationPolicy::DEFAULT_ENUM_NAMING): array
    {
        $required = [];
        $diagnostics = [];

        foreach (self::inWritingOrder($declarations) as $declaration) {
            // A field the server insists on is a body the server insists on, however deep the field
            // sits — and only the top level of `required` is on the root schema to say so. A written
            // `required: false` says nothing about the body: the request still carries one.
            $documented = $this->write($schema, $declaration, $converter, $components, $site, $source, $routeSignature, $written?->fileOf($declaration), $diagnostics, $enumNaming);
            if ($documented && $declaration->required !== null) {
                $required[$declaration->name] = $declaration->required;
            }
        }

        return [$schema, in_array(true, $required, true), $diagnostics];
    }

    /**
     * The declarations with every parent ahead of its children, and those of one field most specific last,
     * at the place of the first; source order otherwise. A path descends
     * into whatever its parent is by the time it runs, so leaving that to the order the declarations
     * happen to be written in would let a `#[BodyParameter('meta')]` replace the `meta` that a
     * `#[BodyParameter('meta.x')]` above it had just filled in.
     *
     * @param  list<BodyParameter>  $declarations
     * @return list<BodyParameter>
     */
    private static function inWritingOrder(array $declarations): array
    {
        $byName = [];
        foreach ($declarations as $declaration) {
            $byName[$declaration->name] = [$declaration, ...$byName[$declaration->name] ?? []];
        }
        $declarations = array_merge(...array_values($byName));

        // Stable since PHP 8.0, which is what keeps two declarations at the same depth in that order.
        usort(
            $declarations,
            static fn (BodyParameter $a, BodyParameter $b): int => count(FieldPath::segments($a->name)) <=> count(FieldPath::segments($b->name)),
        );

        return $declarations;
    }

    /**
     * Writes one declaration into the body schema, or reports why the body cannot carry it. Returns
     * whether it documented anything.
     *
     * @param  array<string, mixed>  $schema
     * @param  list<Diagnostic>  $diagnostics
     */
    private function write(array &$schema, BodyParameter $declaration, TypeSchemaConverter $converter, ?ComponentRegistry $components, ?string $site, ?Source $source, ?string $routeSignature, ?string $file, array &$diagnostics, string $enumNaming): bool
    {
        if (! FieldPath::isWellFormed($declaration->name)) {
            $diagnostics[] = new Diagnostic(
                severity: Severity::Warning,
                code: 'attribute.body-parameter-name',
                message: sprintf(
                    '#[BodyParameter(name: "%s")]%s names no body field — a field path has no empty segments — so no property was documented.',
                    $declaration->name,
                    self::on($site),
                ),
                source: $source,
                routeSignature: $routeSignature,
                help: 'Write the name as a validation rule key is written: `nickname`, `meta.validation_overrides`, `items.*.id`. A dot that belongs to the field name itself is escaped `\\.`.',
            );

            return false;
        }

        $note = ['mismatch' => null, 'wider' => [], 'unlisted' => [], 'at' => ['#[BodyParameter(name: "'.$declaration->name.'")]'.self::on($site), $source, $routeSignature], 'unusable' => []];
        $property = $this->property($declaration, $converter, $file, $enumNaming, $note['unusable'], $note['at']);
        // Read after the declared type is converted, which is what registers the components it names.
        $schemas = $components?->schemas() ?? [];
        $refusal = $this->place($schema, FieldPath::segments($declaration->name), $property, $declaration, $schemas, $note, []);
        if ($refusal === null) {
            array_push($diagnostics, ...self::adoptionNotes($declaration, $note, $site, $source, $routeSignature));

            return true;
        }

        $diagnostics[] = new Diagnostic(
            severity: Severity::Warning,
            code: 'attribute.body-parameter-parent',
            message: sprintf(
                '#[BodyParameter(name: "%s")]%s nests under %s, documented as %s, so no property was documented.',
                $declaration->name,
                self::on($site),
                $refusal['container'],
                $refusal['says'],
            ),
            source: $source,
            routeSignature: $routeSignature,
            help: $refusal['shared']
                ? 'Every operation using that component would inherit the property, so it is not one operation\'s to add. Declare it where the component is defined, or patch this body with an overlay.'
                : 'Document the parent as an object first — a #[BodyParameter] naming it with `type: \'object\'` — or name a top-level field instead. A dot that belongs to the field name itself is escaped `\\.`.',
        );

        return false;
    }

    /**
     * What adopting — or failing to adopt — a tagged object owes the author ({@see AdoptedUnion}).
     *
     * @param  AdoptionNote  $note
     * @return list<Diagnostic>
     */
    private static function adoptionNotes(BodyParameter $declaration, array $note, ?string $site, ?Source $source, ?string $routeSignature): array
    {
        $notes = $note['unusable'];

        if ($note['mismatch'] !== null) {
            $notes[] = new Diagnostic(
                severity: Severity::Warning,
                code: 'attribute.body-parameter-union',
                message: sprintf(
                    '#[BodyParameter(name: "%s", type: "%s")]%s names a tagged union the rules\' one does not match — %s — so the declared type is published as written, without the bounds the rules put on each shape.',
                    $declaration->name,
                    (string) $declaration->type,
                    self::on($site),
                    $note['mismatch'],
                ),
                source: $source,
                routeSignature: $routeSignature,
                help: 'Declare the union whose members are exactly the shapes the rules accept — one per tag value, each fixing the tag to it — or drop the declaration to publish the rules\' own union.',
            );
        }

        if ($note['wider'] !== []) {
            $notes[] = new Diagnostic(
                severity: Severity::Info,
                code: 'attribute.body-parameter-narrower',
                message: sprintf(
                    '#[BodyParameter(name: "%s")]%s declares less than the rules accept at %s, and the declaration is what is published — so a value the server accepts there reads as invalid.',
                    $declaration->name,
                    self::on($site),
                    implode(', ', $note['wider']),
                ),
                source: $source,
                routeSignature: $routeSignature,
                help: 'Widen the declared type to what the rules accept, or tighten the rules to what it declares.',
            );
        }

        if ($note['unlisted'] !== []) {
            $notes[] = new Diagnostic(
                severity: Severity::Info,
                code: 'attribute.body-parameter-unlisted',
                message: sprintf(
                    '#[BodyParameter(name: "%s")]%s declares a type that does not list %s, which the rules require — the document publishes it beside the type, but a client built from the type alone has no field to send it in.',
                    $declaration->name,
                    self::on($site),
                    implode(', ', $note['unlisted']),
                ),
                source: $source,
                routeSignature: $routeSignature,
                help: 'Add the member to the declared class, or drop the rule that requires it.',
            );
        }

        return $notes;
    }

    /** Where a type-level declaration was written, as the message names it; empty for the action's bag. */
    private static function on(?string $site): string
    {
        return $site === null ? '' : ' on '.$site;
    }

    /**
     * Whether a declaration's type names a union of components — the one shape a tagged object can be
     * adopted by ({@see AdoptedUnion::namesUnion()}) — read through the conversion that will write it,
     * `$file` being the one the declaration is written in.
     */
    public function namesUnion(BodyParameter $declaration, TypeSchemaConverter $converter, ComponentRegistry $components, ?string $file = null): bool
    {
        if ($declaration->type === null) {
            return false;
        }

        $property = $this->property($declaration, $converter, $file);

        // Read after the declared type is converted, which is what registers the components it names.
        return AdoptedUnion::namesUnion($property, $components->schemas());
    }

    /**
     * The schema one declaration states for the field it names — no shape at all where it names no type,
     * which {@see settle()} reads.
     *
     * @param  list<Diagnostic>  $unusable
     * @param  array{0: string, 1?: Source|null, 2?: string|null}  $at  where the declaration is written
     * @return array<string, mixed>
     */
    private function property(BodyParameter $declaration, TypeSchemaConverter $converter, ?string $file, string $enumNaming = RepresentationPolicy::DEFAULT_ENUM_NAMING, array &$unusable = [], array $at = ['']): array
    {
        $property = $declaration->type !== null
            ? $converter->toSchema($this->types->forFile($file)->parseDeclared($declaration->type))->schema
            : [];

        if ($declaration->enum !== null) {
            $property = ClosedList::over($property, $declaration->enum, $enumNaming, $unusable, $declaration->type, ...$at);
        }

        // After the type keywords, so an explicit format wins over one the type string implied.
        if ($declaration->format !== null) {
            $property['format'] = $declaration->format;
        }
        if ($declaration->description !== null) {
            $property['description'] = $declaration->description;
        }
        if ($declaration->example !== null) {
            $property['example'] = $declaration->example;
        }

        return $property;
    }

    /**
     * Places `$property` at `$segments` under `$node`, creating the containers on the way. Returns null
     * on success, and otherwise what stopped it — leaving `$node` exactly as it found it, because a
     * declaration that documented nothing should not leave a half-built container behind either.
     *
     * @param  array<string, mixed>  $node  the container the first segment is a member of
     * @param  non-empty-list<string>  $segments
     * @param  array<string, mixed>  $property
     * @param  array<string, array<string, mixed>>  $schemas
     * @param  AdoptionNote  $note
     * @param  list<string>  $walked  the segments already descended through, for the refusal
     * @return BodyPathRefusal|null
     */
    private function place(array &$node, array $segments, array $property, BodyParameter $declaration, array $schemas, array &$note, array $walked): ?array
    {
        $required = $declaration->required;
        $segment = $segments[0];
        $rest = array_slice($segments, 1);

        $says = self::cannotCarry($node, $segment === '*' ? 'array' : 'object');
        if ($says !== null) {
            return [
                'container' => $walked === [] ? 'the request body' : '`'.implode('.', $walked).'`',
                'says' => $says,
                'shared' => $says === self::SHARED,
            ];
        }

        if ($segment === '*') {
            /** @var array<string, mixed> $child */
            $child = is_array($node['items'] ?? null) ? $node['items'] : [];

            if ($rest === []) {
                // A `*` leaf describes the element itself, so there is no object to mark it required on.
                $child = self::settle($property, $declaration, is_array($node['items'] ?? null) ? $child : null, $schemas, $note);
            } else {
                $refusal = $this->place($child, $rest, $property, $declaration, $schemas, $note, [...$walked, $segment]);
                if ($refusal !== null) {
                    return $refusal;
                }
            }

            $node['type'] = self::settledTo($node, 'array');
            $node['items'] = $child;

            return null;
        }

        /** @var array<string, mixed> $properties */
        $properties = is_array($node['properties'] ?? null) ? $node['properties'] : [];

        if ($rest !== []) {
            /** @var array<string, mixed> $child */
            $child = is_array($properties[$segment] ?? null) ? $properties[$segment] : [];

            $refusal = $this->place($child, $rest, $property, $declaration, $schemas, $note, [...$walked, $segment]);
            if ($refusal !== null) {
                return $refusal;
            }

            $properties[$segment] = $child;
            $node['type'] = self::settledTo($node, 'object');
            $node['properties'] = $properties;

            return null;
        }

        /** @var array<string, mixed>|null $existing */
        $existing = is_array($properties[$segment] ?? null) ? $properties[$segment] : null;
        $properties[$segment] = self::settle($property, $declaration, $existing, $schemas, $note);
        $node['type'] = self::settledTo($node, 'object');
        $node['properties'] = $properties;

        $existing = is_array($node['required'] ?? null)
            ? array_values(array_filter($node['required'], 'is_string'))
            : [];
        $names = self::withRequired($existing, $segment, $required);

        if ($names === []) {
            unset($node['required']);
        } else {
            $node['required'] = $names;
        }

        return null;
    }

    /**
     * The field one declaration leaves: its statement alone where the body had nothing there — a field it
     * names no type for is documented a string — and otherwise its statement written over what was there,
     * adopting a tagged object the rules split where it can, and noting in `$note` what the author owes
     * an answer.
     *
     * @param  array<string, mixed>  $property
     * @param  array<string, mixed>|null  $existing
     * @param  array<string, array<string, mixed>>  $schemas
     * @param  AdoptionNote  $note
     * @return array<string, mixed>
     */
    private static function settle(array $property, BodyParameter $declaration, ?array $existing, array $schemas, array &$note): array
    {
        $values = ClosedList::values($declaration->enum ?? []);
        if ($values !== []) {
            $found = self::listed($existing ?? []);
            if ($declaration->type === null) {
                // No type is stated, so a list stays one and null is still taken.
                $naming = EnumDecoration::namingOf(is_array($property['anyOf'] ?? null) && is_array($property['anyOf'][0]) ? $property['anyOf'][0] : $property);
                $existing = ClosedList::over($existing ?? [], $values, $naming, $note['unusable'], null, ...$note['at']);
                $property = array_diff_key($property, array_flip(['type', 'anyOf', 'enum', ...EnumDecoration::KEYS]));
            }
            if ($note['unusable'] === [] && array_diff($found, $values) !== []) {
                $note['wider'][] = '`'.$declaration->name.'`';
            }
        }
        if ($existing === null || $existing === []) {
            return $declaration->type === null ? ['type' => 'string'] + $property : $property;
        }

        $adopted = AdoptedUnion::over($property, $existing, $schemas, $declaration->name);
        if ($adopted !== null && $adopted->schema !== null) {
            $note['wider'] = [...$note['wider'], ...$adopted->wider];
            $note['unlisted'] = $adopted->unlisted;

            return $adopted->schema;
        }

        $note['mismatch'] = $adopted?->mismatch;

        return SchemaKeywords::declaredOver($property, $existing);
    }

    /**
     * The values the rules hold a field to, or each item of it where it is a list.
     *
     * @param  array<array-key, mixed>  $schema
     * @return list<string|int|float|bool>
     */
    private static function listed(array $schema): array
    {
        if (is_array($schema['enum'] ?? null)) {
            return array_values(array_filter($schema['enum'], is_scalar(...)));
        }

        // A nullable list is the first branch of two.
        $branches = is_array($schema['anyOf'] ?? null) ? $schema['anyOf'] : [];
        $inner = $schema['items'] ?? $schema['additionalProperties'] ?? $branches[0] ?? null;

        return is_array($inner) ? self::listed($inner) : [];
    }

    /**
     * The container's `type` once a declaration has said which container it is. A member the rules could
     * not decide between arrives here as `["array", "object"]` — Laravel has one word for both — and a
     * declaration naming a key inside it settles that, an attribute outranking the inference and the
     * integration that left it open. It settles ONLY that question: every other word stays, because
     * `null` is not an answer to "array or object" and dropping it would tell a consumer their `null` is
     * invalid when the server takes it.
     *
     * @param  array<string, mixed>  $node
     * @return string|list<string>
     */
    private static function settledTo(array $node, string $kind): string|array
    {
        $declared = $node['type'] ?? null;

        // The kind first, then everything the declaration says nothing about. Both container words drop
        // out of the tail — the kind is back at the head, and its rival is the half now answered.
        $others = array_values(array_filter(
            array_filter(is_array($declared) ? $declared : [$declared], 'is_string'),
            static fn (string $type): bool => $type !== 'array' && $type !== 'object',
        ));

        return $others === [] ? $kind : [$kind, ...$others];
    }

    /**
     * What stops this schema holding a nested member of `$kind`, in the words the refusal quotes — null
     * when nothing does. A schema with no `type` is taken as the container the path says it is: it
     * claims nothing the declaration contradicts.
     *
     * @param  array<string, mixed>  $node
     */
    private static function cannotCarry(array $node, string $kind): ?string
    {
        if (isset($node['$ref'])) {
            return self::SHARED;
        }

        // Drawn from the keyword table rather than listed again here: a schema whose shape is given by
        // a LIST of subschemas has no one branch a nested field belongs in.
        foreach (SchemaKeywords::at(SchemaKeywords::POSITION_SCHEMA_LIST) as $keyword) {
            if (isset($node[$keyword])) {
                return '`'.$keyword.'`';
            }
        }

        $declared = $node['type'] ?? null;
        if ($declared === null) {
            return null;
        }

        $types = array_values(array_filter(is_array($declared) ? $declared : [$declared], 'is_string'));
        if (in_array($kind, $types, true)) {
            return null;
        }

        return $types === [] ? 'something other than an '.$kind : '`'.implode('`/`', $types).'`';
    }

    /**
     * The `required` list once one declaration has had its say about `$name`, order-stable and
     * duplicate-free.
     *
     * The absent argument arrives as `null` and changes nothing: a declaration written to document a
     * TYPE says nothing about whether the server insists on the field, and reading it as "optional"
     * would quietly de-require what the recovered rules proved — a contract a consumer's generated
     * client can build a rejected request from. A written `false` is the opposite: the author's own
     * statement at a layer that outranks the recovery, and it is applied. Both directions can be wrong,
     * and they are not equally wrong — an over-wide body costs a consumer a field they need not have
     * sent, while an over-narrow one marks a request the server accepts as invalid.
     *
     * @param  list<string>  $required
     * @return list<string>
     */
    private static function withRequired(array $required, string $name, ?bool $isRequired): array
    {
        if ($isRequired === null) {
            return $required;
        }

        if (! $isRequired) {
            return array_values(array_filter($required, static fn (string $each): bool => $each !== $name));
        }

        return in_array($name, $required, true) ? $required : [...$required, $name];
    }
}
