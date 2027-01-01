<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Patch\Contribution;
use LogicException;

/**
 * What a caller must have been granted, beyond being let in: the `authorization` fact of
 * docs/design/multi-language.md §4. Each requirement is checked on its own, so all of them have to be met.
 *
 * `realm` tells apart the separate sets of accounts one application can have, and is null where it does not say.
 *
 * @phpstan-type Requirement array{grant: 'permission'|'role'|'roleOrPermission'|'tokenAbility', match: 'any'|'all', values: list<string>, realm: string|null}
 *
 * @internal
 */
final readonly class AuthorizationFact implements Fact
{
    public const string KIND = 'authorization';

    /** What `x-permissions` calls each grant it has a word for. */
    private const array TYPES = ['permission' => 'permission', 'role' => 'role', 'roleOrPermission' => 'role_or_permission'];

    /**
     * @param  list<Requirement>  $requires
     * @param  string|null  $note  the requirements in a sentence, published beneath whatever description wins
     */
    public function __construct(
        public array $requires,
        public Contribution $by,
        public ?string $note = null,
    ) {
        foreach ($requires as $requirement) {
            if (! self::canPublish($requirement)) {
                throw new LogicException('An authorization fact asks for all of several only of a token\'s abilities, and names a realm only for the rest.');
            }
        }
    }

    /**
     * Whether the document has somewhere to say it: `x-permissions` always means any of its values, and
     * `x-abilities` has no realm.
     *
     * @param  Requirement  $requirement
     */
    public static function canPublish(array $requirement): bool
    {
        return $requirement['grant'] === 'tokenAbility' ? $requirement['realm'] === null : $requirement['match'] === 'any';
    }

    public function applyTo(OperationDraft $operation): void
    {
        $permissions = [];
        $abilities = [];
        foreach ($this->requires as $requirement) {
            if ($requirement['grant'] === 'tokenAbility') {
                $abilities[] = ['match' => $requirement['match'], 'abilities' => $requirement['values']];

                continue;
            }

            $permissions[] = [
                'type' => self::TYPES[$requirement['grant']],
                'values' => $requirement['values'],
                ...($requirement['realm'] === null ? [] : ['guard' => $requirement['realm']]),
            ];
        }

        $operation->set('x-permissions', $permissions === [] ? null : $permissions, $this->by);
        $operation->set('x-abilities', $abilities === [] ? null : $abilities, $this->by);

        // Each requirement a note of its own: another producer may state one of them too.
        foreach ($this->note === null ? [] : explode("\n\n", $this->note) as $sentence) {
            $operation->declareDescriptionNote($sentence, $this->by);
        }
    }

    /**
     * What an operation ends up asking for, whoever stated it, in the words of this fact. What they have no word for
     * is passed on as it was found, for {@see AuthorizationFactReader} to refuse.
     *
     * @param  array<string, mixed>  $operation
     * @return list<mixed>
     */
    public static function requirementsOf(array $operation): array
    {
        return self::requirementsIn($operation['x-permissions'] ?? [], $operation['x-abilities'] ?? []);
    }

    /**
     * The same of the two members themselves.
     *
     * @return list<mixed>
     */
    public static function requirementsIn(mixed $permissions, mixed $abilities): array
    {
        $requires = [];
        foreach (array_values((array) $permissions) as $found) {
            $requires[] = ! is_array($found) ? $found : [
                'grant' => array_search($found['type'] ?? null, self::TYPES, true),
                'match' => 'any',
                ...array_diff_key($found, ['type' => true, 'guard' => true]),
                ...(array_key_exists('guard', $found) ? ['realm' => $found['guard']] : []),
            ];
        }
        foreach (array_values((array) $abilities) as $found) {
            $requires[] = ! is_array($found) ? $found : [
                'grant' => 'tokenAbility',
                ...array_diff_key($found, ['abilities' => true]),
                'values' => $found['abilities'] ?? null,
            ];
        }

        return $requires;
    }

    public function toArray(): array
    {
        return [
            ...FactReader::envelope(self::KIND, 'security', $this->by),
            'requires' => array_map(static fn (array $requirement): array => array_filter(
                $requirement,
                static fn (mixed $member): bool => $member !== null,
            ), $this->requires),
            ...($this->note === null ? [] : ['note' => $this->note]),
        ];
    }
}
