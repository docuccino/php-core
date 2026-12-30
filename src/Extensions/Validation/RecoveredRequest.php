<?php

declare(strict_types=1);

namespace Docuccino\Core\Extensions\Validation;

use Docuccino\Attributes\BodyParameter;
use Docuccino\Attributes\QueryParameter;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Draft\SchemaNotes;
use Docuccino\Core\Extensions\Context\AttributeSet;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Schema\ClassAnnotations;
use Docuccino\Core\Extensions\Schema\ClassDeclarations;
use Docuccino\Core\Extensions\Schema\DeclarationFiles;
use Docuccino\Core\Extensions\Schema\DocumentedDescriptions;
use Docuccino\Core\Extensions\Schema\DocumentedExamples;
use Docuccino\Core\Extensions\Schema\MockHints;
use Docuccino\Core\Extensions\Schema\PropertyAnnotations;
use Docuccino\Core\Extensions\Schema\SchemaClassAttributes;
use Docuccino\Core\Extensions\Schema\SchemaIdentity;
use Docuccino\Core\Extensions\Schema\UnusableBodyDeclarations;
use Docuccino\Core\Inference\ClassRef;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Provenance\ClassNames;
use Docuccino\Core\Support\Fqcn;
use Docuccino\Core\TypeGrammar\TypeStringParser;

/**
 * Applies a {@see ValidationSchema} to an operation the one way every request-schema source shares:
 * drain diagnostics, then give body verbs (POST/PUT/PATCH) a request body under the schema's media
 * type and read verbs (GET/HEAD) query parameters. That verb → body-or-query decision is generic OAS
 * assembly, so it lives in core; the adapter's recovery extensions (FormRequest/inline, spatie-Data,
 * laravel-actions) each recover a rule set differently and then converge here, passing only the
 * provenance producer that tells them apart.
 *
 * Hoisting (design §5): a body recovered from a single source class hoists to a `components.schemas`
 * entry the operation `$ref`s — named by class short name or `#[SchemaName]`, deduped so one class
 * across N operations is one component. Two cases stay inline: an inline `validate()`/
 * `Validator::make()` body, which has no class to name honestly, and an OPERATION carrying
 * `#[BodyParameter]`, because that attribute patches individual body properties by reading
 * `schema.properties` — absent on a `$ref` — and dereferencing beats mutating the shared component.
 * Call-site partials (`include`/`exclude`/`only`/`except`) shape the response via query parameters,
 * not the body, so they never force it inline.
 *
 * A `#[BodyParameter]` written on the request TYPE is the other half of that attribute and does NOT
 * force the body inline: it says the same thing about every operation that accepts the type, so the
 * component is where it belongs and {@see withDeclarations()} writes it there, before the hoist. Which
 * matters to the CONSUMER rather than to the author — a named component is what a client generator
 * turns into a named type, and restating a fact about the type per action used to cost them the type on
 * every action that said it, plus any agreement between two operations that accept the same shape.
 */
final class RecoveredRequest
{
    private const READ_VERBS = ['get', 'head'];

    public function __construct(
        private readonly DeclaredBodyFields $fields = new DeclaredBodyFields(new TypeStringParser),
    ) {}

    /**
     * Whether this context's verb sends recovered rules to a request BODY rather than to query
     * parameters — the same reading {@see apply()} branches on, asked from outside so nothing else has
     * to list the verbs a second time. A guard that recognised a different set from the write it guards
     * is a hole, and a declaration about a body is only about anything at all where a body is written.
     */
    public static function documentsBody(RouteContext $context): bool
    {
        return ! in_array($context->httpMethod(), self::READ_VERBS, true);
    }

    /**
     * Whether a body recovered for this route may publish its tagged objects as unions ({@see TaggedBranches})
     * — a body verb, and either a component for each branch to be named after (a source class, and no
     * operation-level `#[BodyParameter]` patching the body inline) or a declaration that may adopt one
     * ({@see AdoptedUnion}), which an operation-level one is. A recoverer asks before it splits a rule set,
     * so where the answer is no the rules stay as they were; an object neither named nor adopted is put
     * back exactly as it reads with no partition proved.
     */
    public static function publishesVariants(RouteContext $context, ?string $sourceClass): bool
    {
        return self::documentsBody($context) && ($sourceClass !== null || self::deviates($context));
    }

