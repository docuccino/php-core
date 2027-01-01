<?php

declare(strict_types=1);

namespace Docuccino\Core\Extensions\Schema;

use Closure;
use Docuccino\Core\Contract\Pointer;
use Docuccino\Core\Document\DocumentMembers;
use Docuccino\Core\Identity\Base32;
use stdClass;

/**
 * Decides the name every component is published under, and reads and rewrites the `$ref`s pointing at them:
 * a function of the claims contesting a name and never of the order they were met (design §2 "Component
 * naming"). A claim's `namespace` is its type's, outermost first and already split; segments that collide
 * once sanitised tie and climb the ladder. `longer` is what else to ask for before its namespace says anything,
 * shortest first: an instance of a generic type shares that namespace, and only its arguments tell it apart.
 *
 * @phpstan-type Claim array{base: string, identity: string|null, namespace: list<string>, content: string, longer?: list<string>}
 *
 * @internal
 */
final class ComponentNames
{
    /** The head of every component reference; the bucket and name follow it. */
    private const PREFIX = '#/components/';

    /**
     * The facet of a class's shape with no member required, for an operation that lets a request choose them. More may
     * follow it, as in `sparsePage`. Its component keeps beside the class's own in name.
     */
    public const string SPARSE = 'sparse';

    /** Characters of the identity hash a claim nothing else separates falls back to — 40 bits. */
    private const DISCRIMINATOR = 8;

    /**
     * What one bucket's claims settle to: the RENAMES — registration name → published name, for the
     * claims whose slot isn't the name they keep — and the CONTESTS, as contested name → published name
     * → identity. Both fall out of one settle, so a caller never pays for the fixed point twice.
     *
     * The facet rung is part of the ask, so a class's request shape beside its response shape is not a
     * contest — those two never wanted the same name in the first place.
     *
     * @param  array<string, Claim>  $claims  registration name → what it claims
     * @return array{array<string, string>, array<string, array<string, string>>}
     */
    public static function settlement(array $claims): array
    {
        [$names, $contested] = self::settle($claims);

        $renames = [];
        foreach ($names as $name => $published) {
            if ($published !== (string) $name) {
                $renames[(string) $name] = $published;
            }
        }

        $contests = [];
        foreach ($contested as $asked => $claimants) {
            foreach ($claimants as $name) {
                $contests[(string) $asked][$names[$name] ?? $name] = $claims[$name]['identity'] ?? 'an unidentified schema';
            }
        }

        return [$renames, $contests];
    }

    /**
     * The published name of every claim, plus the names two or more of them asked for.
     *
     * For a caller that MINTS names rather than renaming registration slots — the shared-error hoist,
     * which builds its components out of the finished document and has no registry to rename. It states
     * the same claims a registry does and gets the same answers, so the two paths cannot drift apart:
     * an identity-less claim's ladder is exactly the plain-name-then-content-hash pair such a caller
     * would otherwise hand-roll, and {@see deepen()} is already the rule that moves two equal claimants
     * off a name neither may keep.
     *
     * `$taken` names components this pass cannot move — ones already published by the time it runs. A
     * claim proposing one climbs past it, and the name counts as contested so the move is reported
     * rather than silent.
     *
     * Every caller collects those names from the KEYS of a published bucket, and PHP hands back an int
     * for a numeric-string array key — so `'404'` arrives as `404` and every strict comparison against
     * it silently fails while every `isset()` lookup coerces and succeeds. That split is what let a
     * pre-published `404` and a claim asking for `404` both publish, the second under the first-come
     * `_2` tail this class exists to refuse. Normalising here rather than at each call site is the
     * point: this class owns the guarantee, and a caller cannot lose it by forgetting a cast.
     *
     * @param  list<array-key>  $taken
     * @param  array<string, Claim>  $claims
     * @return array{array<string, string>, array<string, list<string>>}
     */
    public static function mint(array $claims, array $taken = []): array
    {
        return self::settle($claims, array_map(strval(...), $taken));
    }

