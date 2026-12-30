<?php

declare(strict_types=1);

namespace Kiltau\History\Service;

use Kiltau\History\Domain\ChangedDocument;
use Kiltau\History\Domain\Changeset;
use Kiltau\History\Domain\ChangeType;
use Kiltau\History\Domain\Cursor;
use Kiltau\History\Domain\Entry;
use Kiltau\History\Domain\EntryKind;
use Kiltau\History\Domain\EntryMerger;
use Kiltau\History\Domain\HistoryFilter;
use Kiltau\History\Domain\RestoreResult;
use Kiltau\History\Projection\HistoryFinder;
use Kiltau\History\ViewModel\ChangesetItem;
use Kiltau\History\ViewModel\DocumentItem;
use Kiltau\History\ViewModel\DocumentSummary;
use Kiltau\History\ViewModel\EntryItem;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentGraphInterface;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAddress;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\Domain\Service\WorkspaceService;

/**
 * Prepares the history for the module and leaves out what the user may not see
 */
#[Flow\Scope('singleton')]
class HistoryPresenter
{
    private const int DOCUMENTS_PER_CHANGESET = 3;
    private const int PROPERTIES_PER_DOCUMENT = 3;

    /** The kind that characterises a changeset is the first of these it contains */
    private const array KINDS_BY_IMPORTANCE = [
        EntryKind::Deleted,
        EntryKind::Purged,
        EntryKind::Created,
        EntryKind::Translated,
        EntryKind::Restored,
        EntryKind::Moved,
        EntryKind::Changed,
        EntryKind::TypeChanged,
        EntryKind::Renamed,
        EntryKind::Shown,
        EntryKind::Tagged,
        EntryKind::Untagged,
        EntryKind::Hidden,
        EntryKind::Structure,
    ];

    #[Flow\Inject]
    protected WorkspaceService $workspaceService;

    #[Flow\Inject]
    protected Labels $labels;

    #[Flow\Inject]
    protected SiteRepository $siteRepository;

    #[Flow\Inject]
    protected ChangeRenderer $changeRenderer;

    #[Flow\Inject]
    protected Restorer $restorer;

    /**
     * The sites the user may see, and those to leave out of everything
     *
     * @return array{visible: array<string,string>, hidden: list<string>} visible names are indexed by site node id
     */
    public function sites(ContentRepository $contentRepository, LiveNodes $liveNodes): array
    {
        $finder = $contentRepository->projectionState(HistoryFinder::class);
        $visible = [];
        $hidden = [];
        foreach ($finder->findSiteIds() as $siteId) {
            if (!$liveNodes->canAccessSite($siteId)) {
                $hidden[] = $siteId;
                continue;
            }
            $nodeName = $liveNodes->nodeName($siteId);
            $visible[$siteId] = ($nodeName === null ? null : $this->siteRepository->findOneByNodeName($nodeName)?->getName())
                ?? $finder->findLatestDocumentLabel($siteId)
                ?? $this->labels->translate('document.untitled');
        }
        natcasesort($visible);
        return ['visible' => $visible, 'hidden' => $hidden];
    }

