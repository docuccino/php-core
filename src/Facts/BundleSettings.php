<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Support\ConfiguredKeyword;
use Docuccino\Core\Support\Hydrate;
use stdClass;

/**
 * The settings a document is made with, as a bundle carries them: those of {@see DOCUMENT} and {@see LINT} and nothing
 * else, each where `docuccino.yaml` has it. A bundle can leave the machine, and the rest of that file may say what its
 * author never meant to publish. `BundleSettingsTest` holds the lists to what the core reads.
 *
 * @internal
 */
final readonly class BundleSettings
{
    /** Of the entry of a document. A `*` is every member, under any name. */
    public const array DOCUMENT = [
        'info',
        'servers',
        'security.schemes',
        'security.document',
        'tags.default_strategy',
        'tags.definitions.*.name',
        'tags.definitions.*.summary',
        'tags.definitions.*.description',
        'tags.definitions.*.parent',
        'tags.definitions.*.kind',
        'tags.definitions.*.weight',
        'content.dir',
        'examples.recordings',
        'workflows.*.summary',
        'workflows.*.description',
        'workflows.*.inputs',
        'workflows.*.outputs',
        'representation.operation_id',
        'representation.nullable',
        'representation.filters',
        'representation.enums.naming',
        'representation.enums.components',
        'representation.errors.components',
        'representation.pagination.components',
        'representation.examples.formats',
        'versioning',
        'api_version.header',
    ];

    /** Of `lint`, which is one for every document. */
    public const array LINT = ['*.enabled', '*.allow', 'leakage.patterns'];

    /**
     * What a setting has to be to be written or read; any other value is left out with a problem, and answers as one
     * nobody set. A list names what it may say. What may hold a value of any shape has a row for each part, so one
     * nested too deep costs that part and not what is beside it. `security.document` is not here: the audit of the
     * document reports what is wrong in it, and leaving it out would say that anybody may call.
     */
    private const array SHAPES = ['document' => [
        'info' => 'an object',
        'info.title' => 'text',
        'info.version' => 'text',
        'info.*' => 'anything',
        'servers' => 'a list of objects',
        'servers.*.*' => 'anything',
        'security.schemes' => 'an object',
        'security.schemes.*' => 'an object',
        'security.schemes.*.*' => 'anything',
        'tags.default_strategy' => DocumentConfig::TAG_STRATEGIES,
        'tags.definitions' => 'a list of objects',
        'tags.definitions.*.name' => 'text',
        'tags.definitions.*.summary' => 'text',
        'tags.definitions.*.description' => 'text',
        'tags.definitions.*.parent' => 'text',
        'tags.definitions.*.kind' => 'text',
        'tags.definitions.*.weight' => 'a whole number',
        'content.dir' => 'a path inside the project',
        'examples.recordings' => 'a path inside the project',
        'workflows.*' => 'an object',
        'workflows.*.summary' => 'text',
        'workflows.*.description' => 'text',
        'workflows.*.inputs' => 'an object',
        'workflows.*.inputs.*' => 'anything',
        'workflows.*.outputs' => 'an object',
        'workflows.*.outputs.*' => 'anything',
        'representation.operation_id' => RepresentationPolicy::OPERATION_IDS,
        'representation.nullable' => RepresentationPolicy::NULLABLE_STYLES,
        'representation.filters' => RepresentationPolicy::FILTER_STYLES,
        'representation.enums.naming' => RepresentationPolicy::ENUM_NAMINGS,
        'representation.enums.components' => 'true or false',
        'representation.errors.components' => 'true or false',
        'representation.pagination.components' => 'true or false',
        'representation.examples.formats' => 'an object',
        'representation.examples.formats.*' => 'text',
        'versioning' => DocumentConfig::VERSIONING_POLICIES,
        'api_version.header' => 'text',
    ], 'lint' => [
        '*.enabled' => 'true or false',
        '*.allow' => 'a list',
        '*.allow.*' => 'text',
        'leakage.patterns' => 'an object',
        'leakage.patterns.*' => 'text',
    ]];

    /** @param  array<string, mixed>  $lint */
    private function __construct(public DocumentConfig $document, public array $lint) {}

    /**
     * @param  array<string, mixed>  $lint  the `lint` of `docuccino.yaml`
     * @return array<string, mixed>
     */
    public static function write(DocumentConfig $document, array $lint, ValueReader $problems): array
    {
        $info = $document->info;
        foreach (['title' => DocumentConfig::DEFAULT_TITLE, 'version' => DocumentConfig::DEFAULT_VERSION] as $member => $default) {
            // Nobody stated it, and for a version that is a fact of its own ({@see DocumentConfig::statedVersion()}).
            if (($info[$member] ?? null) === $default && ! is_string(Hydrate::map($document->raw['info'] ?? null)[$member] ?? null)) {
                unset($info[$member]);
            }
        }

        $settings = self::usable([
            ...$document->raw,
            'info' => $info,
            'servers' => $document->servers,
            'security' => $document->security,
            'tags' => $document->tags,
            'representation' => $document->representation,
            'workflows' => $document->workflows,
            'versioning' => $document->versioning,
        ], 'document', $problems);

        return [
            'key' => $document->key,
            'configHash' => $document->hash(),
            'isOnlyDocument' => $document->isOnlyDocument,
            'document' => (object) [
                ...array_filter($settings, static fn (mixed $setting): bool => $setting !== [] && $setting !== null),
                // That it is there says the document is a version of an API, whatever is in it.
                ...($document->declaresApiVersion() ? ['api_version' => (object) ($settings['api_version'] ?? [])] : []),
            ],
            'lint' => (object) self::usable($lint, 'lint', $problems),
        ];
    }

    public static function read(mixed $value, ValueReader $reader): self
    {
        $sent = $reader->object($value, 'settings') ?? [];
        $reader->reportUnread($sent, ['key', 'configHash', 'isOnlyDocument', 'document', 'lint'], 'settings');
        $key = $reader->text($sent, 'key', 'settings') ?? 'default';
        $hash = $reader->text($sent, 'configHash', 'settings');
        if ($hash !== null && preg_match('/\A[0-9a-f]{64}\z/', $hash) !== 1) {
            $reader->report('settings.configHash', 'is not 64 hexadecimal digits');
            $hash = null;
        }

        $document = self::section($sent, 'document', $reader);
        $info = Hydrate::map($document['info'] ?? null);

        return new self(new DocumentConfig(
            key: $key,
            info: [
                ...$info,
                'title' => is_string($info['title'] ?? null) ? $info['title'] : DocumentConfig::DEFAULT_TITLE,
                'version' => is_string($info['version'] ?? null) ? $info['version'] : DocumentConfig::DEFAULT_VERSION,
            ],
            servers: Hydrate::listOfMaps($document['servers'] ?? null) ?? [],
            security: Hydrate::map($document['security'] ?? null),
            tags: Hydrate::map($document['tags'] ?? null),
            representation: Hydrate::map($document['representation'] ?? null),
            workflows: Hydrate::map($document['workflows'] ?? null),
            versioning: ConfiguredKeyword::read($document, 'versioning', DocumentConfig::VERSIONING_DEFAULT, DocumentConfig::VERSIONING_POLICIES)->keyword,
            raw: $document,
            isOnlyDocument: $reader->flag($sent, 'isOnlyDocument', 'settings') ?? false,
            configHash: $hash,
        ), self::section($sent, 'lint', $reader));
    }

    /**
     * @param  array<array-key, mixed>  $sent
     * @param  'document'|'lint'  $section
     * @return array<string, mixed>
     */
    private static function section(array $sent, string $section, ValueReader $reader): array
    {
        $settings = array_key_exists($section, $sent) ? $reader->object($sent[$section], "settings.{$section}") : [];

        return self::usable(Hydrate::map(self::asYaml($settings)), $section, $reader, reportsUnread: true);
    }

    /**
     * What can be used of the settings, and a problem for what cannot. Both ends go through here, so what is written is
     * what is read.
     *
     * @param  array<string, mixed>  $settings
     * @param  'document'|'lint'  $section
     * @return array<string, mixed>
     *
     * @throws UnreadableBundleException where who may call is nested too deep, as no part of that can be left out safely
     */
    private static function usable(array $settings, string $section, ValueReader $problems, bool $reportsUnread = false): array
    {
        foreach (self::SHAPES[$section] as $path => $shape) {
            $settings = Hydrate::map(self::shaped($settings, explode('.', $path), $shape, "settings.{$section}", $problems));
        }

        $picked = Hydrate::map(self::picked($settings, $section === 'lint' ? self::LINT : self::DOCUMENT));
        foreach ($reportsUnread ? self::lost($settings, $picked, "settings.{$section}") : [] as $at) {
            $problems->report($at, 'is not a setting this reads');
        }

        $required = Hydrate::map($picked['security'] ?? null)['document'] ?? null;
        if (is_array($required) && TypeReader::nestsPast($required, UnreadableBundleException::MAX_NESTING - 4)) {
            throw UnreadableBundleException::tooDeep("settings.{$section}.security.document");
        }

        return $picked;
    }

    /**
     * The value without what is at the path, where that has another shape or nothing in it.
     *
     * @param  list<string>  $path
     * @param  string|list<string>  $shape
     * @param  int  $levels  how many a bundle has left for this value
     */
    private static function shaped(mixed $value, array $path, string|array $shape, string $at, ValueReader $problems, int $levels = UnreadableBundleException::MAX_NESTING - 2): mixed
    {
        if ($value === null) {
            return null;
        }
        if ($path === []) {
            if (is_array($value) && $shape === 'anything' && TypeReader::nestsPast($value, $levels)) {
                $problems->report($at, UnreadableBundleException::TOO_DEEP);

                return null;
            }

            $isObject = static fn (mixed $value): bool => is_array($value) && ($value === [] || ! array_is_list($value));
            $fits = match ($shape) {
                'anything' => true,
                'an object' => $isObject($value),
                'a list' => is_array($value) && array_is_list($value),
                'a list of objects' => is_array($value) && array_is_list($value) && array_all($value, $isObject),
                'text' => is_string($value),
                'a whole number' => is_int($value),
                'true or false' => is_bool($value),
                'a path inside the project' => $value === '' || (is_string($value) && preg_match(ValueReader::TEXT, $value) === 1 && ValueReader::isInProject($value)),
                default => is_array($shape) && in_array($value, $shape, true),
            };
            if (! $fits) {
                $problems->report($at, 'is not '.(is_array($shape) ? implode(' or ', $shape) : $shape));
            }

            return $fits ? $value : null;
        }
        if (! is_array($value)) {
            $problems->report($at, 'is not an object');

            return null;
        }

        $isList = array_is_list($value);
        $inner = array_slice($path, 1);
        foreach ($path[0] === '*' ? array_keys($value) : array_keys(array_intersect_key($value, [$path[0] => true])) as $member) {
            // A key with nothing after it stays: a workflow may be no more than its name.
            if ($value[$member] !== null) {
                $value[$member] = self::shaped($value[$member], $inner, $shape, "{$at}.{$member}", $problems, $levels - 1);
                if ($value[$member] === null) {
                    unset($value[$member]);
                }
            }
        }

        return $isList ? array_values($value) : $value;
    }

    /** With an empty map as YAML has it here, which is an empty array. */
    private static function asYaml(mixed $value): mixed
    {
        $value = $value instanceof stdClass ? get_object_vars($value) : $value;

        return is_array($value) ? array_map(self::asYaml(...), $value) : $value;
    }

    /**
     * What is at the paths, and around it as little as it takes to say where.
     *
     * @param  array<array-key, mixed>  $settings
     * @param  list<string>  $paths
     * @return array<array-key, mixed>
     */
    private static function picked(array $settings, array $paths): array
    {
        $rest = [];
        foreach ($paths as $path) {
            [$member, $inner] = [...explode('.', $path, 2), null];
            $rest[$member][] = $inner;
        }

        $picked = [];
        foreach ($settings as $member => $value) {
            $inner = [...$rest[$member] ?? [], ...$rest['*'] ?? []];
            if (in_array(null, $inner, true)) {
                $picked[$member] = $value;
            } elseif ($inner !== []) {
                // That it is there can say something, such as a workflow with a name and no more.
                $picked[$member] = is_array($value) ? self::picked($value, $inner) : [];
            }
        }

        return $picked;
    }

    /**
     * @param  array<array-key, mixed>  $sent
     * @param  array<array-key, mixed>  $read
     * @return list<string>
     */
    private static function lost(array $sent, array $read, string $at): array
    {
        $lost = [];
        foreach ($sent as $member => $value) {
            if (! array_key_exists($member, $read)) {
                $lost[] = "{$at}.{$member}";
            } elseif (is_array($value) && is_array($read[$member])) {
                array_push($lost, ...self::lost($value, $read[$member], "{$at}.{$member}"));
            }
        }

        return $lost;
    }
}
