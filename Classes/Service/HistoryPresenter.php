<?php

declare(strict_types=1);

namespace Kiltau\History\Service;

use Kiltau\History\Domain\ChangedDocument;
use Kiltau\History\Domain\Changeset;
use Kiltau\History\Domain\Entry;
use Kiltau\History\Domain\EntryMerger;
use Kiltau\History\Domain\HistoryFilter;
use Kiltau\History\Domain\RestoreResult;
use Kiltau\History\Projection\HistoryFinder;
use Kiltau\History\ViewModel\ChangesetItem;
use Kiltau\History\ViewModel\DocumentItem;
use Kiltau\History\ViewModel\EntryItem;
use Neos\ContentRepository\Core\ContentRepository;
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
     * @return array{items: list<ChangesetItem>, hasOlder: bool}
     */
    public function changesets(ContentRepository $contentRepository, LiveNodes $liveNodes, HistoryFilter $filter, array $siteNames, int $limit, int $offset): array
    {
        $finder = $contentRepository->projectionState(HistoryFinder::class);
        // one more than shown tells whether there are older ones, without counting all of them
        $found = $finder->findChangesets($filter, $limit + 1, $offset);
        $changesets = array_slice($found, 0, $limit);
        $documents = $finder->findDocuments(array_map(static fn (Changeset $changeset) => $changeset->id, $changesets), $filter);
        $items = array_map(function (Changeset $changeset) use ($contentRepository, $liveNodes, $filter, $siteNames, $documents) {
            $changesetDocuments = $documents[$changeset->id] ?? [];
            $firstDocuments = array_slice($changesetDocuments, 0, self::DOCUMENTS_PER_CHANGESET);
            return new ChangesetItem(
                id: $changeset->id,
                recordedAt: $changeset->recordedAt,
                person: $this->labels->person($changeset->userId),
                sourceWorkspace: $this->workspaceTitle($contentRepository, $changeset->sourceWorkspaceName),
                siteNames: array_values(array_intersect_key(
                    $siteNames,
                    array_flip(array_filter(array_map(static fn (ChangedDocument $document) => $document->siteId, $changesetDocuments)))
                )),
                documentLabels: array_map(
                    fn (ChangedDocument $document) => $this->documentLabel($liveNodes, $document->id, $document->label),
                    $firstDocuments
                ),
                moreDocuments: count($changesetDocuments) - count($firstDocuments),
                detailsArguments: ['changeset' => $changeset->id, ...$filter->toArguments()],
            );
        }, $changesets);
        return ['items' => $items, 'hasOlder' => count($found) > $limit];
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
                    return $this->restorer->restore($contentRepository, $liveNodes, $entry, $change);
                }
            }
        }
        return RestoreResult::NotRestorable;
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
        return new DocumentItem(
            label: $this->documentLabel($liveNodes, $documentId, $latestLabel),
            icon: $node === null ? 'file' : $this->icon($contentRepository, $node->nodeTypeName->value),
            nodeAddress: $node === null ? null : NodeAddress::fromNode($node)->toJson(),
            // the history of a page is only useful in full
            historyArguments: $documentId === null || $filter->documentId !== null ? [] : HistoryFilter::create()->withDocument($documentId)->toArguments(),
            entries: array_map(fn (Entry $entry) => $this->entry($contentRepository, $liveNodes, $filter, $entry), $entries),
        );
    }

    private function entry(ContentRepository $contentRepository, LiveNodes $liveNodes, HistoryFilter $filter, Entry $entry): EntryItem
    {
        $visibility = $liveNodes->visibility($entry->nodeAggregateId, array_keys($entry->dimensions));
        $changes = [];
        if ($visibility === NodeVisibility::Everything) {
            foreach ($entry->changes as $change) {
                $item = $this->changeRenderer->render($change, $entry->nodeTypeName, $contentRepository, $liveNodes);
                $changes[] = $this->restorer->canRestore($contentRepository, $liveNodes, $entry, $change)
                    ? $item->withRestoreArguments([
                        'changeset' => $entry->changesetId,
                        'entry' => $entry->sequenceNumber,
                        'change' => $change->key(),
                        ...$filter->toArguments(),
                    ])
                    : $item;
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