    /**
     * @param array<string,string> $siteNames names by site node id, empty if the list shows no sites
     * @param Cursor|null $before where the list shown so far ends
     * @return array{items: list<ChangesetItem>, next: string|null} next is the cursor for the older changesets
     */
    public function changesets(ContentRepository $contentRepository, LiveNodes $liveNodes, HistoryFilter $filter, array $siteNames, int $limit, ?Cursor $before = null): array
    {
        $finder = $contentRepository->projectionState(HistoryFinder::class);
        // one more than shown tells whether there are older ones, without counting all of them
        $found = $finder->findChangesets($filter, $limit + 1, $before);
        $changesets = array_slice($found, 0, $limit);
        $ids = array_map(static fn (Changeset $changeset) => $changeset->id, $changesets);
        $documents = $finder->findDocuments($ids, $filter);

        $shownIds = [];
        foreach ($documents as $changesetDocuments) {
            foreach (array_slice($changesetDocuments, 0, self::DOCUMENTS_PER_CHANGESET) as $document) {
                $shownIds[] = $document->id;
            }
        }
        $entries = [];
        foreach ($finder->findEntriesOfDocuments($ids, $shownIds, $filter) as $entry) {
            $entries[$entry->changesetId][] = $entry;
        }

        $day = $before?->recordedAt->format('Y-m-d');
        $items = [];
        foreach ($changesets as $changeset) {
            $changesetDocuments = $documents[$changeset->id] ?? [];
            $firstDocuments = array_slice($changesetDocuments, 0, self::DOCUMENTS_PER_CHANGESET);
            // merged like the details, so that the list does not name changes that they leave out
            $entriesByDocument = [];
            foreach (EntryMerger::merge($entries[$changeset->id] ?? []) as $entry) {
                $entriesByDocument[$entry->documentId ?? ''][] = $entry;
            }
            $kinds = [];
            $summaries = [];
            foreach ($firstDocuments as $document) {
                $documentEntries = $entriesByDocument[$document->id ?? ''] ?? [];
                array_push($kinds, ...array_map(static fn (Entry $entry) => $entry->kind, $documentEntries));
                $summaries[] = $this->summary($contentRepository, $liveNodes, $document, $documentEntries);
            }
            $previousDay = $day;
            $day = $changeset->recordedAt->format('Y-m-d');
            $items[] = new ChangesetItem(
                id: $changeset->id,
                recordedAt: $changeset->recordedAt,
                person: $this->labels->person($changeset->userId),
                sourceWorkspace: $this->workspaceTitle($contentRepository, $changeset->sourceWorkspaceName),
                siteNames: array_values(array_intersect_key(
                    $siteNames,
                    array_flip(array_filter(array_map(static fn (ChangedDocument $document) => $document->siteId, $changesetDocuments)))
                )),
                documents: $summaries,
                moreDocuments: count($changesetDocuments) - count($firstDocuments),
                detailsArguments: ['changeset' => $changeset->id, ...$filter->toArguments()],
                dayHeading: $day === $previousDay ? null : $this->labels->day($changeset->recordedAt),
                tone: $this->tone($kinds),
            );
        }

        $last = $changesets[array_key_last($changesets) ?? 0] ?? null;
        return [
            'items' => $items,
            'next' => count($found) > $limit && $last !== null
                ? (new Cursor($last->recordedAt, $last->sequenceNumber))->toString()
                : null,
        ];
    }

    /**
     * The documents of the latest changes, without those the user may not see
     *
     * @param list<string> $hiddenSiteIds
     * @return list<array{label: string, arguments: array<string,string>, id: string}>
     */
    public function recentDocuments(ContentRepository $contentRepository, LiveNodes $liveNodes, array $hiddenSiteIds, int $limit): array
    {
        $documents = [];
        foreach ($contentRepository->projectionState(HistoryFinder::class)->findRecentDocuments($hiddenSiteIds, $limit) as $document) {
            if ($document->id === null || $liveNodes->visibility($document->id) === NodeVisibility::Nothing) {
                continue;
            }
            $documents[] = [
                'id' => $document->id,
                'label' => $this->documentLabel($liveNodes, $document->id, $document->label),
                'arguments' => HistoryFilter::create()->withDocument($document->id)->toArguments(),
            ];
        }
        return $documents;
    }

    /**
     * @param list<Entry> $entries merged entries of one document, empty if they cancelled each other out
     */
    private function summary(ContentRepository $contentRepository, LiveNodes $liveNodes, ChangedDocument $document, array $entries): DocumentSummary
    {
        $kinds = [];
        $properties = [];
        foreach ($entries as $entry) {
            $kinds[$entry->kind->value] = ($kinds[$entry->kind->value] ?? 0) + 1;
            // like the details, name what was changed only where its values may be seen
            if ($entry->kind !== EntryKind::Changed
                || $liveNodes->visibility($entry->nodeAggregateId, array_keys($entry->dimensions)) !== NodeVisibility::Everything
            ) {
                continue;
            }
            $nodeType = $entry->nodeTypeName === null ? null : $contentRepository->getNodeTypeManager()->getNodeType($entry->nodeTypeName);
            foreach ($entry->changes as $change) {
                $properties[] = $this->changeRenderer->label($change, $nodeType, $contentRepository);
            }
        }
        $properties = array_values(array_unique($properties));
        return new DocumentSummary(
            label: $this->documentLabel($liveNodes, $document->id, $document->label),
            kinds: $kinds,
            properties: array_slice($properties, 0, self::PROPERTIES_PER_DOCUMENT),
            moreProperties: max(0, count($properties) - self::PROPERTIES_PER_DOCUMENT),
        );
    }

