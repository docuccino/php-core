<?php

declare(strict_types=1);

namespace Docuccino\Core\TypeGrammar;

use Docuccino\Core\Inference\DType\DType;

/**
 * Reads a type an author wrote in a declaration. What writes the declaration into the document asks this, so it never
 * learns the grammar the type is written in or how a file imports its names.
 *
 * @internal
 */
interface DeclaredTypeParser
{
    public function parseDeclared(string $type): DType;

    /**
     * The same reading, with an unqualified class name resolved as `$file` would: the file the declaration is written
     * in, which is not always the action's. Each parser reads a file once.
     */
    public function forFile(?string $file): self;
}
