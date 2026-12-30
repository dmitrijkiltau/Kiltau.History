<?php

declare(strict_types=1);

namespace Kiltau\History\ViewModel;

use Neos\Flow\Annotations as Flow;

#[Flow\Proxy(false)]
final readonly class EntryItem
{
    /**
     * @param list<string> $dimensions
     * @param list<ChangeItem> $changes
     */
    public function __construct(
        public string $kind,
        public string $icon,
        public string $label,
        public string $nodeTypeLabel,
        public array $dimensions,
        public string $author,
        public ?\DateTimeImmutable $editedAt,
        public array $changes,
        /** Explains why values are missing */
        public ?string $notice,
    ) {
    }
}
