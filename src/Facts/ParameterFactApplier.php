<?php

declare(strict_types=1);

namespace Docuccino\Core\Facts;

use Docuccino\Core\Draft\OperationDraft;

/**
 * Writes a {@see ParameterFact} onto the operation it belongs to, at the layer the fact names. Every
 * producer's fact is written alike: this never asks who sent it.
 *
 * @internal
 */
final class ParameterFactApplier
{
    public static function apply(ParameterFact $fact, OperationDraft $operation): void
    {
        $parameter = $operation->parameter($fact->in, $fact->name);
        $parameter->setRequired($fact->required, $fact->by);
        $parameter->setDescription($fact->description, $fact->by);

        foreach ($fact->notes as $note) {
            $parameter->declareDescriptionNote($note, $fact->by, inOwnDescription: str_contains($fact->description ?? '', $note));
        }

        $parameter->schema()->set('type', match ($fact->scalar) {
            'string' => 'string',
            'int' => 'integer',
        }, $fact->by);
    }
}
