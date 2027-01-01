<?php

declare(strict_types=1);

use Docuccino\Core\Packs\Pack;
use Docuccino\Core\Packs\PackFile;
use Docuccino\Core\Packs\PackHost;
use Docuccino\Core\Packs\PackOrigin;
use Docuccino\Core\Packs\PackReader;
use Docuccino\Core\Packs\PackResolver;

/*
 * Which pack speaks for a name is a fact about the packs, never about the order they were found in.
 */
beforeEach(function (): void {
    $this->pack = static fn (string $name, PackOrigin $origin, array $constraints = [], array $errors = [], ?array $when = null, ?string $label = null): Pack => new Pack(
        $name, new PackFile('/x', $label ?? $name.'.yaml', $origin), 'digest-'.$name, $when, $constraints, $errors,
    );
    // An application whose classes are the ones a pack names, unless a row says otherwise.
    $this->resolve = static fn (array $packs, array $installed = [], array $missing = []) => (new PackResolver(new readonly class($installed, $missing) implements PackHost
    {
        public function __construct(private array $installed, private array $missing) {}

        public function installedVersion(string $package): ?string
        {
            return $this->installed[$package] ?? null;
        }

        public function definesRule(string $rule): bool
        {
            return $rule === 'string';
        }

        public function reserves(string $class, PackFile $pack): bool
        {
            return $class === 'Exception';
        }

        public function definesClass(string $class): bool
        {
            return ! in_array($class, $this->missing, true);
        }

        public function unusableRule(string $class): ?string
        {
            return $class === 'App\Expands' ? 'it stands for other rules' : null;
        }

        public function unusableError(string $class): ?string
        {
            return $class === 'App\Plain' ? 'it is no exception' : null;
        }

        public function parameters(string $class): array
        {
            return $class === 'App\Words' ? ['longest', 'allowed'] : [];
        }
    }))->resolve($packs);
    $this->said = static fn (string $format): array => ['schema' => ['format' => $format]];
});

it('hears the project before a package and a package before the adapter', function (array $origins, string $heard): void {
    $packs = array_map(fn (PackOrigin $origin): Pack => ($this->pack)(strtolower($origin->name), $origin, ['App\Iban' => ($this->said)($origin->name)], ['App\Gone' => ['status' => 410]]), $origins);

    foreach (permutationsOf($packs) as $order) {
        $resolved = ($this->resolve)($order);

        expect($resolved->constraints['App\Iban']['entry'])->toBe(($this->said)($heard))
            ->and($resolved->errors['App\Gone']['pack'])->toBe(strtolower($heard))
            ->and($resolved->constraints['App\Iban']['project'])->toBe($heard === 'Project')
            ->and($resolved->diagnostics)->toBe([]);
    }
})->with([
    'all three' => [[PackOrigin::Adapter, PackOrigin::Package, PackOrigin::Project], 'Project'],
    'project and package' => [[PackOrigin::Package, PackOrigin::Project], 'Project'],
    'project and adapter' => [[PackOrigin::Adapter, PackOrigin::Project], 'Project'],
    'package and adapter' => [[PackOrigin::Adapter, PackOrigin::Package], 'Package'],
    'one alone' => [[PackOrigin::Adapter], 'Adapter'],
]);

it('hears neither of two packs of one origin, whatever the order, and keeps their other entries', function (): void {
    $packs = [
        ($this->pack)('a', PackOrigin::Package, ['App\Iban' => ($this->said)('a'), 'App\Bic' => ($this->said)('a')], ['App\Gone' => ['status' => 410]]),
        ($this->pack)('b', PackOrigin::Package, ['app\iban' => ($this->said)('b')], ['App\Gone' => ['status' => 404]]),
    ];

    foreach ([$packs, array_reverse($packs)] as $order) {
        $resolved = ($this->resolve)($order);

        expect(array_keys($resolved->constraints))->toBe(['App\Bic'])
            ->and($resolved->errors)->toBe([])
            ->and(array_map(static fn ($d): array => [$d->severity->value, $d->code, $d->message], $resolved->diagnostics))->toBe([
                ['error', 'pack.contested', 'a.yaml and b.yaml each describe App\Iban, so none of them is used for it.'],
                ['error', 'pack.contested', 'a.yaml and b.yaml each describe App\Gone, so none of them is used for it.'],
            ]);
    }
});

it('settles a contest between packages where the project speaks', function (): void {
    $resolved = ($this->resolve)([
        ($this->pack)('a', PackOrigin::Package, ['App\Iban' => ($this->said)('a')]),
        ($this->pack)('b', PackOrigin::Package, ['App\Iban' => ($this->said)('b')]),
        ($this->pack)('mine', PackOrigin::Project, ['App\Iban' => ($this->said)('mine')]),
    ]);

    expect($resolved->constraints['App\Iban']['pack'])->toBe('mine')->and($resolved->diagnostics)->toBe([]);
});

it('uses neither of two packs that share a name', function (): void {
    $resolved = ($this->resolve)([
        ($this->pack)('a', PackOrigin::Project, ['App\Iban' => ($this->said)('a')], label: 'one.yaml'),
        ($this->pack)('a', PackOrigin::Project, ['App\Bic' => ($this->said)('a')], label: 'two.yaml'),
    ]);

    expect($resolved->constraints)->toBe([])
        ->and($resolved->statuses)->toBe([])
        ->and($resolved->diagnostics[0]->code)->toBe('pack.contested')
        ->and($resolved->diagnostics[0]->message)->toBe('one.yaml and two.yaml are each named "a", so none of them is used.');
});

