<?php

declare(strict_types=1);

namespace Kiltau\History\ViewModel;

use Neos\Flow\Annotations as Flow;

#[Flow\Proxy(false)]
final readonly class ChangesetItem
{
    /**
     * @param list<string> $documentLabels the first few documents
     * @param array<string,string> $detailsArguments
     */
    public function __construct(
        public string $id,
        public \DateTimeImmutable $recordedAt,
        public string $person,
        /** NULL if the live workspace was changed directly */
        public ?string $sourceWorkspace,
        public array $documentLabels,
        public int $moreDocuments,
        public array $detailsArguments,
    ) {
    }
}
