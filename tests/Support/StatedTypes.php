<?php

declare(strict_types=1);

namespace Docuccino\Core\Tests\Support;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Extensions\Contracts\SchemaContext;
use Docuccino\Core\Extensions\Schema\NamedTypes;
use Docuccino\Core\Inference\ClassMetadata;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\EnumT;
use Docuccino\Core\Inference\DType\NullT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\DType\UnionT;
use Docuccino\Core\Inference\PropertyMetadata;

/**
 * An enum, `Billing.Status`, an object, `Billing.Invoice`, and `Billing.Document`, which is only ever that object.
 * No PHP class declares any of them, and every question asked is noted. An answer that reaches a schema built over
 * this came through the lookup, because PHP has none to give.
 */
final class StatedTypes implements NamedTypes
{
    public const string ENUM = 'Billing.Status';

    public const string OBJECT = 'Billing.Invoice';

    /** Sent as a string. */
    public const string PLAIN = 'Billing.Reference';

    public const string SEALED = 'Billing.Document';

    /** @var list<string> */
    public array $asked = [];

    public function isEnum(string $name): bool
    {
        return $this->knows($name, __FUNCTION__);
    }

    public function isIntBacked(string $name): bool
    {
        return $this->knows($name, __FUNCTION__);
    }

    public function enumValues(string $name): array
    {
        return $this->knows($name, __FUNCTION__) ? [0, 1] : [];
    }

    public function enumNames(string $name): array
    {
        return $this->knows($name, __FUNCTION__) ? ['Open', 'Settled'] : [];
    }

    public function enumDescriptions(string $name): array
    {
        return [$this->knows($name, __FUNCTION__) ? ['0' => 'Still owed.', '1' => 'Paid in full.'] : [], []];
    }

    public function enumFile(string $name): ?string
    {
        return $this->knows($name, __FUNCTION__) ? 'billing/cases' : null;
    }

    public function declarationFiles(string $name): array
    {
        return $this->knows($name, __FUNCTION__) ? ['billing/status'] : [];
    }

    public function description(string $name): array
    {
        return [$this->knows($name, __FUNCTION__) ? 'Whether an invoice is paid.' : null, []];
    }

    public function componentName(string $name): string
    {
        return $this->knows($name, __FUNCTION__) ? 'InvoiceStatus' : str_replace('Billing.', '', $name);
    }

    public function publishedId(string $name, string $facet = ''): string
    {
        return ($this->knows($name, __FUNCTION__) ? 'billing-status' : $name).($facet === '' ? '' : '#'.$facet);
    }

    public function unreadableIdentity(string $name): array
    {
        $this->knows($name, __FUNCTION__);

        return [];
    }

    public function publishableName(string $name): string
    {
        $this->knows($name, __FUNCTION__);

        return 'the invoice';
    }

    public function plainValue(string $name): ?array
    {
        return $this->knows($name, __FUNCTION__, self::PLAIN) ? ['type' => 'string'] : null;
    }

    public function sealed(string $name): ?array
    {
        return $this->knows($name, __FUNCTION__, self::SEALED) ? [[new ClassT(self::OBJECT)], []] : null;
    }

    public function properties(string $name, SchemaContext $context): ClassMetadata
    {
        return new ClassMetadata($name, $this->knows($name, __FUNCTION__, self::OBJECT) ? [
            new PropertyMetadata('number', ScalarT::int(), summary: 'From a comment.', example: 'n/a'),
            new PropertyMetadata('status', new EnumT(self::ENUM)),
            new PropertyMetadata('replaces', UnionT::of([new ClassT(self::OBJECT), new NullT])),
            new PropertyMetadata('margin', ScalarT::int()),
            new PropertyMetadata('ledger', ScalarT::string()),
        ] : [], dependencyFiles: ['billing/shape']);
    }

    public function hiddenProperties(string $name): array
    {
        return $this->knows($name, __FUNCTION__, self::OBJECT) ? ['margin'] : [];
    }

    public function hidesProperty(string $name, string $property): bool
    {
        return $this->knows($name, __FUNCTION__, self::OBJECT) && $property === 'ledger';
    }

    public function unmatchedHidden(string $name, array $considered): array
    {
        $this->knows($name, __FUNCTION__);

        return [self::report('hidden.'.implode('.', $considered))];
    }

    public function writesProperty(string $name, string $property, ?bool $initialised): ?bool
    {
        return $this->knows($name, __FUNCTION__, self::OBJECT) ?: null;
    }

    public function defaultsProperty(string $name, string $property): bool
    {
        return $this->knows($name, __FUNCTION__, self::OBJECT) && $property === 'status';
    }

    public function propertyProse(string $name, array $published): array
    {
        return [$this->knows($name, __FUNCTION__, self::OBJECT) ? ['number' => ['description' => 'Unique per customer.', 'example' => 7]] : [], [self::report('prose.'.implode('.', $published))]];
    }

    public function mockHints(string $name, array $published): array
    {
        return [$this->knows($name, __FUNCTION__, self::OBJECT) ? ['number' => ['faker' => 'randomNumber']] : [], [self::report('mock.'.implode('.', $published))]];
    }

    private static function report(string $code): Diagnostic
    {
        return new Diagnostic(severity: Severity::Warning, code: $code, message: $code);
    }

    private function knows(string $name, string $question, string $known = self::ENUM): bool
    {
        $this->asked[] = $question;

        return $name === $known;
    }
}
