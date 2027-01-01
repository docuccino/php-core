<?php

declare(strict_types=1);

use Docuccino\Core\Content\ContentCompiler;
use Docuccino\Core\Examples\RecordingStore;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Facts\BundleSettings;
use Docuccino\Core\Facts\FactsBundle;
use Docuccino\Core\Facts\UnreadableBundleException;
use Docuccino\Core\Facts\ValueReader;
use Docuccino\Core\Lint\DocumentLints;
use Docuccino\Core\Lint\LintSwitches;

/*
 * A settings file can hold what its author never meant to send anywhere, and a bundle can leave the machine. So a bundle
 * has the settings the core reads, and these tests hold the list to that from both sides.
 */

/** Every setting the core reads, each with a value no default answers. */
$document = [
    'info' => ['title' => 'Helpdesk', 'version' => '2026-01-01', 'description' => 'Asks for help.', 'x-team' => 'support'],
    'servers' => [['url' => 'https://api.example.test']],
    'security' => ['schemes' => ['bearer' => ['type' => 'http', 'scheme' => 'bearer']], 'document' => [['bearer' => []]]],
    'tags' => ['default_strategy' => 'none', 'definitions' => [['name' => 'B', 'summary' => 's', 'description' => 'd', 'kind' => 'nav', 'weight' => 2], ['name' => 'A', 'parent' => 'B', 'weight' => 1]]],
    'content' => ['dir' => 'docs/pages'],
    'examples' => ['recordings' => 'docs/recordings'],
    'workflows' => ['open-ticket' => ['summary' => 's', 'description' => 'd', 'inputs' => ['type' => 'object', 'properties' => []], 'outputs' => ['id' => '$steps.a.outputs.id']], 'named-only' => []],
    'representation' => ['operation_id' => 'controller-method', 'nullable' => 'anyof', 'filters' => 'deepObject', 'enums' => ['naming' => 'x-enumNames', 'components' => false], 'errors' => ['components' => false], 'pagination' => ['components' => false], 'examples' => ['formats' => ['date' => '2001-02-03']]],
    'versioning' => 'date',
    'api_version' => ['header' => 'X-Version'],
];
$lint = ['descriptions' => ['enabled' => true, 'allow' => ['GET /a']], 'leakage' => ['enabled' => false, 'allow' => ['token'], 'patterns' => ['sortcode' => 'a sort code']]];

$config = static fn (array $raw, bool $isOnly = true): DocumentConfig => new DocumentConfig(
    key: 'helpdesk', info: [...['title' => DocumentConfig::DEFAULT_TITLE, 'version' => DocumentConfig::DEFAULT_VERSION], ...$raw['info'] ?? []], servers: $raw['servers'] ?? [],
    security: $raw['security'] ?? [], tags: $raw['tags'] ?? [], representation: $raw['representation'] ?? [], workflows: $raw['workflows'] ?? [],
    versioning: $raw['versioning'] ?? 'none', raw: $raw, isOnlyDocument: $isOnly,
);
$sent = static fn (DocumentConfig $config, array $lint = [], ValueReader $problems = new ValueReader): string => (string) json_encode([
    'facts' => '0.1', 'adapter' => [], 'packages' => (object) [], 'settings' => BundleSettings::write($config, $lint, $problems), 'types' => (object) [], 'operations' => [],
]);

/** What each member of a document's settings that the core asks for is made of. Null is one no bundle has to carry. */
$read = [
    'key' => [],
    'isOnlyDocument' => [],
    'hash' => [],
    'info' => ['info'],
    'servers' => ['servers'],
    'securitySchemes' => ['security.schemes'],
    'documentSecurity' => ['security.document'],
    'tagDefaultStrategy' => ['tags.default_strategy'],
    'tagDefinitions' => ['tags.definitions.*.name', 'tags.definitions.*.summary', 'tags.definitions.*.description', 'tags.definitions.*.parent', 'tags.definitions.*.kind', 'tags.definitions.*.weight'],
    'tagGroups' => [],
    'contentDir' => ['content.dir'],
    'recordingsDir' => ['examples.recordings'],
    'workflows' => ['workflows.*.summary', 'workflows.*.description', 'workflows.*.inputs', 'workflows.*.outputs'],
    'representation' => ['representation.operation_id', 'representation.nullable', 'representation.filters', 'representation.enums.naming', 'representation.enums.components', 'representation.errors.components', 'representation.pagination.components', 'representation.examples.formats'],
    'versioning' => ['versioning'],
    'apiVersion' => [],
    'declaresApiVersion' => [],
    'apiVersionHeader' => ['api_version.header'],
    // Code of the application, so an adapter sends tags as they are published.
    'mapTag' => null,
    'tagMapper' => null,
    // Read while an operation is found, which is the adapter's side.
    'integration' => null,
];

