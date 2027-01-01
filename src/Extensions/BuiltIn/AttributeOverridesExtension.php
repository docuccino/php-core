<?php

declare(strict_types=1);

namespace Docuccino\Core\Extensions\BuiltIn;

use Docuccino\Attributes\DeprecatedOperation;
use Docuccino\Attributes\Description;
use Docuccino\Attributes\Group;
use Docuccino\Attributes\Internal;
use Docuccino\Attributes\OperationId;
use Docuccino\Attributes\Summary;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Draft\DeprecationNote;
use Docuccino\Core\Draft\DescriptionAppender;
use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Context\TagMapperKeying;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Facts\OperationFact;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Support\ConfinedPath;
use Docuccino\Core\Support\Fqcn;
use Docuccino\Core\Support\LineEndings;
use Docuccino\Core\Support\RouteOperationId;

/**
 * The overrides layer: docblock summary/description (docblock precedence), then the operation
 * attributes (attribute precedence) — `#[OperationId]` over the default route-name strategy,
 * `#[Group]` → tags, `#[DeprecatedOperation]` (flag, plus its reason as a description paragraph),
 * `#[Internal]` → `x-internal`, and `#[Summary]` / `#[Description]` over whatever the docblock said.
 *
 * The last pair exist because one docblock serves two readers. Prose written for whoever maintains
 * the action is not prose an API consumer can use, and until these there was no way to say the second
 * thing without deleting the first.
 *
 * `#[Description(request: true)]` is the same attribute pointed at the request body instead, which is a
 * fact about this operation's use of the body rather than about the type behind it.
 */
final class AttributeOverridesExtension implements OperationExtension
{
    public function __construct(
        private readonly string $basePath,
    ) {}

    public function phase(): OperationPhase
    {
        return OperationPhase::Overrides;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        // Either spelling can carry a reason, and the attribute outranks the docblock exactly as it does
        // for the flag. A reason is prose for the consumer, so it joins the description rather than
        // being stated on its own — see withReason() for why it travels with each description.
        $attributeDeprecation = $context->attributes->first(DeprecatedOperation::class);
        $attributeReason = DeprecationNote::paragraph($attributeDeprecation?->reason);
        $docblockReason = DeprecationNote::paragraph($context->deprecationReason);

        $this->state($operation, new OperationFact(
            Contribution::docblock(),
            summary: $context->summary,
            description: $attributeReason === null && $docblockReason !== null
                ? DescriptionAppender::joined($context->description, $docblockReason)
                : $context->description,
            deprecated: $context->deprecated ? true : null,
        ));

        // Default operationId from the representation policy, at fallback precedence so
        // #[OperationId] still wins.
        $shared = $this->sharedOperationId($context);
        $this->state($operation, new OperationFact(
            Contribution::fallback(),
            operationId: RouteOperationId::forRoute($context->route, $context->httpMethod(), $shared),
            routeOperationId: RouteOperationId::keptByAnother($context->route, $context->httpMethod(), $shared),
        ));

        $attribute = Contribution::attribute($context->actionSource());
        $operationId = $context->attributes->first(OperationId::class);
        $tags = $this->tags($context);

        $this->state($operation, new OperationFact(
            $attribute,
            operationId: $operationId === null ? null : RouteOperationId::forRoute($context->route, $context->httpMethod(), $operationId->id),
            tags: $tags === [] ? null : $tags,
            deprecated: $attributeDeprecation === null ? null : true,
            internal: $context->attributes->has(Internal::class) ? true : null,
            routeOperationId: RouteOperationId::keptByAnother($context->route, $context->httpMethod(), $operationId?->id),
        ));

        [$describedOperation, $describedRequest] = $this->partitionDescriptions($context);

        $description = $describedOperation === null ? null : $this->describedText($context, $describedOperation);

        $this->state($operation, new OperationFact(
            $attribute,
            summary: $context->attributes->first(Summary::class)?->text,
            description: $this->withReason($operation, $description, $attributeReason ?? $docblockReason, $attributeReason),
            requestDescription: $describedRequest === null ? null : $this->requestDescription($operation, $context, $describedRequest),
        ));
    }

    private function state(OperationDraft $operation, OperationFact $fact): void
    {
        if (! $fact->saysNothing()) {
            $operation->state($fact);
        }
    }

    /**
     * The `#[Description]` declarations that describe the operation and the request body, most specific
     * of each first — the attribute set already orders method-level ahead of class-level, so the head of
     * each partition is the one that wins.
     *
     * @return array{0: Description|null, 1: Description|null}
     */
    private function partitionDescriptions(RouteContext $context): array
    {
        $operation = null;
        $request = null;

        foreach ($context->attributes->all(Description::class) as $described) {
            if ($described->request) {
                $request ??= $described;

                continue;
            }

            $operation ??= $described;
        }

        return [$operation, $request];
    }

    /**
     * The `requestBody.description`, or null where there is none to publish: prose about how to fill THIS operation's body in, which is a
     * different fact from the schema's own description, which a class-level declaration writes — that
     * one says what the type IS, and every operation sharing the component reads it.
     *
     * A declaration written on the ACTION with no body to describe is reported rather than dropped: it
     * is the same mistake as a `#[Description]` that says nothing certain, and lands in the same channel.
     */
    private function requestDescription(OperationDraft $operation, RouteContext $context, Description $described): ?string
    {
        $text = $this->describedText($context, $described);
        if ($text === null) {
            return null;
        }

        // Every requestBody producer runs in OperationPhase::Request, ahead of this extension's
        // Overrides phase, so by now the field is settled whatever DefaultExtensions::all() lists first.
        if (is_array($operation->resolvedField('requestBody'))) {
            return $text;
        }

        // Reported only where the author is standing: one declaration on a CONTROLLER covers every
        // action under it, so a report per bodyless action fires where there is nothing to do.
        if (! in_array($described, $context->attributes->direct(Description::class), true)) {
            return null;
        }

        $this->report(
            $context,
            Severity::Warning,
            'attribute.description-unusable',
            'A #[Description(request: true)] here describes a request body, and this operation documents none; the description was not documented.',
            'Document the body first — validation rules, a request DTO or #[BodyParameter] — or drop `request:` to describe the operation itself.',
        );

        return null;
    }