    /**
     * The published name of every claim, plus the claims that asked for a name someone else asked for.
     *
     * @param  array<string, Claim>  $claims
     * @param  list<string>  $taken
     * @return array{array<string, string>, array<string, list<string>>}
     */
    private static function settle(array $claims, array $taken = []): array
    {
        $ladders = array_map(self::ladder(...), $claims);
        $names = self::award($ladders, self::deepen($ladders, $taken, self::pairs($claims)), $claims, $taken);

        /** @var array<string, list<string>> $asked */
        $asked = [];
        foreach ($ladders as $name => $ladder) {
            $asked[$ladder[0]][] = (string) $name;
        }

        return [$names, array_filter(
            $asked,
            static fn (array $claimants, int|string $name): bool => count($claimants) > 1 || in_array((string) $name, $taken, true),
            ARRAY_FILTER_USE_BOTH,
        )];
    }

    /**
     * The names one claim will propose, in order: what it asked for, then what is longer, then each further segment of its
     * namespace, innermost first, then the hash rung — which is unique per claim, so the ladder always
     * ends somewhere nobody else can be.
     *
     * @param  Claim  $claim
     * @return list<string>
     */
    private static function ladder(array $claim): array
    {
        $stem = self::stem($claim['base'], $claim['identity']);

        $rungs = [$stem];
        foreach ($claim['longer'] ?? [] as $longer) {
            $rungs[] = self::stem($longer, $claim['identity']);
        }

        for ($depth = 1; $depth <= count($claim['namespace']); $depth++) {
            $rungs[] = self::sanitize(implode('', array_slice($claim['namespace'], -$depth)).$stem);
        }

        $rungs[] = $stem.'_'.self::discriminator($claim['identity'] ?? $claim['content']);

        return array_values(array_unique($rungs));
    }

    /**
     * How far up its ladder each claim has to climb to stand alone.
     *
     * Claims that asked for the same name equally are all moved off it — nobody keeps a name that
     * would have meant something else in a build that met the other one first. But a claim that climbs
     * ONTO a name someone else asked for plainly keeps climbing alone: the incumbent asked for it
     * without contest, and renaming it would let one part of an application move an unrelated one.
     *
     * A `$taken` name is that same incumbent, one that this pass cannot move at all — so everybody on
     * it climbs and it keeps what it has.
     *
     * Climbing lands claims on new names, so this runs to a fixed point; a rung only ever rises and
     * every ladder is finite, so it terminates.
     *
     * A class's sparse shape and its own ({@see pairs()}) climb together, so that a reader who knows one finds the
     * other: `BillingInvoice` and `BillingInvoiceSparse`.
     *
     * @param  array<string, list<string>>  $ladders
     * @param  list<string>  $taken
     * @param  list<non-empty-list<string>>  $pairs
     * @return array<string, int>
     */
    private static function deepen(array $ladders, array $taken, array $pairs): array
    {
        $rungs = array_map(static fn (): int => 0, $ladders);

        while (true) {
            $climbed = false;

            /** @var array<string, list<string>> $proposals */
            $proposals = [];
            foreach ($ladders as $name => $ladder) {
                $proposals[$ladder[$rungs[$name]]][] = (string) $name;
            }

            foreach ($proposals as $proposal => $claimants) {
                if (in_array((string) $proposal, $taken, true)) {
                    foreach ($claimants as $name) {
                        if ($rungs[$name] < count($ladders[$name]) - 1) {
                            $rungs[$name]++;
                            $climbed = true;
                        }
                    }

                    continue;
                }

                if (count($claimants) < 2) {
                    continue;
                }

                $shallowest = min(array_map(static fn (string $name): int => $rungs[$name], $claimants));
                $tied = array_filter($claimants, static fn (string $name): bool => $rungs[$name] === $shallowest);

                foreach (count($tied) === count($claimants) ? $claimants : array_diff($claimants, $tied) as $name) {
                    if ($rungs[$name] < count($ladders[$name]) - 1) {
                        $rungs[$name]++;
                        $climbed = true;
                    }
                }
            }

            foreach ($pairs as $pair) {
                $deepest = max(array_map(static fn (string $name): int => $rungs[$name], $pair));
                foreach ($pair as $name) {
                    $rungs[$name] = min($deepest, count($ladders[$name]) - 1);
                }
            }

            if (! $climbed) {
                return $rungs;
            }
        }
    }