    /**
     * The class this route's body is lifted to a component for, or null where it stays inline: a body
     * verb, a source class, and no operation-level `#[BodyParameter]` patching it ({@see deviates()}).
     * The one reading of that decision — the hoist, the tagged branches named after it, and the reports
     * owed where it is NOT made all ask here, so none can disagree with the component actually minted.
     */
    private static function hoistedClass(RouteContext $context, ?string $sourceClass): ?string
    {
        return self::documentsBody($context) && ! self::deviates($context) ? $sourceClass : null;
    }

    /**
     * Drain the schema's diagnostics, declare that the operation validates its input, and write the
     * schema as a request body (write verbs) or query parameters (read verbs), attributed to
     * `integration:<producer>`. Pass the single class the body was
     * recovered from as `$sourceClass` so it can hoist; null (an inline `validate()`) stays inline.
     *
     * `$keys` maps a PHP property name to the key the REQUEST accepts it under, for a source class
     * whose wire names are remapped. Only the caller knows that mapping — it is the vendor package's
     * own, and an input name is not an output name — so a caller that has one owes it here, or a
     * declaration written on the property will be looked for under a key the body doesn't publish.
     *
     * @param  array<string, string>  $keys
     */
    public function apply(OperationDraft $operation, RouteContext $context, ValidationSchema $result, string $producer, ?string $sourceClass = null, array $keys = []): void
    {
        foreach ($result->diagnostics as $diagnostic) {
            $context->components->addDiagnostic($diagnostic);
        }

        [$result, $declaredRequired, $held] = $this->withDeclarations($result, $context, $sourceClass, $keys);

        $contribution = Contribution::integration($producer, $context->actionSource());

        // Recorded before the verb splits: the server validates either way, and a read verb's query
        // parameters are no evidence of it, since other integrations write those without validating.
        $operation->declareValidatesInput();

        if (! self::documentsBody($context)) {
            $this->applyQueryParameters($operation, $result->withoutVariants(), $contribution);

            return;
        }

        $this->applyRequestBody($operation, $context, $result, $contribution, $sourceClass, $declaredRequired, $held);
    }

    /**
     * The schema with everything the source class declares about its fields written onto it: the
     * docblock layer (a property's summary and `@example`), then the attribute layer over it, then
     * whatever `#[Mock]` the class states.
     *
     * A class that describes itself with `#[Description]` describes this body too, the way it describes
     * any component the hoist lifts — this one is assembled here rather than there, so it is written here.
     *
     * A validated field is named by its RULES, not by the property behind it, so none of this arrives
     * with the schema — it has to be matched back on afterwards, which is the whole reason a docblock
     * written on an input DTO used to reach the response side and not the request side. The order is
     * the precedence: docblock 30, then attribute 40 over it. `#[Mock]` is read class-level, since a
     * rule-named field has no property to hang it on.
     *
     * The class file is recorded as a dependency because adding any of these has to invalidate, and the
     * metadata's own files with it — inheritance answers a docblock as readily as an attribute.
     *
     * Every one of these reads a PROPERTY and writes to a published key, so `$keys` travels through all
     * four: a remapped field is the case where the two names differ, and looking under the wrong one
     * loses the declaration silently.
     *
     * Returns the schema plus whether a declaration proved the BODY is required. A field a declaration
     * marks required deep inside the body makes the body itself required, and only the root schema's
     * `required` list is read for that — so a nested one has to travel out here or the document says a
     * body carrying a required member may be left off entirely.
     *
     * The type's declarations at or under a tagged object a declaration may adopt are HELD for the body to
     * write once that object is split ({@see TaggedBranches::adoptable()}), and returned for it; the merged
     * reading gets them now, for an object put back to read as it would with none held.
     *
     * @param  array<string, string>  $keys
     * @return array{0: ValidationSchema, 1: bool, 2: list<BodyParameter>}
     */
    private function withDeclarations(ValidationSchema $result, RouteContext $context, ?string $sourceClass, array $keys): array
    {
        if ($sourceClass === null) {
            return [$result, false, []];
        }

        $context->recordDependencyFiles(DeclarationFiles::of($sourceClass));
        $this->observe($sourceClass, $context);

        $adopted = $this->adoptedPaths($context, $result, $sourceClass);
        $held = array_values(array_filter(
            self::declaredOn($sourceClass, $context)[0],
            static fn (BodyParameter $declaration): bool => self::underAny($declaration->name, $adopted),
        ));

        [$schema, $declaredRequired, $diagnostics] = $this->declared($result->schema, $context, $sourceClass, $keys, $adopted);

        foreach ([...$diagnostics, ...$this->unread($sourceClass, $context)] as $diagnostic) {
            $context->components->addDiagnostic($diagnostic);
        }

        // The merged reading gets the same declarations, for an object whose variants the body gives up to
        // read exactly as it would with none proved. Its notes are about the same declarations on the same
        // keys, so the ones above already said them.
        $merged = $result->variants === [] ? [] : $this->declared($result->merged, $context, $sourceClass, $keys)[0];

        return [new ValidationSchema($schema, $result->mediaType, variants: $result->variants, merged: $merged), $declaredRequired, $held];
    }