    /**
     * The attribute layer's description with the deprecation reason folded in, or null where it has none.
     *
     * A patch is shadowed by an earlier one at its own layer, so a reason cannot be appended after
     * `#[Description]` has been stated — it travels WITH it. Where there is no `#[Description]`, an
     * attribute-borne reason still joins the docblock layer's description here; a docblock-borne one
     * already joined that and needs nothing more.
     */
    private function withReason(OperationDraft $operation, ?string $description, ?string $reason, ?string $attributeReason): ?string
    {
        if ($description !== null) {
            return $reason === null ? $description : DescriptionAppender::joined($description, $reason);
        }

        if ($attributeReason === null) {
            return null;
        }

        $stated = $operation->resolvedField('description');

        return DescriptionAppender::joined(is_string($stated) ? $stated : null, $attributeReason);
    }

    /**
     * The prose one `#[Description]` states: inline `text:`, or the markdown file `file:` names. Exactly
     * one of them says something, so a declaration carrying both or neither is diagnosed and states
     * nothing — picking one would document prose the author never chose. The report names which slot
     * the declaration was aimed at, since an action may carry one of each.
     */
    private function describedText(RouteContext $context, Description $description): ?string
    {
        if (($description->text === null) === ($description->file === null)) {
            $this->report($context, Severity::Warning, 'attribute.description-unusable', sprintf(
                'A %s here carries %s; the description was not documented.',
                $description->request ? '#[Description(request: true)]' : '#[Description]',
                $description->text === null ? 'neither `text:` nor `file:`' : 'both `text:` and `file:`',
            ), 'One of `text:` (inline prose) or `file:` (a markdown file under the application root) per declaration.');

            return null;
        }

        return $description->file !== null
            ? $this->describedFile($context, $description->file)
            : $description->text;
    }

    /**
     * Load the markdown file `#[Description(file: …)]` names, confined to the app base path: a path
     * escaping the base is rejected with an error diagnostic and never read. The resolved path joins
     * the route's dependencies whether or not the read worked, so a file that isn't there yet still
     * rebuilds this route when it appears — an absent file hashes to nothing, and gaining contents is
     * a change like any other.
     */
    private function describedFile(RouteContext $context, string $path): ?string
    {
        $resolved = ConfinedPath::resolve($this->basePath, $path);
        if ($resolved === null) {
            $this->report($context, Severity::Error, 'description-file.escapes-base-path', sprintf(
                '#[Description] file "%s" does not name a path inside the application and was rejected.',
                $path,
            ), ConfinedPath::FILE_ESCAPED_HELP);

            return null;
        }

        $context->dependencies()->addFile($resolved);

        $contents = @file_get_contents($resolved);
        if ($contents === false) {
            $this->report($context, Severity::Warning, 'description-file.missing', sprintf(
                '#[Description] file "%s" could not be read; the description was not documented.',
                $path,
            ), ConfinedPath::FILE_MISSING_HELP);

            return null;
        }

        return rtrim(LineEndings::normalize($contents), "\n");
    }

    private function report(RouteContext $context, Severity $severity, string $code, string $message, string $help): void
    {
        $context->components->addDiagnostic(new Diagnostic(
            severity: $severity,
            code: $code,
            message: $message,
            source: $context->actionSource(),
            help: $help,
        ));
    }

    /**
     * The name the representation policy gives every method of the route: `route-name` uses the route's name,
     * `controller-method` builds `{ShortController}@{method}`.
     *
     * Neither source is always there — an unnamed route is the ordinary case in a Laravel
     * application, and a closure route has no class — and publishing nothing does not leave the
     * consumer without a method name, it leaves them with whatever name their generator invents,
     * which differs between generators. So whichever strategy is in force, a source that cannot
     * answer falls through to {@see RouteOperationId}, which mints one from the operation's own
     * method and path.
     */
    private function sharedOperationId(RouteContext $context): ?string
    {
        if ($context->representation()->operationId === 'controller-method') {
            $class = $context->actionRef->class;

            if ($class !== null) {
                return Fqcn::short($class).'@'.$context->actionRef->method;
            }
        } elseif ($context->route->name !== null && $context->route->name !== '') {
            return $context->route->name;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function tags(RouteContext $context): array
    {
        $tags = [];
        foreach ($context->attributes->all(Group::class) as $group) {
            $mapped = $context->document->mapTag($group->name);
            if (! in_array($mapped, $tags, true)) {
                $tags[] = $mapped;
            }
        }

        if ($tags !== []) {
            // A configured mapper answered, so its files key this fragment ({@see TagMapperKeying}).
            TagMapperKeying::record($context->dependencies(), $context->document);

            return $tags;
        }

        // No #[Group]: the document's default strategy decides, and the assembler re-derives the same
        // answer to spot two controllers landing on one tag — so the rule lives there, once.
        $default = $context->document->defaultTag($context->actionRef->class);

        if ($default !== null) {
            // A derived tag went through the mapper too — a null default is the one answer that did not.
            TagMapperKeying::record($context->dependencies(), $context->document);
        }

        return $default === null ? [] : [$default];
    }
}