    /**
     * The claims of each class that is published in a sparse shape, that shape's and its own.
     *
     * @param  array<string, Claim>  $claims
     * @return list<non-empty-list<string>>
     */
    private static function pairs(array $claims): array
    {
        $own = $sparse = [];
        foreach ($claims as $name => $claim) {
            [$of, $facet] = [...explode('#', $claim['identity'] ?? '', 2), ''];
            if ($of !== '' && str_starts_with($facet, self::SPARSE)) {
                $sparse[$of][] = (string) $name;
            } elseif ($of !== '' && $facet === '') {
                $own[$of][] = (string) $name;
            }
        }

        $pairs = [];
        foreach ($sparse as $of => $names) {
            $pairs[] = [...$names, ...$own[$of] ?? []];
        }

        return $pairs;
    }

    /**
     * The name each claim is published under. Two claims can only still share a proposal by sharing a
     * ladder's last rung, which takes two identities that hash alike — so the numeric tail here is a
     * guarantee that the map stays one-to-one rather than a naming strategy. Which of them wears it has
     * to be a function of the contesting set like every other name, so claims are awarded by
     * discriminant, then by content, then by the registration name they arrived under. All three are
     * data the claims map holds — the last of them is its keys — and a `usort` comparing fewer of them
     * ties, at which point PHP's stable sort hands the decision to arrival and the tail becomes the
     * first-come counter this class exists to refuse.
     *
     * @param  array<string, list<string>>  $ladders
     * @param  array<string, int>  $rungs
     * @param  array<string, Claim>  $claims
     * @param  list<string>  $taken
     * @return array<string, string>
     */
    private static function award(array $ladders, array $rungs, array $claims, array $taken = []): array
    {
        $order = array_map(strval(...), array_keys($ladders));
        usort($order, static fn (string $a, string $b): int => self::discriminant($claims[$a]) <=> self::discriminant($claims[$b])
            ?: strcmp($claims[$a]['content'], $claims[$b]['content'])
            ?: strcmp($a, $b));

        $used = array_fill_keys($taken, true);
        $names = [];
        foreach ($order as $name) {
            $proposal = $ladders[$name][$rungs[$name]];

            $candidate = $proposal;
            for ($n = 2; isset($used[$candidate]); $n++) {
                $candidate = $proposal.'_'.$n;
            }

            $used[$candidate] = true;
            $names[$name] = $candidate;
        }

        // Awarded in identity order, handed back in registration order — the caller's map reads like
        // the registry it came from.
        $ordered = [];
        foreach ($ladders as $name => $ladder) {
            $ordered[(string) $name] = $names[(string) $name];
        }

        return $ordered;
    }

    /**
     * The name a claim asks for before anything contests it — the first rung of its ladder. Public for a
     * producer minting a name for a PART of a shape, which starts from the name the shape itself asks for.
     */
    public static function stem(string $base, ?string $identity): string
    {
        return self::sanitize($base.self::facet($base, $identity));
    }

    /**
     * The qualifier an identity's facet contributes. `App\Data\Article#request` is the shape a client
     * SENDS, and calling it `Article` would leave the class's own shape to fight it for the name — one
     * of them losing to a suffix that says nothing. Empty when the name already says it, so a
     * `StoreWidgetRequest` never becomes `StoreWidgetRequestRequest`. A part of a faceted shape
     * (`App\Foo#request/kind=a`) contributes none: its base already starts from the shape's {@see stem()}. A sparse
     * shape always says it is one, since the class has a shape of its own: `OrderSparse` has an `OrderSparseSparse`.
     */
    private static function facet(string $base, ?string $identity): string
    {
        if ($identity === null) {
            return '';
        }

        $hash = strpos($identity, '#');
        if ($hash === false) {
            return '';
        }

        $facet = substr($identity, $hash + 1);
        if (str_contains($facet, '/')) {
            return '';
        }

        $word = ucfirst(self::clean($facet));
        if (str_starts_with($facet, self::SPARSE)) {
            return $word;
        }

        return $word === '' || str_ends_with(strtolower($base), strtolower($word)) ? '' : $word;
    }

    /** @param  Claim  $claim */
    private static function discriminant(array $claim): string
    {
        return $claim['identity'] ?? $claim['content'];
    }