it('has every setting the core asks for, and no other', function () use ($read): void {
    $asked = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src', FilesystemIterator::SKIP_DOTS)) as $file) {
        $source = (string) file_get_contents((string) $file);
        if ($file->getFilename() === 'DocumentConfig.php' || $file->getFilename() === 'BundleSettings.php' || ! preg_match('/DocumentConfig|DocumentContext/', $source)) {
            continue;
        }
        preg_match_all('/(?:\$(?:this->)?(?:context->)?(?:document|config))->(\w+)/', $source, $found);
        array_push($asked, ...$found[1]);
    }
    $members = [...array_map(static fn (ReflectionProperty $property): string => $property->getName(), (new ReflectionClass(DocumentConfig::class))->getProperties(ReflectionProperty::IS_PUBLIC)), ...get_class_methods(DocumentConfig::class)];
    $asked = array_values(array_unique(array_intersect($asked, $members)));

    expect(count($asked))->toBeGreaterThan(15)
        ->and($asked)->toEqualCanonicalizing(array_keys($read))
        ->and(array_merge(...array_values(array_filter($read, is_array(...)))))->toEqualCanonicalizing(BundleSettings::DOCUMENT);
});

it('answers from a bundle what the settings answer', function () use ($read, $document, $lint, $config, $sent): void {
    $direct = $config($document);
    $bundle = FactsBundle::read($sent($direct, $lint));
    $answers = static fn (DocumentConfig $config): array => array_map(static fn (string $member): mixed => match (true) {
        $member === 'tagGroups' => $config->tagGroups(['A', 'B']),
        $member === 'representation' => RepresentationPolicy::fromConfig($config->representation),
        method_exists($config, $member) => $config->{$member}(),
        default => $config->{$member},
    }, array_keys(array_filter($read, is_array(...))));

    expect($bundle->problems())->toBe([])
        ->and($answers($bundle->document))->toEqual($answers($direct))
        ->and($answers($direct))->not->toEqual($answers($config([], false)))
        ->and(DocumentLints::of($bundle->lint ?? []))->toEqual(DocumentLints::of($lint));
});

/** One member more here is one the core answers a default for, in every document made from a bundle. */
it('reads every option of the representation policy', function () use ($document): void {
    $policy = get_object_vars(RepresentationPolicy::fromConfig($document['representation']));
    $default = get_object_vars(new RepresentationPolicy);

    // The wrap of a resource is an integration's, which the adapter reads.
    expect(array_keys(array_filter($policy, static fn (mixed $value, string $option): bool => $value === $default[$option], ARRAY_FILTER_USE_BOTH)))->toBe(['resourceWrap']);
});

it('sends nothing the core does not read', function () use ($document, $config, $sent): void {
    $secret = static fn (array $settings): array => [...$settings, 'note' => 'SECRET'];
    $document = $secret([...$document, 'export' => ['path' => 'SECRET'], 'routes' => ['filter' => 'SECRET'], 'overlays' => ['SECRET'], 'integrations' => ['a' => 'SECRET'], 'webhooks' => ['dir' => 'SECRET'],
        'security' => $secret([...$document['security'], 'auth_middleware' => 'SECRET', 'default' => [['SECRET' => []]]]),
        'tags' => $secret([...$document['tags'], 'mapper' => 'SECRET', 'map' => ['a' => 'SECRET'], 'definitions' => array_map($secret, $document['tags']['definitions'])]),
        'workflows' => array_map($secret, $document['workflows']),
        'representation' => $secret([...$document['representation'], 'enums' => $secret($document['representation']['enums'])]),
        'content' => $secret($document['content']), 'examples' => $secret($document['examples']),
        'api_version' => $secret([...$document['api_version'], 'changes' => ['SECRET']]),
    ]);
    $direct = $config($document);
    $json = $sent($direct, ['leakage' => ['enabled' => true, 'note' => 'SECRET'], 'tags' => ['note' => 'SECRET']]);

    expect($json)->not->toContain('SECRET')
        ->and(FactsBundle::read($json)->document->hash())->toBe($direct->hash());
});