    /**
     * @param list<EntryKind> $kinds
     */
    private function tone(array $kinds): ?string
    {
        foreach (self::KINDS_BY_IMPORTANCE as $kind) {
            if (in_array($kind, $kinds, true)) {
                return $kind->value;
            }
        }
        return null;
    }

    /**
     * @return array{items: list<DocumentItem>, total: int}
     */
    public function documents(ContentRepository $contentRepository, LiveNodes $liveNodes, HistoryFilter $filter, string $changesetId, int $limit, int $offset): array
    {
        $entries = EntryMerger::merge($contentRepository->projectionState(HistoryFinder::class)->findEntries($changesetId, $filter));
        /** @var array<string,list<Entry>> $entriesByDocument */
        $entriesByDocument = [];
        foreach ($entries as $entry) {
            $entriesByDocument[$entry->documentId ?? ''][] = $entry;
        }
        $items = [];
        foreach (array_slice($entriesByDocument, $offset, $limit) as $documentEntries) {
            $items[] = $this->document($contentRepository, $liveNodes, $filter, $documentEntries);
        }
        return ['items' => $items, 'total' => count($entriesByDocument)];
    }

    /**
     * Restores the old value of one change, addressed as the details list it for the same filter
     */
    public function restore(ContentRepository $contentRepository, LiveNodes $liveNodes, HistoryFilter $filter, string $changesetId, int $sequenceNumber, string $changeKey): RestoreResult
    {
        $entries = EntryMerger::merge($contentRepository->projectionState(HistoryFinder::class)->findEntries($changesetId, $filter));
        foreach ($entries as $entry) {
            // values the user does not get to see cannot be restored either
            if ($entry->sequenceNumber !== $sequenceNumber
                || $liveNodes->visibility($entry->nodeAggregateId, array_keys($entry->dimensions)) !== NodeVisibility::Everything
            ) {
                continue;
            }
            foreach ($entry->changes as $change) {
                if ($change->key() === $changeKey) {
                    $edits = $change->type === ChangeType::NodeType ? $this->editsAlongWith($contentRepository, $liveNodes, $entry) : [];
                    return $this->restorer->restore($contentRepository, $liveNodes, $entry, $change, $edits);
                }
            }
        }
        return RestoreResult::NotRestorable;
    }

    /**
     * The edits of the same node in the same changeset, in all dimensions: a type change applies to every one of them
     *
     * @return list<Entry>
     */
    private function editsAlongWith(ContentRepository $contentRepository, LiveNodes $liveNodes, Entry $typeChange): array
    {
        $entries = EntryMerger::merge($contentRepository->projectionState(HistoryFinder::class)->findEntries($typeChange->changesetId, HistoryFilter::create()));
        return array_values(array_filter(
            $entries,
            static fn (Entry $entry) => $entry->kind === EntryKind::Changed
                && $entry->nodeAggregateId === $typeChange->nodeAggregateId
                && $liveNodes->visibility($entry->nodeAggregateId, array_keys($entry->dimensions)) === NodeVisibility::Everything
        ));
    }

    public function documentLabel(LiveNodes $liveNodes, ?string $documentId, ?string $label): string
    {
        return match (true) {
            $documentId === null => $this->labels->translate('document.none'),
            $liveNodes->visibility($documentId) === NodeVisibility::Nothing => $this->labels->translate('document.restricted'),
            default => $label ?? $this->labels->translate('document.untitled'),
        };
    }

