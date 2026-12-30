<?php

declare(strict_types=1);

namespace Docuccino\Core\Links;

use Docuccino\Core\Extensions\Context\DocumentContext;
use Docuccino\Core\Extensions\Contracts\DocumentTransformer;
use Docuccino\Core\Extensions\Contracts\RouteNoteCollector;
use Docuccino\Core\Extensions\Document\UirDocumentDraft;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;

/**
 * Joins what each operation recorded about its links ({@see OperationLinks}) into response `links`, through
 * {@see ResponseLinks}. The notes ride the fragment and the join does not, so a warm build writes the links a cold
 * one does.
 *
 * It reads the document that will be emitted, so a transformer that takes operations or members away declares
 * itself `before` this one. A member renamed by then ({@see RenamedMembers}) is no member to link on at all: the
 * document may give its name to another field, which the pointer would read as if it were the same one.
 *
 * @internal
 */
#[ExtensionOrder(priority: Priorities::LATE)]
final class ResponseLinkAssembly implements DocumentTransformer, RouteNoteCollector
{
    /** @var array<string, list<string>> signature → the facts its routes recorded */
    private array $recorded = [];

    public function __construct(private readonly ?RenamedMembers $renamed = null) {}

    public function channel(): string
    {
        return OperationLinks::CHANNEL;
    }

    public function forget(): void
    {
        $this->recorded = [];
    }

    public function collect(string $key, array $values): void
    {
        foreach ($values as $value) {
            $this->recorded[$key][] = $value;
        }
    }

    public function transform(UirDocumentDraft $document, DocumentContext $context): void
    {
        if ($this->recorded === []) {
            return;
        }

        $renamed = $this->renamed?->of($context->config) ?? [];
        $facts = [];
        foreach ($this->recorded as $signature => $values) {
            $facts[$signature] = self::merged(array_map(OperationLinks::fromJson(...), $values), $renamed);
        }

        [$doc, $diagnostics] = ResponseLinks::write($document->toArray(), $facts);

        foreach ($diagnostics as $diagnostic) {
            $context->report($diagnostic);
        }

        $document->replace($doc);
    }

    /**
     * One operation's facts from the notes its routes left — more than one where two routes share a
     * method and path, which the assembly has already reported as a contested slot.
     *
     * @param  list<OperationLinks>  $notes
     * @param  array<string, array<string, true>>  $renamed
     */
    private static function merged(array $notes, array $renamed): OperationLinks
    {
        $takes = $gives = $declared = $unreadable = [];

        foreach ($notes as $note) {
            $takes += $note->takes;
            array_push($gives, ...array_filter($note->gives, static fn (BodyGive $give): bool => ! isset($renamed[$give->body][$give->member()])));
            array_push($declared, ...$note->declared);
            array_push($unreadable, ...$note->unreadable);
        }

        return new OperationLinks($takes, $gives, $declared, $unreadable);
    }
}
