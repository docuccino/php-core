<?php

declare(strict_types=1);

namespace Docuccino\Core\Lint;

use Docuccino\Core\Extensions\Contracts\DocumentTransformer;
use Docuccino\Core\Support\Hydrate;

/**
 * The document lints, each with what the `lint` of `docuccino.yaml` says of it.
 *
 * @internal
 */
final class DocumentLints
{
    /**
     * @param  array<string, mixed>  $lint
     * @return list<DocumentTransformer>
     */
    public static function of(array $lint): array
    {
        return [
            new ExampleSchemaLint(self::rule($lint, 'examples')),
            new MissingDescriptionLint(self::rule($lint, 'descriptions')),
            new OperationIdStyleLint(self::rule($lint, 'operation_ids')),
            new SensitiveFieldLint(LeakageOptions::fromConfig(Hydrate::map($lint['leakage'] ?? null))),
            new UndocumentedTagLint(self::rule($lint, 'tags')),
            new UnpinnedRedirectLint(self::rule($lint, 'unpinned_redirect')),
            new VacuousUnionLint(self::rule($lint, 'vacuous_union')),
        ];
    }

    /**
     * One `lint.<key>` bag as rule options. The rule's own answer when the key is absent comes from
     * {@see LintSwitches::DEFAULTS}, so a config file predating the rule keeps whatever shipped with it.
     *
     * @param  array<string, mixed>  $lint
     * @param  key-of<LintSwitches::DEFAULTS>  $key
     */
    public static function rule(array $lint, string $key): LintRuleOptions
    {
        $rule = Hydrate::map($lint[$key] ?? null);
        $allow = is_array($rule['allow'] ?? null) ? array_values(array_filter($rule['allow'], is_string(...))) : [];

        return new LintRuleOptions(
            enabled: LintSwitches::enabled($key, $rule),
            allow: $allow,
        );
    }
}
