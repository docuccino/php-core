<?php

declare(strict_types=1);

namespace Docuccino\Core\Versioning;

use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Links\RenamedMembers;

/**
 * Today's names of the response members a change after a document's version renames, by the class whose shape
 * carries them — read from the changes {@see ApiVersionTransformer} applies.
 *
 * @internal
 */
final readonly class RenamedResponseMembers implements RenamedMembers
{
    public function __construct(private VersionChangeSource $changes) {}

    public function of(DocumentConfig $document): array
    {
        $version = $document->declaresApiVersion() ? $document->apiVersion() : null;
        if ($version === null) {
            return [];
        }

        $renamed = [];
        foreach ($this->changes->collect($document)->after($version) as $change) {
            foreach ($change->verbs as $verb) {
                if ($verb instanceof RenameEdit && $verb->facet() === SchemaFacet::Response) {
                    $renamed[ltrim($verb->schema(), '\\')][$verb->retiredMember()] = true;
                }
            }
        }

        return $renamed;
    }
}
