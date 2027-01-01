<?php

declare(strict_types=1);

namespace Docuccino\Core\Versioning;

use Docuccino\Core\Identity\IdentityGenerator;

/**
 * Which of a class's published shapes a version verb names. One class can produce two — a Data class
 * is a request body on the way in and a response on the way out — and the document identifies them
 * separately, so a verb that resolved the wrong one would rewrite a schema the author never named.
 *
 * The mint is {@see IdentityGenerator::facetId()}, which is also what the recovery chain wrote the
 * ids with. Asking it here rather than spelling `#request` again is the whole point: a reader with its
 * own copy of the qualifier finds nothing the day the producer's copy moves, and reports that the
 * document publishes no such schema.
 *
 * @internal
 */
enum SchemaFacet
{
    case Response;

    case Request;

    /**
     * The class IS the shape — an enum, whose published set is neither the request nor the response half
     * of anything. One component serves both directions, deduped by the class's own identity, so there
     * is no second node a verb could resolve the wrong one of.
     */
    case Values;

    /** The identity of the node this facet of `$fqcn` is published under, by the id it pins where it pins one. */
    public function identityOf(string $fqcn, IdentityGenerator $identity, ?string $pinned = null): string
    {
        return $identity->namedSchemaId(IdentityGenerator::facetId(
            $pinned ?? ltrim($fqcn, '\\'),
            $this === self::Request ? 'request' : '',
        ));
    }

    /** How a diagnostic names the half of the wire this facet is. */
    public function noun(): string
    {
        return match ($this) {
            self::Request => 'request',
            self::Response => 'response',
            self::Values => 'enum',
        };
    }

    /**
     * What a report calls the SCHEMA of this facet, as a prefix to "schema for Foo". Empty for the
     * response side, which is the shape a reader means when they say "the schema for Foo".
     *
     * Here rather than in each verb, because a reader told only that "this document publishes no schema
     * for Foo" — while looking at a document that plainly publishes one — goes hunting for a bug that is
     * not there, and every verb that can name a request body owes them the same word for it.
     */
    public function schemaQualifier(): string
    {
        return $this === self::Request ? 'request body ' : '';
    }
}
