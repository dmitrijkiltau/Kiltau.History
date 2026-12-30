<?php

declare(strict_types=1);

namespace Kiltau\History\ViewModel;

use Neos\Flow\Annotations as Flow;

/**
 * What a changeset did to one document, in short
 */
#[Flow\Proxy(false)]
final readonly class DocumentSummary
{
    /**
     * @param array<string,int> $kinds number of entries by kind, empty if they cancelled each other out
     * @param list<string> $properties labels of the first few changed properties
     */
    public function __construct(
        public string $label,
        public array $kinds,
        public array $properties,
        public int $moreProperties,
    ) {
    }
}