    /**
     * @param non-empty-list<Entry> $entries
     */
    private function document(ContentRepository $contentRepository, LiveNodes $liveNodes, HistoryFilter $filter, array $entries): DocumentItem
    {
        $documentId = $entries[0]->documentId;
        $latestLabel = null;
        foreach ($entries as $entry) {
            $latestLabel = $entry->documentLabel ?? $latestLabel;
        }
        $node = $documentId === null ? null : $liveNodes->findReadable($documentId, array_keys($entries[0]->dimensions));
        $currentContent = $this->restorer->currentContentGraph($contentRepository);
        return new DocumentItem(
            label: $this->documentLabel($liveNodes, $documentId, $latestLabel),
            icon: $node === null ? 'file' : $this->icon($contentRepository, $node->nodeTypeName->value),
            nodeAddress: $node === null ? null : NodeAddress::fromNode($node)->toJson(),
            // the history of a page is only useful in full
            historyArguments: $documentId === null || $filter->documentId !== null ? [] : HistoryFilter::create()->withDocument($documentId)->toArguments(),
            entries: array_map(fn (Entry $entry) => $this->entry($contentRepository, $liveNodes, $currentContent, $filter, $entry), $entries),
        );
    }

    private function entry(ContentRepository $contentRepository, LiveNodes $liveNodes, ContentGraphInterface $currentContent, HistoryFilter $filter, Entry $entry): EntryItem
    {
        $visibility = $liveNodes->visibility($entry->nodeAggregateId, array_keys($entry->dimensions));
        $changes = [];
        if ($visibility === NodeVisibility::Everything) {
            foreach ($entry->changes as $change) {
                $item = $this->changeRenderer->render($change, $entry->nodeTypeName, $contentRepository, $liveNodes);
                $changes[] = match (true) {
                    !$this->restorer->canRestore($contentRepository, $liveNodes, $entry, $change) => $item,
                    $this->restorer->isRestored($contentRepository, $currentContent, $entry, $change) => $item->withRestoreBlocked('restore.alreadyRestored'),
                    $change->type === ChangeType::Property && $this->changeRenderer->isDeletedAsset($change->before) => $item->withRestoreBlocked('restore.fileDeleted'),
                    default => $item->withRestoreArguments([
                        'changeset' => $entry->changesetId,
                        'entry' => $entry->sequenceNumber,
                        'change' => $change->key(),
                        ...$filter->toArguments(),
                    ]),
                };
            }
        }
        $nodeTypeLabel = $this->labels->nodeType($contentRepository, $entry->nodeTypeName);
        return new EntryItem(
            kind: $entry->kind->value,
            icon: $this->icon($contentRepository, $entry->nodeTypeName),
            label: $visibility === NodeVisibility::Nothing
                ? $this->labels->translate('document.restricted')
                : $entry->label ?? $nodeTypeLabel,
            nodeTypeLabel: $nodeTypeLabel,
            dimensions: array_values(array_filter(array_map(
                fn (array $coordinates) => $this->labels->dimensionSpacePoint($contentRepository, $coordinates),
                $entry->dimensions
            ))),
            author: $this->labels->person($entry->authorId),
            editedAt: $entry->editedAt,
            changes: $changes,
            notice: match (true) {
                $visibility === NodeVisibility::Nothing => $this->labels->translate('notice.restricted'),
                $visibility === NodeVisibility::WithoutValues && $entry->changes !== [] => $this->labels->translate('notice.deleted'),
                default => null,
            },
        );
    }

    private function workspaceTitle(ContentRepository $contentRepository, ?string $workspaceName): ?string
    {
        if ($workspaceName === null) {
            return null;
        }
        $name = WorkspaceName::fromString($workspaceName);
        // the workspace may have been deleted since
        return $contentRepository->findWorkspaceByName($name) === null
            ? $workspaceName
            : $this->workspaceService->getWorkspaceMetadata($contentRepository->id, $name)->title->value;
    }

    private function icon(ContentRepository $contentRepository, ?string $nodeTypeName): string
    {
        $nodeType = $nodeTypeName === null ? null : $contentRepository->getNodeTypeManager()->getNodeType($nodeTypeName);
        $icon = $nodeType?->getConfiguration('ui.icon');
        // icons may also be image resources, which the module does not support
        return is_string($icon) && preg_match('/^[a-z0-9 -]+$/', $icon) === 1 ? (preg_replace('/^icon-/', '', $icon) ?? $icon) : 'file';
    }
}