    /** A short hash of what makes a claim itself, in the same base32 alphabet as a node id. */
    private static function discriminator(string $source): string
    {
        return substr(Base32::encode(hash('sha256', $source, binary: true)), 0, self::DISCRIMINATOR);
    }

    /**
     * The character class in words, for a diagnostic telling an author why the name they wrote was
     * refused. It lives beside the pattern it restates for the same reason the pattern lives here and
     * nowhere else — a second copy of the sentence drifts from the rule exactly as a second copy of
     * the pattern would. Every site that reports a refused name draws from here;
     * {@see ComponentRegistry::LEGAL_NAME_HELP} is the same string for an extension author, who
     * cannot see this class. Internal, as everything on this class is: the extension author's view of
     * it is the public one.
     */
    public const string LEGAL_NAME_HELP = 'A component key is letters, digits, ".", "_" and "-" only. A reason phrase as one word — "NotFound", "TooManyRequests" — is what reads best as a generated client\'s type.';

    /**
     * Whether a name is already one a `$ref` can carry — the question {@see sanitize()} answers by
     * force. The character class lives here and nowhere else: a second copy of it is how a name this
     * class would rewrite comes to be accepted somewhere upstream.
     *
     * What it guarantees, beyond the OAS component-key grammar it implements: `/` and `~` cannot
     * survive it, so a name is safe to concatenate into a `#/components/…` pointer without escaping.
     * Callers that build a `$ref` by concatenation depend on that and have no guard of their own, so
     * `ComponentNamesTest` asserts the two together rather than leaving the coupling implicit.
     */
    public static function isLegal(string $name): bool
    {
        return self::sanitize($name) === $name;
    }

    /** Reduce a name to the characters a `$ref` may carry, never to nothing. */
    public static function sanitize(string $name): string
    {
        $clean = self::clean($name);

        return $clean === '' ? 'Schema' : $clean;
    }

    /** The `$ref`-safe characters of a name, which may be none of them. */
    private static function clean(string $name): string
    {
        $clean = preg_replace('/[^A-Za-z0-9_.-]/', '', $name);

        return is_string($clean) ? $clean : '';
    }

    /**
     * Rewrite every `#/components/{$kind}/…` reference under `$node` through a rename map — a `$ref`, and
     * the one reference OpenAPI spells as a plain string, a `discriminator.mapping` value. Only where the
     * document makes one ({@see repoint()}): a pointer an example states is payload, and renaming it
     * publishes a value the server never sends.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $node
     * @param  array<string, string>  $renames
     * @return array<TKey, mixed>
     */
    public static function rename(array $node, array $renames, string $kind = 'schemas'): array
    {
        if ($renames === []) {
            return $node;
        }

        $prefix = self::PREFIX.$kind.'/';

        return self::repoint($node, static fn (string $ref): string => self::renamed($ref, $prefix, $renames));
    }

    /**
     * The names of the `#/components/{$kind}/…` components `$node` refers to, read by the walk
     * {@see rename()} rewrites them with, in the order it meets them and with repeats kept.
     *
     * @param  array<array-key, mixed>  $node
     * @return list<string>
     */
    public static function referenced(array $node, string $kind = 'schemas'): array
    {
        $prefix = self::PREFIX.$kind.'/';
        $names = [];

        foreach (self::references($node) as $ref) {
            if (str_starts_with($ref, $prefix)) {
                $names[] = substr($ref, strlen($prefix));
            }
        }

        return $names;
    }

    /**
     * Every reference `$node` makes, whatever it points at, read by the walk {@see rename()} rewrites
     * them with — so a pointer an example states is not one.
     *
     * @param  array<array-key, mixed>  $node
     * @return list<string>
     */
    public static function references(array $node): array
    {
        $refs = [];

        self::repoint($node, static function (string $ref) use (&$refs): string {
            $refs[] = $ref;

            return $ref;
        });

        return $refs;
    }