it('keeps what an author left out apart from what they wrote', function () use ($config, $sent): void {
    $stated = static fn (array $raw): array => [($read = FactsBundle::read($sent($config($raw)))->document)->apiVersion(), $read->declaresApiVersion(), $read->info];
    $info = ['title' => 'API Documentation', 'version' => '1.0.0'];

    expect($stated(['api_version' => []]))->toEqual([null, true, $info])
        ->and($stated(['api_version' => [], 'info' => ['version' => '1.0.0']]))->toEqual(['1.0.0', true, $info])
        ->and($stated(['info' => ['version' => '1.0.0']]))->toEqual([null, false, $info]);
});

$deep = array_reduce(range(1, 600), static fn (array $deep): array => [$deep], ['a']);

it('says what it cannot send or read', function (array $raw, ?array $settings, string $problem, array $lint = []) use ($config, $sent): void {
    $reader = new ValueReader;
    if ($settings === null) {
        $read = FactsBundle::read($sent($config($raw), $lint, $reader));
        expect($reader->problems())->toBe([$problem])->and($read->problems())->toBe([]);

        return;
    }
    BundleSettings::read(json_decode((string) json_encode($settings)), $reader);

    expect($reader->problems())->toBe([$problem]);
})->with([
    'a directory of the machine' => [['content' => ['dir' => '/home/a/pages']], null, 'settings.document.content.dir is not a path inside the project.'],
    'one above the project' => [['examples' => ['recordings' => '../recordings']], null, 'settings.document.examples.recordings is not a path inside the project.'],
    'a value nested too deep' => [['info' => ['x-deep' => $deep]], null, 'settings.document.info.x-deep '.UnreadableBundleException::TOO_DEEP.'.'],
    'what is no name in an allow list' => [[], null, 'settings.lint.descriptions.allow.0 is not text.', ['descriptions' => ['allow' => [$deep]]]],
    'what is no label of a pattern' => [[], null, 'settings.lint.leakage.patterns.a is not text.', ['leakage' => ['patterns' => ['a' => $deep]]]],
    'no hash' => [[], ['key' => 'a', 'configHash' => 'abc'], 'settings.configHash is not 64 hexadecimal digits.'],
    'a setting nothing reads' => [[], ['key' => 'a', 'configHash' => str_repeat('a', 64), 'document' => ['tags' => ['map' => ['a' => 'b']]]], 'settings.document.tags.map is not a setting this reads.'],
    'a switch that is none' => [[], ['key' => 'a', 'configHash' => str_repeat('a', 64), 'isOnlyDocument' => 1], 'settings.isOnlyDocument is not true or false.'],
]);

/*
 * A bundle may come from somebody else, and the core then reads the directories it names. So a path is refused on reading
 * as on writing, whatever wrote it, and each other setting of a wrong shape is named rather than taken for one nobody set.
 */
$outside = ['an absolute path' => '/home/a/pages', 'a drive' => 'C:\\pages', 'one that climbs' => 'docs/../../pages', 'a list' => ['/home/a/pages'], 'a number' => 5];
$wrong = [];
foreach (['content.dir', 'examples.recordings'] as $setting) {
    foreach ($outside as $name => $value) {
        $wrong["{$setting} as {$name}"] = [$setting, $value, 'is not a path inside the project'];
    }
}

