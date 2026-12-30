<?php

declare(strict_types=1);

namespace Docuccino\Core\Pipeline;

use Closure;
use Docuccino\Core\Content\CompiledContent;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\DiagnosticCollector;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Document\UirDocument;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Contracts\DocumentTransformer;
use Docuccino\Core\Extensions\Contracts\RouteNoteCollector;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Identity\IdentityGenerator;
use Docuccino\Core\Overlay\OverlayDocument;
use Docuccino\Core\SpecValidation\Finding;
use Docuccino\Core\SpecValidation\Validator;

/**
 * Makes the finished document out of what was found in an application and the document's own settings: assembles
 * it, applies overlays and transformers, and checks it against the bundled UIR schema. It finds nothing itself.
 *
 * @internal
 */
final readonly class DocumentCompiler
{
    public function __construct(
        private Assembler $assembler,
        private Validator $validator,
        private string $generatorVersion,
        private ?TaskRunner $workers = null,
        private IdentityGenerator $identity = new IdentityGenerator,
    ) {}

    /**
     * @param  list<OperationFragment>  $fragments  routes sorted by method, path and host, then webhooks
     * @param  list<Diagnostic>  $reported  what was reported before there was a document
     * @param  list<OverlayDocument>  $overlays
     * @param  list<DocumentTransformer>  $transformers
     * @param  list<RouteNoteCollector>  $collectors  each empty, and handed the notes of the fragments before a transformer runs
     * @param  (Closure(UirDocument): void)|null  $meanwhile  what the caller does with the finished document
     *                                                        while it is checked against its schema: handed
     *                                                        it once, before that check has answered
     */
    public function compile(
        DocumentConfig $document,
        array $fragments,
        ComponentRegistry $components,
        array $reported = [],
        CompiledContent $content = new CompiledContent,
        array $overlays = [],
        array $transformers = [],
        array $collectors = [],
        ?Closure $meanwhile = null,
    ): GenerationResult {
        foreach ($fragments as $fragment) {
            self::collectNotes($fragment, $collectors);
        }

        $bag = new DiagnosticCollector;
        $bag->addAll($reported);

        $assembly = $this->assembler->assemble(
            $fragments,
            $document,
            $this->identity->documentId($document->key),
            $components,
            $overlays,
            $transformers,
            $this->generatorVersion,
            $content,
        );
        $published = UirDocument::fromArray($assembly->document);
        foreach ($this->schemaErrors($assembly->document, $published, $meanwhile) as $message) {
            $bag->add(new Diagnostic(severity: Severity::Error, code: 'document.schema-invalid', message: $message));
        }

        // Last, since it waits for the lints running beside everything above; the bag sorts what it holds.
        $bag->addAll($assembly->diagnostics());

        return new GenerationResult($published, $bag->sorted(), $assembly->schemaSources);
    }

    /**
     * What each of the document's schema errors says, found beside what `$meanwhile` does with the document
     * when there is anything ({@see TaskRunner::later()}).
     *
     * @param  array<string, mixed>  $document
     * @param  (Closure(UirDocument): void)|null  $meanwhile
     * @return list<string>
     */
    private function schemaErrors(array $document, UirDocument $published, ?Closure $meanwhile): array
    {
        $check = fn (): array => array_map(
            static fn (Finding $finding): string => (string) $finding,
            $this->validator->validate($document)->errors,
        );

        if ($meanwhile === null) {
            return $check();
        }

        $errors = $this->workers?->later($check) ?? $check;
        $meanwhile($published);

        return $errors();
    }

    /**
     * Hand one fragment's notes to the collectors that own their channels (design §10) — the ONE path
     * into a document-level aggregate, taken for a fragment the pipeline just built and for one that came
     * back warm alike. That is what makes the summary a document transformer publishes identical either
     * way: nothing writes to a collector while a route builds, so a warm hit is not a missing write.
     *
     * Called for every fragment the document is assembled from — routes in route order, then webhooks in
     * theirs — and each fragment's notes are already sorted, so the aggregate a collector ends up with is
     * a function of the fragment set and not of anything's encounter order. Notes for a channel nothing
     * collects are simply dropped — an integration disabled since the fragment was cached contributes
     * nothing, which is what disabling it means.
     *
     * @param  list<RouteNoteCollector>  $collectors
     */
    private static function collectNotes(OperationFragment $fragment, array $collectors): void
    {
        if ($fragment->notes === []) {
            return;
        }

        foreach ($collectors as $collector) {
            foreach ($fragment->notes[$collector->channel()] ?? [] as $key => $values) {
                $collector->collect($key, $values);
            }
        }
    }
}
