<?php

declare(strict_types=1);

namespace Docuccino\Core\Tests\Fixtures;

use Docuccino\Attributes\Description;
use Docuccino\Attributes\Example;
use Docuccino\Attributes\Hidden;
use Docuccino\Attributes\Mock;

/**
 * One property every layer writes to, and one declaration per reader that it cannot honour, so the order the
 * layers run in shows in the schema and in the reports. Only ever reflected.
 */
#[Hidden('renamed_since')]
#[Mock(faker: 'word', property: 'nowhere')]
#[Description(file: 'docs/layered.md')]
final class LayeredNode
{
    public function __construct(
        #[Description(text: 'From the attribute.')]
        #[Example('attribute')]
        #[Mock(faker: 'slug')]
        public string $title,
        #[Example]
        #[Mock]
        public int $renewals,
        public FiledNode $filed,
        public string $sort = 'asc',
    ) {}
}
