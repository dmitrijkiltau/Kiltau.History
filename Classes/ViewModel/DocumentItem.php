<?php

declare(strict_types=1);

namespace Kiltau\History\ViewModel;

use Neos\Flow\Annotations as Flow;

#[Flow\Proxy(false)]
final readonly class DocumentItem
{
    /**
     * @param array<string,string> $historyArguments arguments to list only the history of this document
     * @param list<EntryItem> $entries
     */
    public function __construct(
        public string $label,
        public string $icon,
        /** Address to open the document in the backend, NULL if it no longer exists */
        public ?string $nodeAddress,
        public array $historyArguments,
        public array $entries = [],
    ) {
    }
}