    /**
     * The paths of the tagged objects a `#[BodyParameter]` on this route names as a union of components — on
     * the action or on the request type — which are split in place for it to adopt
     * ({@see TaggedBranches::adoptable()}). A declaration naming anything else adopts nothing, so the object
     * it names keeps its own union, named as it would be with no declaration at all.
     *
     * @return list<string>
     */
    private function adoptedPaths(RouteContext $context, ValidationSchema $result, ?string $sourceClass): array
    {
        if ($result->variants === [] || ! self::documentsBody($context)) {
            return [];
        }

        $onType = self::declaredOn($sourceClass, $context)[0];
        $written = self::writtenOn($sourceClass, $onType);
        $names = [];
        foreach ([...$context->attributes->all(BodyParameter::class), ...$onType] as $declaration) {
            $file = $context->attributes->fileOf($declaration) ?? $written->fileOf($declaration);
            // Converted only where it names an object it could adopt, so no other declaration is read twice.
            if (TaggedBranches::adoptable($result->variants, [$declaration->name]) !== [] && $this->fields->namesUnion($declaration, $context->requestConverter(), $context->components, $file)) {
                $names[] = $declaration->name;
            }
        }

        return TaggedBranches::adoptable($result->variants, $names);
    }

    /**
     * Whether a declared name is at or under one of the paths.
     *
     * @param  list<string>  $paths
     */
    private static function underAny(string $name, array $paths): bool
    {
        if (! FieldPath::isWellFormed($name)) {
            return false;
        }

        foreach ($paths as $path) {
            if (FieldPath::isAtOrUnder($name, $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * One schema with the source class's declarations written onto it ({@see withDeclarations()}), whether
     * one proved the body required, and the notes the declarations raised.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, string>  $keys
     * @param  list<string>  $held  the paths whose declarations wait for the split ({@see withDeclarations()})
     * @return array{0: array<string, mixed>, 1: bool, 2: list<Diagnostic>}
     */
    private function declared(array $schema, RouteContext $context, string $sourceClass, array $keys, array $held = []): array
    {
        $metadata = $context->engine->classMetadata(new ClassRef($sourceClass));
        $context->recordDependencyFiles($metadata->dependencyFiles);

        $schema = ClassAnnotations::applyTo($context->converter(), $schema, $sourceClass);
        $schema = DocumentedDescriptions::applyTo($schema, $metadata->properties, $keys);
        $schema = DocumentedExamples::applyTo($context->converter(), $schema, $sourceClass, $metadata->properties, $keys);

        [$schema, $diagnostics] = PropertyAnnotations::apply($schema, $sourceClass, $keys);
        [$schema, $hintDiagnostics] = MockHints::apply($schema, $sourceClass, $keys);

        [$declarations, $unreadable] = self::declaredOn($sourceClass, $context);
        [$schema, $declaredRequired, $fieldDiagnostics] = $this->fields->apply(
            $schema,
            array_values(array_filter($declarations, static fn (BodyParameter $declaration): bool => ! self::underAny($declaration->name, $held))),
            $context->requestConverter(),
            ClassNames::publishable($sourceClass),
            components: $context->components,
            written: self::writtenOn($sourceClass, $declarations),
        );

        return [$schema, $declaredRequired, [...$diagnostics, ...$hintDiagnostics, ...$unreadable, ...$fieldDiagnostics]];
    }

    /**
     * The `#[BodyParameter]` declarations a request source class writes about ITSELF — the type-level
     * half of the attribute, read here so every recoverer that converges on this class gets it at once
     * rather than one vendor integration's DTOs getting it and resources, models and Form Requests not.
     *
     * Three things make the list empty, and each is a decision rather than a shortcut:
     *
     * - no class, so there is no type anything could be declared about;
     * - a read verb, where the same rules become QUERY parameters ({@see documentsBody()}) and a
     *   declaration about a body reaches nothing — which {@see UnusableBodyDeclarations} reports;
     * - the source class IS the route's action, where ONE declaration site serves both roles and the
     *   route attribute bag already reads it. The defect this reads for is a declaration on a class the
     *   bag never sees, which is exactly a source class that is not the action.
     *
     * What it reads on the class is {@see ClassDeclarations}'s: the class's own declarations, and one
     * whose constructor rejects its arguments read as absent and handed back as a report — which the one
     * caller that writes the declarations, {@see declared()}, raises. The report stands at a read verb
     * too: a declaration PHP cannot build is broken at every verb, and a type bound only to read routes
     * is otherwise the one place it is never said.
     *
     * @return array{0: list<BodyParameter>, 1: list<Diagnostic>}
     */
    public static function declaredOn(?string $sourceClass, RouteContext $context): array
    {
        if ($sourceClass === null || $sourceClass === $context->actionRef->class) {
            return [[], []];
        }

        [$declared, $unreadable] = ClassDeclarations::of($sourceClass, BodyParameter::class);

        return [self::documentsBody($context) ? $declared : [], $unreadable];
    }

    /**
     * The type's own declarations with the file they are written in, which is the class's: PHP does not
     * inherit a class attribute, so none of them can come from a parent.
     *
     * @param  list<BodyParameter>  $declarations
     */
    private static function writtenOn(?string $sourceClass, array $declarations): AttributeSet
    {
        $file = DeclarationFiles::of($sourceClass)[0] ?? null;
        $set = new AttributeSet;
        foreach ($declarations as $declaration) {
            $set->add($declaration, file: $file);
        }

        return $set;
    }

    /**
     * Everything the author already declared about the fields this route's rules become, read at the
     * layer those rules land in — `#[BodyParameter]` for a body, `#[QueryParameter]` for a read verb's
     * query parameters. Composed here, not per caller: a body is declared in two places, so a caller
     * reading one and not the other cannot exist.
     */
    public static function declaredFields(RouteContext $context, ?string $sourceClass): DeclaredFields
    {
        if (! self::documentsBody($context)) {
            return DeclaredFields::inQuery($context->attributes->all(QueryParameter::class));
        }

        // The unreadable ones are {@see declared()}'s to report, where they are written.
        [$declared] = self::declaredOn($sourceClass, $context);

        return DeclaredFields::inBody([...$context->attributes->all(BodyParameter::class), ...$declared]);
    }

    /**
     * Where this route's rules land, worded as a diagnostic names it — the same verb reading
     * {@see apply()} branches on, so a note cannot point at a part of the document the rules never
     * reached.
     */
    public static function destination(RouteContext $context): string
    {
        return self::documentsBody($context) ? 'the request schema' : 'the query parameters';
    }

    /**
     * What the source class declares that nothing reads on a type ({@see SchemaClassAttributes}), and
     * a `#[SchemaName]`/`#[SchemaId]` PHP cannot construct on a body that mints no component — reported
     * here because this is the one place a class is known to be a request TYPE and not the action, which
     * is the whole difference between a declaration the route bag reads and one it never sees.
     *
     * @return list<Diagnostic>
     */
    private function unread(string $sourceClass, RouteContext $context): array
    {
        if ($sourceClass === $context->actionRef->class) {
            return [];
        }

        // Where the body is not hoisted the component's name and identity are never read, so one PHP
        // cannot construct is said here or nowhere; where it is, reading it fails the build loudly.
        $unminted = self::hoistedClass($context, $sourceClass) === null ? SchemaIdentity::unreadable($sourceClass) : [];

        return [...SchemaClassAttributes::unread($sourceClass), ...$unminted];
    }

    /**
     * Record what this route saw about the type's `#[BodyParameter]` — read here, or read at a verb
     * that documents no body ({@see UnusableBodyDeclarations}). The verdict is the document's to reach,
     * so only the observation is made here.
     *
     * The same stand-down {@see unread()} takes for a source class that IS the action: one declaration
     * site serves both roles there, and the route attribute bag reads it whatever the verb.
     */
    private function observe(string $sourceClass, RouteContext $context): void
    {
        if ($sourceClass === $context->actionRef->class) {
            return;
        }

        UnusableBodyDeclarations::observe($context, $sourceClass, self::documentsBody($context));
    }

    /**
     * @param  list<BodyParameter>  $held  the type's declarations that wait for the split ({@see withDeclarations()})
     */
    private function applyRequestBody(OperationDraft $operation, RouteContext $context, ValidationSchema $result, Contribution $contribution, ?string $sourceClass, bool $declaredRequired, array $held): void
    {
        [$schema, $variants] = $this->bodySchema($context, $result, $sourceClass);

        if ($held !== [] && $sourceClass !== null) {
            [$schema, $heldRequired, $diagnostics] = $this->fields->apply(
                $schema,
                $held,
                $context->requestConverter(),
                ClassNames::publishable($sourceClass),
                components: $context->components,
                written: self::writtenOn($sourceClass, $held),
            );
            $declaredRequired = $declaredRequired || $heldRequired;
            foreach ($diagnostics as $diagnostic) {
                $context->components->addDiagnostic($diagnostic);
            }
        }

        $required = $declaredRequired
            || (is_array($schema['required'] ?? null) && $schema['required'] !== [])
            || self::tagsBody($variants);

        $class = self::hoistedClass($context, $sourceClass);
        if ($class !== null) {
            $schema = $this->hoisted($context, $schema, $class);
        }

        $body = ['content' => [$result->mediaType => ['schema' => $schema]]];
        if ($required) {
            $body = ['required' => true] + $body;
        }

        $operation->set('requestBody', $body, $contribution);
    }

    /**
     * The body's schema with its tagged objects published as unions where it names a component for each
     * branch ({@see TaggedBranches}), split in place where a declaration may adopt one, and the variants it
     * published; the merged reading and none elsewhere.
     *
     * @return array{0: array<string, mixed>, 1: list<TaggedVariants>}
     */
    private function bodySchema(RouteContext $context, ValidationSchema $result, ?string $sourceClass): array
    {
        $class = self::hoistedClass($context, $sourceClass);
        $adopted = $this->adoptedPaths($context, $result, $sourceClass);
        if ($result->variants === [] || ($class === null && $adopted === [])) {
            return [$result->withoutVariants()->schema, []];
        }

        [$name, $id] = $class === null ? [null, ''] : self::component($class);

        return TaggedBranches::apply($result->schema, $result->merged, $result->variants, $context->components, $name, $id, $adopted);
    }

    /**
     * A `$ref` to the body hoisted as a component, for a body that came from a single source class and an
     * operation that doesn't deviate from the class-derived schema.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function hoisted(RouteContext $context, array $schema, string $sourceClass): array
    {
        [$name, $id] = self::component($sourceClass);

        return $context->components->reference($name, $schema, $id);
    }

    /**
     * The body component's name and identity.
     *
     * @return array{0: string, 1: string}
     */
    private static function component(string $sourceClass): array
    {
        // A request-scoped diff identity, distinct from the response side's `sch:<FQCN>`, so a class used
        // on both sides never dedupes a rules-shape into a property-shape by identity alone —
        // structurally-equal shapes still collapse via the registry's structural dedupe. It honours
        // `#[SchemaId]` like the response side does, so a pinned class stays rename-stable on both.
        return [SchemaIdentity::name($sourceClass) ?? Fqcn::short($sourceClass), SchemaIdentity::publishedId($sourceClass, 'request')];
    }

    /**
     * Whether the body itself is tagged, which every request it accepts then sends the tag in.
     *
     * @param  list<TaggedVariants>  $variants
     */
    private static function tagsBody(array $variants): bool
    {
        foreach ($variants as $variant) {
            if ($variant->path === '' && ! $variant->admitsEmpty) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an OPERATION's own `#[BodyParameter]` patches this body — which forces it inline; see the
     * class header. The bag holds what the route's action and its controller class declare, never what
     * the request type does, so a type-level declaration cannot reach here and does not deviate: it is
     * already in the component every operation `$ref`s.
     */
    private static function deviates(RouteContext $context): bool
    {
        return $context->attributes->all(BodyParameter::class) !== [];
    }

    private function applyQueryParameters(OperationDraft $operation, ValidationSchema $result, Contribution $contribution): void
    {
        $members = new DeepObjectMembers($operation);

        foreach (self::queryLeaves($result->schema, []) as [$name, $schema, $required]) {
            // What the rules enforce goes beneath whatever description wins, so an author's own prose
            // for the parameter keeps it.
            [$schema, $note] = SchemaNotes::take($schema);

            // A hint or a fact is an x-docuccino member, not a schema keyword — it travels on the draft
            // rather than through the guard, which would publish it as a keyword of that name.
            $docuccino = $schema['x-docuccino'] ?? null;
            unset($schema['x-docuccino']);
            /** @var array<string, mixed>|null $mock */
            $mock = is_array($docuccino) && is_array($docuccino['mock'] ?? null) ? $docuccino['mock'] : null;
            $facts = is_array($docuccino) && is_array($docuccino['facts'] ?? null) ? $docuccino['facts'] : [];

            $member = $members->schemaFor($name);
            if ($member !== null) {
                // The container already publishes this value, so a parameter beside it would be the
                // same value twice; description and requiredness belong where it lands. No `false` is
                // stated: these rules name only the keys they validate.
                $members->stateRequired($name, $required ? true : null);
                if ($mock !== null) {
                    $member->assignMock($mock);
                }
                foreach ($facts as $key => $fact) {
                    $member->setDocuccinoFact((string) $key, $fact);
                }
                if ($note !== null) {
                    $member->declareDescriptionNote($note, $contribution);
                }

                foreach ($schema as $keyword => $value) {
                    $member->set((string) $keyword, $value, $contribution);
                }

                continue;
            }

            $parameter = $operation->parameter('query', $name);
            $parameter->setRequired($required, $contribution);
            if ($mock !== null) {
                $parameter->schema()->assignMock($mock);
            }
            foreach ($facts as $key => $fact) {
                $parameter->schema()->setDocuccinoFact((string) $key, $fact);
            }

            $description = $schema['description'] ?? null;
            if (is_string($description)) {
                $parameter->setDescription($description, $contribution);
                unset($schema['description']);
            }
            if ($note !== null) {
                $parameter->declareDescriptionNote($note, $contribution);
            }

            // A container can't be named as a bracketed leaf, so it has to say on the parameter itself
            // that its members are bracketed — form (the query default) would document `?id=` for what is
            // really `?items[0][id]=`.
            if (self::isContainer($schema)) {
                $parameter->set('style', 'deepObject', $contribution);
                $parameter->set('explode', true, $contribution);
            }

            foreach ($schema as $keyword => $value) {
                $parameter->schema()->set((string) $keyword, $value, $contribution);
            }
        }

        $members->flush($contribution);
    }

    /**
     * The query parameters an object schema flattens to, as `[name, schema, required]`. A nested field is
     * a bracketed leaf, because `filter.radius_lat` in validator syntax IS `filter[radius_lat]` on the
     * wire — which also puts it on the same parameter identity a bracketing integration writes, so the
     * two merge instead of duplicating. The bracketing is {@see FieldPath::toQueryName()}'s, so a guard
     * reads exactly the names written here; under a deepObject representation the leaf is a container
     * member and {@see DeepObjectMembers} places it.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  list<string>  $prefix  the segments already descended through
     * @return list<array{0: string, 1: array<array-key, mixed>, 2: bool}>
     */
    private static function queryLeaves(array $schema, array $prefix): array
    {
        $properties = $schema['properties'] ?? null;
        if (! is_array($properties)) {
            return [];
        }

        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];

        $leaves = [];
        foreach ($properties as $key => $child) {
            if (! is_array($child)) {
                continue;
            }

            $key = (string) $key;
            $path = [...$prefix, $key];

            $members = $child['properties'] ?? null;
            if (is_array($members) && $members !== []) {
                foreach (self::queryLeaves($child, $path) as $leaf) {
                    $leaves[] = $leaf;
                }

                continue;
            }

            $leaves[] = [FieldPath::toQueryName($path), $child, in_array($key, $required, true)];
        }

        return $leaves;
    }

    /**
     * Whether a schema describes a structure whose members ride in the query string as brackets.
     *
     * @param  array<array-key, mixed>  $schema
     */
    private static function isContainer(array $schema): bool
    {
        if (isset($schema['properties']) || isset($schema['items'])) {
            return true;
        }

        $type = $schema['type'] ?? null;
        $types = is_array($type) ? $type : [$type];

        return in_array('object', $types, true) || in_array('array', $types, true);
    }
}
