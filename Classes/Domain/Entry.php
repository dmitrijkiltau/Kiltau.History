<?php

declare(strict_types=1);

namespace Kiltau\History\Domain;

use Neos\Flow\Annotations as Flow;

/**
 * What one event changed on one node.
 */
#[Flow\Proxy(false)]
final readonly class Entry
{
    /**
     * @param array<string,array<string,string>> $dimensions coordinates of the affected dimension space points, indexed by hash
     * @param list<Change> $changes
     */
    public function __construct(
        public int $sequenceNumber,
        public string $changesetId,
        public EntryKind $kind,
        public ?string $nodeAggregateId,
        public ?string $nodeTypeName,
        public bool $isTethered,
        public ?string $label,
        public ?string $documentId,
        public ?string $documentLabel,
        public array $dimensions,
        public ?string $authorId,
        public ?\DateTimeImmutable $editedAt,
        public array $changes,
        /** NULL if the changes do not belong to a site */
        public ?string $siteId = null,
    ) {
    }

    public function isTechnical(): bool
    {
        return $this->kind->isTechnical($this->isTethered);
    }

    /**
     * Continues this entry with a later one: its changes are added, and its label, document and edit time win.
     */
    public function mergedWith(self $later): self
    {
        $changes = [];
        foreach ($this->changes as $change) {
            $changes[$change->key()] = $change;
        }
        foreach ($later->changes as $change) {
            $changes[$change->key()] = isset($changes[$change->key()])
                ? $changes[$change->key()]->withAfter($change->after)
                : $change;
        }
        return new self(
            $this->sequenceNumber,
            $this->changesetId,
            $this->kind,
            $this->nodeAggregateId,
            $later->nodeTypeName ?? $this->nodeTypeName,
            $this->isTethered,
            $later->label ?? $this->label,
            $later->documentId ?? $this->documentId,
            $later->documentLabel ?? $this->documentLabel,
            $this->dimensions,
            $this->authorId,
            $later->editedAt ?? $this->editedAt,
            array_values($changes),
            $later->siteId ?? $this->siteId,
        );
    }

    /**
     * @param list<Change> $changes
     */
    public function withChanges(array $changes): self
    {
        return new self(...array_merge(get_object_vars($this), ['changes' => $changes]));
    }
}