it('takes no setting of a wrong shape, from either end', function (string $setting, mixed $value, string $problem) use ($config, $sent): void {
    [$section, $member] = [...explode('.', $setting), null];
    $raw = [$section => $member === null ? $value : [$member => $value]];
    $message = ["settings.document.{$setting} {$problem}."];
    $none = FactsBundle::read($sent($config([])))->document;

    $read = FactsBundle::read((string) json_encode(['facts' => '0.1', 'adapter' => (object) [], 'packages' => (object) [], 'types' => (object) [], 'operations' => [], 'settings' => ['key' => 'helpdesk', 'configHash' => str_repeat('a', 64), 'document' => $raw]]));
    expect($read->problems())->toBe($message)
        ->and([$read->document->contentDir(), $read->document->recordingsDir(), $read->document->servers, $read->document->versioning, $read->document->apiVersionHeader()])
        ->toBe([null, null, [], $none->versioning, $none->apiVersionHeader()]);

    if (in_array($section, ['content', 'examples', 'api_version'], true)) {
        $written = $sent($config($raw), problems: $writer = new ValueReader);
        expect($writer->problems())->toBe($message)
            ->and($written)->not->toContain('pages')
            ->and(FactsBundle::read($written)->problems())->toBe([]);
    }
})->with([
    ...$wrong,
    'servers' => ['servers', 'x', 'is not a list of objects'],
    'a server that is a list' => ['servers', [[1]], 'is not a list of objects'],
    'a server' => ['servers', ['x'], 'is not a list of objects'],
    'info' => ['info', ['x'], 'is not an object'],
    'schemes' => ['security.schemes', 'x', 'is not an object'],
    'tags' => ['tags.definitions', 'x', 'is not a list of objects'],
    'a strategy' => ['tags.default_strategy', 'x', 'is not controller or none'],
    'a policy' => ['versioning', 'weekly', 'is not '.implode(' or ', DocumentConfig::VERSIONING_POLICIES)],
    'a header' => ['api_version.header', 5, 'is not text'],
    'a style' => ['representation.nullable', 'x', 'is not '.implode(' or ', RepresentationPolicy::NULLABLE_STYLES)],
    'a section' => ['content', 'x', 'is not an object'],
]);

/*
 * One part of a setting that cannot be used says nothing of the part beside it. What is lost with it could be who may
 * call, and a document would then say that anybody may.
 */
it('leaves out the part that is wrong and keeps what is beside it', function (string $setting, mixed $value, string $problem) use ($config, $sent, $document): void {
    $raw = $document;
    $part = &$raw;
    foreach (explode('.', $setting) as $member) {
        $part = &$part[$member];
    }
    $part = $value;
    unset($part);
    $expected = $document;
    $part = &$expected;
    $members = explode('.', $setting);
    foreach (array_slice($members, 0, -1) as $member) {
        $part = &$part[$member];
    }
    unset($part[$members[count($members) - 1]], $part);

    $read = FactsBundle::read($sent($config($raw), problems: $writer = new ValueReader));
    BundleSettings::read((object) ['key' => 'a', 'configHash' => str_repeat('a', 64), 'document' => $raw], $reader = new ValueReader);

    expect($writer->problems())->toBe(["settings.document.{$setting} {$problem}."])
        ->and($reader->problems())->toBe($writer->problems())
        ->and($read->problems())->toBe([])
        ->and($read->document->raw)->toEqual($expected)
        ->and($read->document->documentSecurity())->toBe([['bearer' => []]]);
})->with([
    'a scheme, in a member of its own' => ['security.schemes.bearer.x-note', $deep, UnreadableBundleException::TOO_DEEP],
    'a server' => ['servers.0.variables', $deep, UnreadableBundleException::TOO_DEEP],
    'the inputs of a workflow' => ['workflows.open-ticket.inputs.properties', $deep, UnreadableBundleException::TOO_DEEP],
    'an output' => ['workflows.open-ticket.outputs.id', $deep, UnreadableBundleException::TOO_DEEP],
    'a scheme that is none' => ['security.schemes.other', 'x', 'is not an object'],
    'what a tag is called' => ['tags.definitions.1.name', 5, 'is not text'],
    'where a tag goes' => ['tags.definitions.0.weight', 'first', 'is not a whole number'],
    'what a tag is under' => ['tags.definitions.1.parent', ['B'], 'is not text'],
    'what a workflow says' => ['workflows.open-ticket.summary', ['s'], 'is not text'],
    'the inputs as a list' => ['workflows.open-ticket.inputs', ['s'], 'is not an object'],
    'an example of a format' => ['representation.examples.formats.date', $deep, 'is not text'],
]);

