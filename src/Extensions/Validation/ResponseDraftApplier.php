<?php

declare(strict_types=1);

namespace Docuccino\Core\Extensions\Validation;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Draft\ResponseDraft;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Provenance\Source;

/**
 * Applies a frozen {@see ResponseDraft} to an operation the one way every response-producing source
 * shares: a `$ref` draft becomes the status entry's reference, otherwise the description and each
 * schema keyword merge under the producer's provenance. Merging a response into an operation is
 * generic OAS assembly, so it lives in core; the error-response and laravel-actions authorize
 * extensions each build a draft differently and then converge here.
 *
 * The incoming draft froze its own provenance under `x-docuccino`; that key is dropped so the target
 * keeps only real keywords and the merge records fresh provenance for `$producer`.
 */
final class ResponseDraftApplier
{
    public function apply(OperationDraft $operation, ResponseDraft $draft, string $producer, ?Source $source = null): void
    {
        $operation->answer($draft->status, static fn (ResponseDraft $response) => self::merge($response, $draft, Contribution::forProducer($producer, $source)));
    }

    private static function merge(ResponseDraft $response, ResponseDraft $draft, Contribution $contribution): void
    {
        $frozen = $draft->freeze();

        // Whether this producer READ the status it keyed at or stood in for one travels with the merge,
        // and every producer reaching a status contributes — so a status one of them read is never left
        // looking like a stand-in ({@see ResponseDraft::recordStatusPlacement()}). Before the `$ref`
        // return, because a shared component answers a status the same way an inline body does.
        $response->recordStatusPlacement($draft->statusIsUnplaced());

        // A mapper referencing a shared `#/components/responses/*` component freezes as a `$ref` — so the
        // status entry becomes that reference rather than an inline body.
        if ($frozen->ref !== null) {
            $response->setRef($frozen->ref, $contribution);

            return;
        }

        // The name the producer declared for this body, carried across the merge under the producer's own
        // contribution — the target response is where the hoist will read it. Whether it is the status
        // default travels with it, or the merge would turn a derived name into a chosen one, and so does
        // whether it speaks for the whole response — and what the producer said the named error IS, which
        // belongs to the claim and would otherwise be left behind by the hop that carried the name.
        $response->claimComponentName(
            $draft->componentClaim(),
            $contribution,
            $draft->componentClaimIsStatusDefault(),
            $draft->componentClaimNamesResponse(),
            $draft->componentClaimDescription(),
        );

        if ($frozen->description !== null) {
            $response->setDescription($frozen->description, $contribution);
        }

        foreach ($frozen->content ?? [] as $mediaType => $media) {
            // Registered before its keywords are copied, because a producer that states a media type and
            // constrains nothing under it — "a body of this type, shape unknown" — states an EMPTY schema,
            // and a merge driven by the keyword loop alone would read that as nothing to say and drop the
            // representation the producer had proved.
            $content = $response->content((string) $mediaType);

            $schema = is_array($media) && is_array($media['schema'] ?? null) ? $media['schema'] : [];
            foreach ($schema as $keyword => $value) {
                if ($keyword === 'x-docuccino') {
                    continue;
                }
                $content->set((string) $keyword, $value, $contribution);
            }

            // Carry the media-type example (a sibling of `schema`) across the merge; first writer wins.
            // Which of its members the producer FILLED rather than read travels with it: the frozen body
            // alone cannot say, and a hop that dropped the set would leave a filled example looking like
            // one every member of which was proven ({@see ResponseDraft::setExample()}).
            if (is_array($media) && array_key_exists('example', $media)) {
                $response->setExample((string) $mediaType, $media['example'], $draft->examplePlaceholders((string) $mediaType));
            }
        }
    }
}
