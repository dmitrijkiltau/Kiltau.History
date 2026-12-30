<?php

declare(strict_types=1);

namespace Kiltau\History\ViewModel;

use Neos\Flow\Annotations as Flow;

#[Flow\Proxy(false)]
final readonly class ChangesetItem
{
    /**
     * @param list<string> $siteNames the sites that were changed
     * @param list<DocumentSummary> $documents the first few documents
     * @param array<string,string> $detailsArguments
     */
    public function __construct(
        public string $id,
        public \DateTimeImmutable $recordedAt,
        public string $person,
        /** NULL if the live workspace was changed directly */
        public ?string $sourceWorkspace,
        public array $siteNames,
        public array $documents,
        public int $moreDocuments,
        public array $detailsArguments,
        /** Set for the first changeset of a day */
        public ?string $dayHeading,
        /** The most important kind of change, NULL if the changes cancelled each other out */
        public ?string $tone,
    ) {
    }
}