/** As deep as a bundle may be, counted from the outside: one level less is read, and nothing is written that is not. */
it('takes a setting of every depth a bundle can have', function () use ($config, $sent): void {
    $nested = static fn (int $levels): array => array_reduce(range(2, $levels), static fn (array $inner): array => ['a' => $inner], []);
    // The bundle, its settings, the document and `info` are around it.
    $around = 4;
    foreach ([UnreadableBundleException::MAX_NESTING - $around => [], UnreadableBundleException::MAX_NESTING - $around + 1 => ['settings.document.info.x-a.b '.UnreadableBundleException::TOO_DEEP.'.']] as $levels => $problems) {
        $read = FactsBundle::read($sent($config(['info' => ['x-a.b' => $nested($levels)]]), problems: $writer = new ValueReader));

        expect($writer->problems())->toBe($problems)->and($read->problems())->toBe([]);
    }
});

it('makes nothing of a bundle whose requirement is nested too deep', function () use ($config, $sent, $deep): void {
    $raw = ['security' => ['document' => [['bearer' => $deep]]]];
    $refused = 'settings.document.security.document '.UnreadableBundleException::TOO_DEEP;

    expect(fn () => $sent($config($raw)))->toThrow(UnreadableBundleException::class, $refused)
        ->and(fn () => BundleSettings::read((object) ['document' => $raw], new ValueReader))->toThrow(UnreadableBundleException::class, $refused);
});

/** The requirement stays, for the document's audit to report: without it the document would say that anybody may call. */
it('leaves out no requirement that it cannot read', function (): void {
    $read = BundleSettings::read((object) ['key' => 'a', 'configHash' => str_repeat('a', 64), 'document' => (object) ['security' => (object) ['document' => 5]]], $reader = new ValueReader);

    expect($read->document->documentSecurity())->not->toBeNull()->not->toBe([])
        ->and($reader->problems())->toBe([]);
});

it('reads a directory of the bundle only where it is in the project and can be read', function (string $case, string $contentCode): void {
    $base = sys_get_temp_dir().'/docuccino-settings-'.bin2hex(random_bytes(6));
    mkdir($base.'/outside', recursive: true);
    mkdir($base.'/project');
    file_put_contents($base.'/outside/a.md', '# SECRET');
    $case === 'a link that leads out' ? symlink($base.'/outside', $base.'/project/pages') : mkdir($base.'/project/pages', 0o000);

    try {
        $document = BundleSettings::read((object) ['key' => 'a', 'configHash' => str_repeat('a', 64), 'document' => (object) ['content' => (object) ['dir' => 'pages'], 'examples' => (object) ['recordings' => 'pages']]], new ValueReader)->document;
        [$content, $diagnostics] = (new ContentCompiler($base.'/project'))->compile($document);

        expect($content->pages)->toBe([])
            ->and(array_column($diagnostics, 'code'))->toBe([$contentCode])
            ->and(RecordingStore::for($document, $base.'/project')?->fileNames() ?? [])->toBe([]);
    } finally {
        is_link($base.'/project/pages') ? unlink($base.'/project/pages') : rmdir($base.'/project/pages');
        unlink($base.'/outside/a.md');
        array_map(rmdir(...), [$base.'/outside', $base.'/project', $base]);
    }
})->with([
    'a link that leads out' => ['a link that leads out', 'content.dir-escapes-base'],
    'one it may not open' => ['one it may not open', 'content.dir-unreadable'],
])->skip(fn (): bool => function_exists('posix_geteuid') && posix_geteuid() === 0, 'nothing is unreadable to root');

it('sets every lint a bundle can speak of', function () use ($lint): void {
    $made = array_map(static fn (object $rule): string => $rule::class, DocumentLints::of($lint));

    expect($made)->toHaveCount(count(LintSwitches::DEFAULTS))->toEqualCanonicalizing(shippedLints());
});