it('leaves out an entry for a rule the framework defines', function (): void {
    $resolved = ($this->resolve)([($this->pack)('a', PackOrigin::Project, ['string' => ($this->said)('a'), 'words' => ($this->said)('a')])]);

    expect(array_keys($resolved->constraints))->toBe(['words'])
        ->and($resolved->diagnostics[0]->code)->toBe('pack.reserved')
        ->and($resolved->diagnostics[0]->message)->toContain('"string"');
});

it('lets only the project describe an exception the framework defines', function (PackOrigin $origin, bool $heard): void {
    $resolved = ($this->resolve)([($this->pack)('a', $origin, errors: ['Exception' => ['status' => 200], 'Acme\Gone' => ['status' => 410]])]);

    expect(array_keys($resolved->errors))->toBe($heard ? ['Acme\Gone', 'Exception'] : ['Acme\Gone'])
        ->and(array_map(static fn ($d): string => $d->code, $resolved->diagnostics))->toBe($heard ? [] : ['pack.reserved']);
})->with([[PackOrigin::Adapter, false], [PackOrigin::Package, false], [PackOrigin::Project, true]]);

it('says so of an entry nothing could ever use, by its line', function (PackOrigin $origin, string $slot, string $key, array $entry, ?string $code, string $says): void {
    $pack = new Pack('a', new PackFile('/x', 'a.yaml', $origin), 'd', null, $slot === 'constraints' ? [$key => $entry] : [], $slot === 'errors' ? [$key => $entry] : [], [
        PackReader::pointer($slot, '\\'.$key) => 4,
        PackReader::pointer($slot, '\\'.$key, 'schema', 'maxLength', '$arg') => 6,
    ]);
    $resolved = ($this->resolve)([$pack], missing: ['App\Gone']);

    if ($code === null) {
        expect($resolved->diagnostics)->toBe([]);

        return;
    }

    expect($resolved->{$slot})->toBe([])
        ->and($resolved->diagnostics)->toHaveCount(1)
        ->and($resolved->diagnostics[0]->code)->toBe($code)
        ->and($resolved->diagnostics[0]->message.' '.$resolved->diagnostics[0]->help)->toContain($says)
        ->and($resolved->diagnostics[0]->source->file)->toBe('a.yaml')
        ->and($resolved->diagnostics[0]->source->line)->toBe(isset($entry['schema']['maxLength']) ? 6 : 4);
})->with([
    'a class that is not there' => [PackOrigin::Project, 'constraints', 'App\Gone', ['schema' => ['type' => 'string']], 'pack.class-missing', 'no class is called that'],
    'one a package names, which may be another package\'s' => [PackOrigin::Package, 'errors', 'App\Gone', ['status' => 410], null, ''],
    'a rule that stands for others' => [PackOrigin::Package, 'constraints', 'App\Expands', ['schema' => ['type' => 'string']], 'pack.entry-unapplied', 'it stands for other rules'],
    'an error that is no exception' => [PackOrigin::Project, 'errors', 'App\Plain', ['status' => 410], 'pack.entry-unapplied', 'it is no exception'],
    'a misspelt parameter' => [PackOrigin::Project, 'constraints', 'App\Words', ['schema' => ['maxLength' => ['$arg' => 'longst']]], 'pack.entry-unapplied', 'Write one it has: longest, allowed.'],
    'a parameter of a constructor with none' => [PackOrigin::Project, 'constraints', 'App\Iban', ['schema' => ['maxLength' => ['$arg' => 'max']]], 'pack.entry-unapplied', 'takes no parameters'],
    'a parameter it has' => [PackOrigin::Project, 'constraints', 'App\Words', ['schema' => ['maxLength' => ['$arg' => 'longest']]], null, ''],
]);

it('applies a pack only inside the versions it is for', function (?string $installed, ?string $from, ?string $below, ?string $skipped): void {
    $resolved = ($this->resolve)(
        [($this->pack)('a', PackOrigin::Package, ['App\Iban' => ($this->said)('a')], when: ['package' => 'acme/iban', 'from' => $from, 'below' => $below])],
        $installed === null ? [] : ['acme/iban' => $installed],
    );

    expect($resolved->statuses[0]->skipped)->toBe($skipped)
        ->and($resolved->constraints === [])->toBe($skipped !== null)
        ->and($resolved->fingerprints)->toBe(['digest-a '.($installed ?? '-')]);
})->with([
    'not installed' => [null, null, null, 'acme/iban is not installed'],
    'any version' => ['dev-main', null, null, null],
    'the first version' => ['2.0.0.0', '2.0', '3.0', null],
    'inside' => ['v2.10.1', '2.9', '3', null],
    'before' => ['1.9.9.0', '2.0', null, 'it is for acme/iban from 2.0, and 1.9.9.0 is installed'],
    'the first it is not for' => ['3.0.0.0', '2.0', '3.0', 'it is for acme/iban from 2.0 below 3.0, and 3.0.0.0 is installed'],
    'a pre-release of that' => ['3.0.0.0-beta1', null, '3.0', 'it is for acme/iban below 3.0, and 3.0.0.0-beta1 is installed'],
    'a version branch' => ['2.9999999.9999999.9999999-dev', '2.0', '3.0', null],
    'a branch with no number' => ['dev-main', '2.0', null, 'it is for acme/iban from 2.0, and dev-main is installed'],
]);
