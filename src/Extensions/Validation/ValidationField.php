<?php

declare(strict_types=1);

namespace Docuccino\Core\Extensions\Validation;

use Docuccino\Core\Draft\SchemaNotes;
use Docuccino\Core\Extensions\Contracts\RuleTransformer;

/**
 * The mutable façade a {@see RuleTransformer} sees for one field: set schema keywords, mark
 * presence/nullability, flag the request multipart, reach a sibling for a cross-field rule like
 * `confirmed`. It hides the {@see FieldNode} tree and the {@see RequestSchemaBuilder} root so
 * transformers stay pure.
 */
final readonly class ValidationField
{
    public function __construct(
        private FieldNode $node,
        private RequestSchemaBuilder $builder,
        private string $path,
    ) {}

    public function setType(string $type): void
    {
        $this->node->keywords['type'] = $type;
    }

    /**
     * The field's type where more than one is true of the value — the union a rule states because the
     * fact it recovered leaves the choice open, not one it is guessing between. A single member says
     * exactly what {@see setType()} says and is written the same way.
     *
     * @param  non-empty-list<string>  $types
     */
    public function setTypes(array $types): void
    {
        $this->node->keywords['type'] = count($types) === 1 ? $types[0] : $types;
    }

    /** The dotted path naming this field, as a diagnostic about it would spell it (`address.city`). */
    public function path(): string
    {
        return $this->path;
    }

    /**
     * Every type word set on the field — one for a scalar type, several for a union ({@see setTypes()}),
     * none where nothing has typed it yet. The ONLY reading of the field's type, because there is no
     * single-word answer to give: a rule may legally leave a field stating several, so a reader asking
     * for one word gets either a lie or a null indistinguishable from "untyped", and every reader that
     * asked it that way has had to be fixed. Null is not among the words — nullability is a flag
     * ({@see markNullable()}) the schema applies as it assembles, so a rule running after one still
     * reads what the field actually is.
     *
     * What a type-aware rule reads when its keyword differs per type: a bound that is `maxItems` on an
     * array and `maxProperties` on an object owes both to a value that may be either.
     *
     * @return list<string>
     */
    public function types(): array
    {
        return FieldNode::typeWords($this->node->keywords['type'] ?? null);
    }

    /**
     * Publish a `$ref` to a shared component for this field, instead of a restatement of what that
     * component already says. The reference is what a reader and a code generator both want: one named
     * type, used in the request body and the response that shares it, rather than two anonymous copies
     * of one value set.
     *
     * @param  array<string, string>  $reference  a single-member `$ref` array, as the converter mints it
     */
    public function setReference(array $reference): void
    {
        $this->node->reference = $reference;
    }

    /** A limit no schema may hold is left out and reported, with no example, which it might refuse. */
    public function set(string $keyword, mixed $value): void
    {
        if ((is_int($value) || is_float($value)) && self::isImpossible($keyword, $value)) {
            $this->builder->leaveOut($this->path, $keyword);
            $this->proposeExample(null);

            return;
        }

        $this->node->keywords[$keyword] = $value;
    }

    /**
     * State a fact the rule enforces that no keyword can carry — "Required when …", "Must be a date after
     * …". Published beneath the field's description, after any note an earlier rule stated, and kept
     * apart from it: a description, whoever writes it, is prose about the field, and prose written over
     * it later must not take the rule's facts with it.
     */
    public function note(string $sentence): void
    {
        $this->node->keywords = SchemaNotes::onto($this->node->keywords, [$sentence]);
    }

    /**
     * Every note stated so far, in order ({@see note()}).
     *
     * @return list<string>
     */
    public function notes(): array
    {
        return SchemaNotes::of($this->node->keywords);
    }

    /** State one note in place of every earlier one, for a rule that restates what an earlier rule's note said. */
    public function replaceNotes(string $sentence): void
    {
        $this->node->keywords = SchemaNotes::onto(SchemaNotes::without($this->node->keywords), [$sentence]);
    }

    private static function isImpossible(string $keyword, int|float $value): bool
    {
        return ! is_finite($value) || match ($keyword) {
            'minLength', 'maxLength', 'minItems', 'maxItems', 'minProperties', 'maxProperties' => $value < 0 || floor($value) != $value,
            'multipleOf' => $value <= 0,
            default => false,
        };
    }

    public function get(string $keyword): mixed
    {
        return $this->node->keywords[$keyword] ?? null;
    }

    public function has(string $keyword): bool
    {
        return array_key_exists($keyword, $this->node->keywords);
    }

    /**
     * Drop a keyword an earlier, coarser rule left behind — for a rule that REPLACES that rule's claim
     * rather than adding to it, and would otherwise publish a keyword against a type it no longer
     * belongs to. The drop stands: a later rule that would only be guessing is refused the keyword
     * ({@see mayClaim()}), since republishing what was just withdrawn is the same wrong claim arriving
     * one rule later.
     */
    public function remove(string $keyword): void
    {
        unset($this->node->keywords[$keyword]);
        $this->node->withheld[$keyword] = true;
    }

    /**
     * Whether a rule with nothing but a GUESS to offer may claim this keyword — nothing set it, and
     * nothing withdrew it. The guard a rule uses where its keyword is a reading of intent rather than a
     * fact the rule states (a comparison bound's `format`, a type word's default one). A keyword the
     * AUTHOR states outright asks {@see has()} instead: their word outranks a withdrawal.
     */
    public function mayClaim(string $keyword): bool
    {
        return ! $this->has($keyword) && ! array_key_exists($keyword, $this->node->withheld);
    }

    /**
     * A value this rule alone knows is legal, for the synthesized `example` — or null to say no value
     * would be, which is final and outranks any other rule's proposal.
     *
     * For a rule that constrains the VALUE without leaving a schema keyword behind: a `date_format`
     * wire format, a timezone identifier, a file upload. Whatever is proposed is still validated
     * against the field's finished schema before it is published, so a later rule that narrows the
     * field drops the proposal rather than contradicting it. A rule whose constraint IS a keyword
     * needs nothing here — the keyword is what the synthesis reads. See {@see FieldExample}.
     */
    public function proposeExample(mixed $value): void
    {
        if ($this->node->exampleSuppressed) {
            return;
        }

        if ($value === null) {
            $this->node->exampleSuppressed = true;
            $this->node->exampleProposal = null;

            return;
        }

        $this->node->exampleProposal ??= [$value];
    }

    public function markRequired(): void
    {
        $this->node->required = true;
    }

    public function markOptional(): void
    {
        $this->node->required = false;
    }

    /**
     * A `sometimes`-style rule: the field is validated only when present, so it never joins the
     * parent's `required` list — even alongside a `required` rule — regardless of rule order.
     */
    public function markSometimes(): void
    {
        $this->node->presenceOptional = true;
    }

    public function isRequired(): bool
    {
        return $this->node->required && ! $this->node->presenceOptional;
    }

    public function markNullable(): void
    {
        $this->node->nullable = true;
    }

    /** Whether a rule admitted null ({@see markNullable()}), which {@see types()} never carries. */
    public function isNullable(): bool
    {
        return $this->node->nullable;
    }

    /**
     * The server reads a blank string on this field as the null the field accepts — a request pipeline
     * that turns one into null before any rule runs. `$pattern` matches every string it counts as blank,
     * and is stated beside the schema as `x-docuccino.facts.blankAsNull` rather than widening it.
     * {@see refuseBlank()} outranks it, in any order.
     */
    public function admitBlank(string $pattern): void
    {
        $this->node->blankPattern = $pattern;
    }

    /** A rule holds the null a blank becomes to account — a `required` refusing one — so no blank is taken. */
    public function refuseBlank(): void
    {
        $this->node->blankRefused = true;
    }

    /**
     * The list this field is an element of — `tags` for `tags.*` — or null where the field is a named
     * member. For a rule that speaks about the elements together, such as one requiring them distinct.
     */
    public function container(): ?self
    {
        return $this->builder->containerOf($this->path);
    }

    /** Flag the whole request as multipart (a `file`/`image` rule was seen). */
    public function markMultipart(): void
    {
        $this->builder->markMultipart();
    }

    /**
     * A sibling field of this one, sharing the parent path with the last segment renamed — the
     * `{field}_confirmation` partner a `confirmed` rule documents.
     */
    public function sibling(string $suffix): self
    {
        $position = strrpos($this->path, '.');
        $siblingPath = $position === false
            ? $this->path.$suffix
            : substr($this->path, 0, $position + 1).substr($this->path, $position + 1).$suffix;

        return $this->builder->field($siblingPath);
    }
}