    /**
     * Every component `$document` reaches from outside `components`, closed over what those reach in
     * turn, by section and name. A pointer into a component reaches the component. The one reachability
     * walk: the build keeps what it reaches ({@see ComponentRegistry::retain()}), and an emission drops
     * what only a member it drops reached.
     *
     * @param  array<array-key, mixed>  $document
     * @return array<string, array<string, true>>
     */
    public static function reached(array $document): array
    {
        $components = is_array($document['components'] ?? null) ? $document['components'] : [];
        unset($document['components']);

        $reached = [];
        $pending = self::references($document);

        while ($pending !== []) {
            $at = self::componentAt(array_pop($pending));
            if ($at === null || isset($reached[$at[0]][$at[1]])) {
                continue;
            }

            $reached[$at[0]][$at[1]] = true;

            $section = $components[$at[0]] ?? null;
            $body = is_array($section) ? ($section[$at[1]] ?? null) : null;
            if (is_array($body)) {
                array_push($pending, ...self::references($body));
            }
        }

        return $reached;
    }

    /**
     * The section and name of the component a local pointer addresses or points into.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function componentAt(string $ref): ?array
    {
        $segments = explode('/', $ref, 5);

        if (count($segments) < 4 || $segments[0] !== '#' || $segments[1] !== 'components' || $segments[2] === '' || $segments[3] === '') {
            return null;
        }

        return [Pointer::unescape($segments[2]), Pointer::unescape($segments[3])];
    }

    /**
     * Every reference under `$node` put through `$reference`, members read by {@see DocumentMembers}: a
     * value the document STATES is left whole, and a property or response only named like one is a node
     * like any other. Inside an `x-` member every `$ref` is a reference — an extension's vocabulary is
     * its own, and the provenance this product records names shapes by the components this document
     * publishes them under — including the one place a trail holds a pointer with no `$ref` key: the
     * `overrode` entry of an overridden `$ref` field, whose `value` is the pointer itself.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $node
     * @param  Closure(string): string  $reference
     * @param  ?string  $inNameMap  the name map $node is, or null where its keys are keywords
     * @param  bool  $extension  whether $node sits inside an `x-` member
     * @return array<TKey, mixed>
     */
    private static function repoint(array $node, Closure $reference, ?string $inNameMap = null, bool $extension = false): array
    {
        foreach ($node as $key => $value) {
            $member = (string) $key;

            if ($inNameMap === null && $member === '$ref' && is_string($value)) {
                $node[$key] = $reference($value);

                continue;
            }

            if ($extension && $member === 'value' && is_string($value) && ($node['field'] ?? null) === '$ref') {
                $node[$key] = $reference($value);

                continue;
            }

            // An object whose names re-key to a list arrives as a stdClass, and holds references like any other.
            $object = $value instanceof stdClass;
            if ($object) {
                $value = (array) $value;
            } elseif (! is_array($value)) {
                continue;
            }

            if (! $extension && DocumentMembers::holdsData($member, $node[$key], $inNameMap)) {
                if (str_starts_with($member, 'x-')) {
                    $inner = self::repoint($value, $reference, null, true);
                    $node[$key] = $object ? (object) $inner : $inner;
                }

                continue;
            }

            if ($inNameMap === null && $member === 'discriminator') {
                $mapping = $value['mapping'] ?? null;
                if (is_array($mapping) || $mapping instanceof stdClass) {
                    $targets = array_map(
                        static fn (mixed $target): mixed => is_string($target) ? $reference($target) : $target,
                        (array) $mapping,
                    );
                    $value['mapping'] = is_array($mapping) ? $targets : (object) $targets;
                }
            }

            $inner = self::repoint($value, $reference, $extension ? null : DocumentMembers::nameMap($member, $inNameMap), $extension);
            $node[$key] = $object ? (object) $inner : $inner;
        }

        return $node;
    }

    /** @param  array<string, string>  $renames */
    private static function renamed(string $ref, string $prefix, array $renames): string
    {
        if (! str_starts_with($ref, $prefix)) {
            return $ref;
        }

        $renamed = $renames[substr($ref, strlen($prefix))] ?? null;

        return $renamed === null ? $ref : $prefix.$renamed;
    }

    /**
     * Rekey a component bucket through a rename map.
     *
     * @template TBody
     *
     * @param  array<string, TBody>  $bucket
     * @param  array<string, string>  $renames
     * @return array<string, TBody>
     */
    public static function rekey(array $bucket, array $renames): array
    {
        if ($renames === []) {
            return $bucket;
        }

        $out = [];
        foreach ($bucket as $name => $value) {
            $out[$renames[(string) $name] ?? (string) $name] = $value;
        }

        return $out;
    }
}
