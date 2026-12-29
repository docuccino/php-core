<?php

declare(strict_types=1);

namespace Docuccino\Core\Tests\Support;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Extensions\Contracts\SchemaContext;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\TypeEngine;

/**
 * A context somebody outside this repository wrote against the published interface. It lists the methods that
 * interface has today, so one added there stops this class loading, as it would stop theirs.
 */
final class OutsideSchemaContext implements SchemaContext
{
    public function __construct(private readonly SchemaContext $inner) {}

    public function convert(DType $type): array
    {
        return $this->inner->convert($type);
    }

    public function convertMember(DType $member): array
    {
        return $this->inner->convertMember($member);
    }

    public function reference(string $name, array $schema, ?string $schemaId = null): array
    {
        return $this->inner->reference($name, $schema, $schemaId);
    }

    public function reserveComponentName(string $name, string $schemaId): string
    {
        return $this->inner->reserveComponentName($name, $schemaId);
    }

    public function engine(): TypeEngine
    {
        return $this->inner->engine();
    }

    public function atRoot(): bool
    {
        return $this->inner->atRoot();
    }

    public function depth(): int
    {
        return $this->inner->depth();
    }

    public function describesRequest(): bool
    {
        return $this->inner->describesRequest();
    }

    public function dependsOn(string ...$files): void
    {
        $this->inner->dependsOn(...$files);
    }

    public function representation(): RepresentationPolicy
    {
        return $this->inner->representation();
    }

    public function lowerConfidence(float $confidence): void
    {
        $this->inner->lowerConfidence($confidence);
    }

    public function diagnostic(Diagnostic $diagnostic): void
    {
        $this->inner->diagnostic($diagnostic);
    }
}
