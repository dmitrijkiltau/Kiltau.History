<?php

declare(strict_types=1);

namespace Kiltau\History\Projection;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Kiltau\History\Domain\Change;
use Kiltau\History\Domain\ChangeType;
use Kiltau\History\Domain\Entry;
use Kiltau\History\Domain\EntryKind;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePointSet;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\EventStore\EventInterface;
use Neos\ContentRepository\Core\EventStore\InitiatingEventMetadata;
use Neos\ContentRepository\Core\Feature\Common\EmbedsWorkspaceName;
use Neos\ContentRepository\Core\Feature\DimensionSpaceAdjustment\Event\DimensionShineThroughWasAdded;
use Neos\ContentRepository\Core\Feature\DimensionSpaceAdjustment\Event\DimensionSpacePointWasMoved;
use Neos\ContentRepository\Core\Feature\NodeCreation\Event\NodeAggregateWithNodeWasCreated;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\SerializedPropertyValues;
use Neos\ContentRepository\Core\Feature\NodeModification\Event\NodePropertiesWereSet;
use Neos\ContentRepository\Core\Feature\NodeMove\Event\NodeAggregateWasMoved;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Dto\SerializedNodeReferences;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Event\NodeReferencesWereSet;
use Neos\ContentRepository\Core\Feature\NodeRemoval\Event\NodeAggregateWasRemoved;
use Neos\ContentRepository\Core\Feature\NodeRenaming\Event\NodeAggregateNameWasChanged;
use Neos\ContentRepository\Core\Feature\NodeTypeChange\Event\NodeAggregateTypeWasChanged;
use Neos\ContentRepository\Core\Feature\NodeVariation\Event\NodeGeneralizationVariantWasCreated;
use Neos\ContentRepository\Core\Feature\NodeVariation\Event\NodePeerVariantWasCreated;
use Neos\ContentRepository\Core\Feature\NodeVariation\Event\NodeSpecializationVariantWasCreated;
use Neos\ContentRepository\Core\Feature\RootNodeCreation\Event\RootNodeAggregateDimensionsWereUpdated;
use Neos\ContentRepository\Core\Feature\RootNodeCreation\Event\RootNodeAggregateWithNodeWasCreated;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Event\SubtreeWasTagged;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Event\SubtreeWasUntagged;
use Neos\ContentRepository\Core\Feature\WorkspacePublication\Event\WorkspaceWasPublished;
use Neos\ContentRepository\Core\Projection\ProjectionInterface;
use Neos\ContentRepository\Core\Projection\ProjectionStatus;
use Neos\EventStore\Model\EventEnvelope;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;
use Neos\Neos\Domain\SubtreeTagging\NeosSubtreeTag;

/**
 * Records who changed what on the live workspace.
 *
 * Only events on the live workspace are read: publishing copies the events of a workspace to live, so reading every
 * workspace would report each change several times.
 *
 * It must only use the events and its own tables. During a replay, everything else already shows the final state.
 *
 * For each event the entry is written before the node state. That way an event that failed halfway can be applied again.
 *
 * @internal use {@see HistoryFinder} to read the history
 * @implements ProjectionInterface<HistoryFinder>
 */
#[Flow\Proxy(false)]
final readonly class HistoryProjection implements ProjectionInterface
{
    private HistoryFinder $finder;

    private NodeStateStore $nodes;

    /**
     * @param \Closure(string): bool $isDocument tells whether the node type with the given name is a document
     */
    public function __construct(
        private Connection $dbal,
        private HistoryTables $tables,
        private \Closure $isDocument,
    ) {
        $this->finder = new HistoryFinder($dbal, $tables);
        $this->nodes = new NodeStateStore($dbal, $tables->node);
    }

    public function setUp(): void
    {
        foreach ($this->tables->requiredSqlStatements($this->dbal) as $statement) {
            $this->dbal->executeStatement($statement);
        }
    }

    public function status(): ProjectionStatus
    {
        try {
            $statements = $this->tables->requiredSqlStatements($this->dbal);
        } catch (\Throwable $e) {
            return ProjectionStatus::error(sprintf('Failed to determine required SQL statements: %s', $e->getMessage()));
        }
        return $statements === []
            ? ProjectionStatus::ok()
            : ProjectionStatus::setupRequired("The following SQL statements are required:\n" . implode("\n", $statements));
    }

    public function resetState(): void
    {
        foreach ($this->tables->all() as $table) {
            $this->dbal->executeStatement($this->dbal->getDatabasePlatform()->getTruncateTableSQL($table));
        }
    }

    public function getState(): HistoryFinder
    {
        return $this->finder;
    }

    public function apply(EventInterface $event, EventEnvelope $eventEnvelope): void
    {
        if ($event instanceof WorkspaceWasPublished) {
            if ($event->targetWorkspaceName->isLive()) {
                $this->whenWorkspaceWasPublished($event, $eventEnvelope);
            }
            return;
        }
        if (!$event instanceof EmbedsWorkspaceName || !$event->getWorkspaceName()->isLive()) {
            return;
        }
        match ($event::class) {
            RootNodeAggregateWithNodeWasCreated::class => $this->whenRootNodeWasCreated($event, $eventEnvelope),
            NodeAggregateWithNodeWasCreated::class => $this->whenNodeWasCreated($event, $eventEnvelope),
            NodePeerVariantWasCreated::class => $this->whenVariantWasCreated($event->nodeAggregateId->value, $event->sourceOrigin, $event->peerOrigin, $event->peerSucceedingSiblings->toDimensionSpacePointSet(), $eventEnvelope),
            NodeSpecializationVariantWasCreated::class => $this->whenVariantWasCreated($event->nodeAggregateId->value, $event->sourceOrigin, $event->specializationOrigin, $event->specializationSiblings->toDimensionSpacePointSet(), $eventEnvelope),
            NodeGeneralizationVariantWasCreated::class => $this->whenVariantWasCreated($event->nodeAggregateId->value, $event->sourceOrigin, $event->generalizationOrigin, $event->variantSucceedingSiblings->toDimensionSpacePointSet(), $eventEnvelope),
            NodePropertiesWereSet::class => $this->whenPropertiesWereSet($event, $eventEnvelope),
            NodeReferencesWereSet::class => $this->whenReferencesWereSet($event, $eventEnvelope),
            NodeAggregateWasMoved::class => $this->whenNodeWasMoved($event, $eventEnvelope),
            NodeAggregateTypeWasChanged::class => $this->whenNodeTypeWasChanged($event, $eventEnvelope),
            NodeAggregateNameWasChanged::class => $this->whenNameWasChanged($event, $eventEnvelope),
            SubtreeWasTagged::class => $this->whenTagWasChanged($event, true, $eventEnvelope),
            SubtreeWasUntagged::class => $this->whenTagWasChanged($event, false, $eventEnvelope),
            NodeAggregateWasRemoved::class => $this->whenNodeWasRemoved($event, $eventEnvelope),
            RootNodeAggregateDimensionsWereUpdated::class => $this->addEntry($eventEnvelope, EntryKind::Structure, $event->nodeAggregateId->value, $this->nodes->findAny($event->nodeAggregateId->value, []), $event->coveredDimensionSpacePoints),
            DimensionSpacePointWasMoved::class => $this->whenDimensionSpacePointWasMoved($event, $eventEnvelope),
            DimensionShineThroughWasAdded::class => $this->addEntry($eventEnvelope, EntryKind::Structure, null, null, self::pointSet($event->source, $event->target)),
            default => null,
        };
    }

    /**
     * Follows the node events of the same publish, so their changeset exists already.
     */
    private function whenWorkspaceWasPublished(WorkspaceWasPublished $event, EventEnvelope $eventEnvelope): void
    {
        $this->dbal->update($this->tables->changeset, [
            'user_id' => self::initiatingUserId($eventEnvelope),
            'source_workspace' => $event->sourceWorkspaceName->value,
        ], ['id' => self::changesetId($eventEnvelope)]);
    }

    private function whenRootNodeWasCreated(RootNodeAggregateWithNodeWasCreated $event, EventEnvelope $eventEnvelope): void
    {
        $state = new NodeState(
            nodeAggregateId: $event->nodeAggregateId->value,
            originHash: DimensionSpacePoint::createWithoutDimensions()->hash,
            origin: [],
            parentId: null,
            nodeTypeName: $event->nodeTypeName->value,
            name: null,
            isTethered: false,
            isRemoved: false,
            properties: [],
            references: [],
        );
        $this->addEntry($eventEnvelope, EntryKind::Structure, $state->nodeAggregateId, $state, $event->coveredDimensionSpacePoints);
        $this->nodes->save($state);
    }

    private function whenNodeWasCreated(NodeAggregateWithNodeWasCreated $event, EventEnvelope $eventEnvelope): void
    {
        $state = new NodeState(
            nodeAggregateId: $event->nodeAggregateId->value,
            originHash: $event->originDimensionSpacePoint->hash,
            origin: $event->originDimensionSpacePoint->coordinates,
            parentId: $event->parentNodeAggregateId->value,
            nodeTypeName: $event->nodeTypeName->value,
            name: $event->nodeName?->value,
            isTethered: $event->nodeAggregateClassification->isTethered(),
            isRemoved: false,
            properties: self::propertiesToArray($event->initialPropertyValues),
            references: self::referencesToArray($event->nodeReferences),
        );
        $changes = [
            ...self::diff(ChangeType::Property, [], $state->properties),
            ...self::diff(ChangeType::Reference, [], $state->references),
        ];
        $this->addEntry($eventEnvelope, EntryKind::Created, $state->nodeAggregateId, $state, $event->succeedingSiblingsForCoverage->toDimensionSpacePointSet(), $changes);
        $this->nodes->save($state);
    }

    private function whenVariantWasCreated(
        string $nodeAggregateId,
        OriginDimensionSpacePoint $source,
        OriginDimensionSpacePoint $target,
        DimensionSpacePointSet $coverage,
        EventEnvelope $eventEnvelope
    ): void {
        $state = $this->nodes->findAny($nodeAggregateId, [$source->hash])?->with([
            'originHash' => $target->hash,
            'origin' => $target->coordinates,
            'isRemoved' => false,
        ]);
        $this->addEntry($eventEnvelope, EntryKind::Translated, $nodeAggregateId, $state, $coverage);
        if ($state !== null) {
            $this->nodes->save($state);
        }
    }

    private function whenPropertiesWereSet(NodePropertiesWereSet $event, EventEnvelope $eventEnvelope): void
    {
        $state = $this->nodes->find($event->nodeAggregateId->value, $event->originDimensionSpacePoint->hash);
        $before = $state->properties ?? [];
        $after = array_merge($before, self::propertiesToArray($event->propertyValues));
        $touched = array_keys(self::propertiesToArray($event->propertyValues));
        foreach ($event->propertiesToUnset as $propertyName) {
            unset($after[$propertyName->value]);
            $touched[] = $propertyName->value;
        }
        $state = $state?->with(['properties' => $after]);
        $this->addEntry(
            $eventEnvelope,
            EntryKind::Changed,
            $event->nodeAggregateId->value,
            $state,
            $event->affectedDimensionSpacePoints,
            self::diff(ChangeType::Property, $before, $after, $touched)
        );
        if ($state !== null) {
            $this->nodes->save($state);
        }
    }

    private function whenReferencesWereSet(NodeReferencesWereSet $event, EventEnvelope $eventEnvelope): void
    {
        $references = self::referencesToArray($event->references);
        $states = array_intersect_key(
            $this->nodes->findAll($event->nodeAggregateId->value),
            array_flip($event->affectedSourceOriginDimensionSpacePoints->getPointHashes())
        );
        $state = array_values($states)[0] ?? null;
        $before = $state->references ?? [];
        $this->addEntry(
            $eventEnvelope,
            EntryKind::Changed,
            $event->nodeAggregateId->value,
            $state,
            $event->affectedSourceOriginDimensionSpacePoints->toDimensionSpacePointSet(),
            self::diff(ChangeType::Reference, $before, array_merge($before, $references), array_keys($references))
        );
        foreach ($states as $affectedState) {
            $this->nodes->save($affectedState->with(['references' => array_merge($affectedState->references, $references)]));
        }
    }

    private function whenNodeWasMoved(NodeAggregateWasMoved $event, EventEnvelope $eventEnvelope): void
    {
        $dimensions = $event->succeedingSiblingsForCoverage->toDimensionSpacePointSet();
        $hashes = self::hashes($dimensions);
        $state = $this->nodes->findAny($event->nodeAggregateId->value, $hashes);
        $newParentId = $event->newParentNodeAggregateId?->value;
        $changes = [];
        if ($newParentId !== null && $newParentId !== $state?->parentId) {
            $changes[] = new Change(
                ChangeType::Parent,
                'parent',
                $this->describeNode($state?->parentId, $hashes),
                $this->describeNode($newParentId, $hashes),
            );
            $state = $state?->with(['parentId' => $newParentId]);
        }
        $this->addEntry($eventEnvelope, EntryKind::Moved, $event->nodeAggregateId->value, $state, $dimensions, $changes);
        if ($newParentId !== null) {
            foreach ($this->nodes->findAll($event->nodeAggregateId->value) as $affectedState) {
                if (in_array($affectedState->originHash, $hashes, true)) {
                    $this->nodes->save($affectedState->with(['parentId' => $newParentId]));
                }
            }
        }
    }

    private function whenNodeTypeWasChanged(NodeAggregateTypeWasChanged $event, EventEnvelope $eventEnvelope): void
    {
        $newNodeTypeName = $event->newNodeTypeName->value;
        $state = $this->nodes->findAny($event->nodeAggregateId->value, []);
        $this->addEntry(
            $eventEnvelope,
            EntryKind::TypeChanged,
            $event->nodeAggregateId->value,
            $state?->with(['nodeTypeName' => $newNodeTypeName]),
            $this->originsOf($event->nodeAggregateId->value),
            [new Change(ChangeType::NodeType, 'nodeType', $state?->nodeTypeName, $newNodeTypeName)]
        );
        foreach ($this->nodes->findAll($event->nodeAggregateId->value) as $affectedState) {
            $this->nodes->save($affectedState->with(['nodeTypeName' => $newNodeTypeName]));
        }
    }

    private function whenNameWasChanged(NodeAggregateNameWasChanged $event, EventEnvelope $eventEnvelope): void
    {
        $state = $this->nodes->findAny($event->nodeAggregateId->value, []);
        $this->addEntry(
            $eventEnvelope,
            EntryKind::Renamed,
            $event->nodeAggregateId->value,
            $state,
            $this->originsOf($event->nodeAggregateId->value),
            [new Change(ChangeType::Name, 'name', $state?->name, $event->newNodeName->value)]
        );
        foreach ($this->nodes->findAll($event->nodeAggregateId->value) as $affectedState) {
            $this->nodes->save($affectedState->with(['name' => $event->newNodeName->value]));
        }
    }

    private function whenTagWasChanged(SubtreeWasTagged|SubtreeWasUntagged $event, bool $isTagged, EventEnvelope $eventEnvelope): void
    {
        $isRemovedTag = $event->tag->equals(NeosSubtreeTag::removed());
        $kind = match (true) {
            $isRemovedTag => $isTagged ? EntryKind::Deleted : EntryKind::Restored,
            $event->tag->equals(NeosSubtreeTag::disabled()) => $isTagged ? EntryKind::Hidden : EntryKind::Shown,
            default => $isTagged ? EntryKind::Tagged : EntryKind::Untagged,
        };
        $changes = in_array($kind, [EntryKind::Tagged, EntryKind::Untagged], true)
            ? [new Change(ChangeType::Tag, $event->tag->value, $isTagged ? null : $event->tag->value, $isTagged ? $event->tag->value : null)]
            : [];
        $hashes = self::hashes($event->affectedDimensionSpacePoints);
        $state = $this->nodes->findAny($event->nodeAggregateId->value, $hashes);
        $this->addEntry($eventEnvelope, $kind, $event->nodeAggregateId->value, $state, $event->affectedDimensionSpacePoints, $changes);
        if ($isRemovedTag) {
            foreach ($this->nodes->findAll($event->nodeAggregateId->value) as $affectedState) {
                if (in_array($affectedState->originHash, $hashes, true)) {
                    $this->nodes->save($affectedState->with(['isRemoved' => $isTagged]));
                }
            }
        }
    }

    /**
     * Since Neos 9.2 editors delete by tagging, and this event is the clean-up that follows later. Without such a tag,
     * the event is the deletion itself.
     */
    private function whenNodeWasRemoved(NodeAggregateWasRemoved $event, EventEnvelope $eventEnvelope): void
    {
        $hashes = self::hashes($event->affectedCoveredDimensionSpacePoints);
        $state = $this->nodes->findAny($event->nodeAggregateId->value, $hashes);
        $this->addEntry(
            $eventEnvelope,
            $state?->isRemoved ? EntryKind::Purged : EntryKind::Deleted,
            $event->nodeAggregateId->value,
            $state,
            $event->affectedCoveredDimensionSpacePoints
        );
        $this->nodes->remove($event->nodeAggregateId->value, $hashes);
    }

    private function whenDimensionSpacePointWasMoved(DimensionSpacePointWasMoved $event, EventEnvelope $eventEnvelope): void
    {
        $this->addEntry($eventEnvelope, EntryKind::Structure, null, null, self::pointSet($event->source, $event->target));
        $this->nodes->changeOrigin($event->source, $event->target);
    }

    /**
     * @param NodeState|null $state the node after the event, NULL if it is not known
     * @param list<Change> $changes
     */
    private function addEntry(
        EventEnvelope $eventEnvelope,
        EntryKind $kind,
        ?string $nodeAggregateId,
        ?NodeState $state,
        DimensionSpacePointSet $dimensions,
        array $changes = []
    ): void {
        $dimensionsByHash = [];
        foreach ($dimensions as $dimensionSpacePoint) {
            $dimensionsByHash[$dimensionSpacePoint->hash] = $dimensionSpacePoint->coordinates;
        }
        [$document, $siteId] = $state === null ? [null, null] : $this->findDocumentAndSite($state, array_keys($dimensionsByHash));
        $metadata = $eventEnvelope->event->metadata;

        $entry = new Entry(
            sequenceNumber: $eventEnvelope->sequenceNumber->value,
            changesetId: self::changesetId($eventEnvelope),
            kind: $kind,
            nodeAggregateId: $nodeAggregateId,
            nodeTypeName: $state?->nodeTypeName,
            isTethered: $state->isTethered ?? false,
            label: $state?->label(),
            documentId: $document?->nodeAggregateId,
            documentLabel: $document?->label(),
            dimensions: $dimensionsByHash,
            authorId: self::initiatingUserId($eventEnvelope),
            editedAt: $metadata === null ? null : InitiatingEventMetadata::getInitiatingTimestamp($metadata),
            changes: $changes,
            siteId: $siteId,
        );
        $this->ensureChangeset($entry, $eventEnvelope);
        $this->dbal->delete($this->tables->entry, ['sequence_number' => $entry->sequenceNumber]);
        $this->dbal->insert($this->tables->entry, [
            'sequence_number' => $entry->sequenceNumber,
            'changeset_id' => $entry->changesetId,
            'kind' => $entry->kind->value,
            'node_aggregate_id' => $entry->nodeAggregateId,
            'node_type' => $entry->nodeTypeName,
            'is_tethered' => $entry->isTethered,
            'is_technical' => $entry->isTechnical(),
            'site_id' => $entry->siteId,
            'label' => $entry->label,
            'document_id' => $entry->documentId,
            'document_label' => $entry->documentLabel,
            'dimensions' => json_encode($entry->dimensions, JSON_THROW_ON_ERROR),
            'author_id' => $entry->authorId,
            'edited_at' => $entry->editedAt === null ? null : self::formatDate($entry->editedAt),
            'changes' => json_encode($entry->changes, JSON_THROW_ON_ERROR),
        ], [
            'is_tethered' => ParameterType::BOOLEAN,
            'is_technical' => ParameterType::BOOLEAN,
        ]);
    }

    private function ensureChangeset(Entry $entry, EventEnvelope $eventEnvelope): void
    {
        $exists = $this->dbal->fetchOne(
            'SELECT 1 FROM ' . $this->tables->changeset . ' WHERE id = :id',
            ['id' => $entry->changesetId]
        );
        if ($exists !== false) {
            return;
        }
        $this->dbal->insert($this->tables->changeset, [
            'id' => $entry->changesetId,
            'sequence_number' => $entry->sequenceNumber,
            'recorded_at' => self::formatDate($eventEnvelope->recordedAt),
            // replaced by the publisher if this is a publish
            'user_id' => $entry->authorId,
        ]);
    }

    private function originsOf(string $nodeAggregateId): DimensionSpacePointSet
    {
        return DimensionSpacePointSet::fromArray(array_map(
            static fn (NodeState $state) => $state->origin,
            $this->nodes->findAll($nodeAggregateId)
        ));
    }

    /**
     * The nearest document and the site of a node. A site is a child of the sites root node.
     *
     * @param list<string> $preferredHashes
     * @return array{NodeState|null, string|null} the document and the id of the site node
     */
    private function findDocumentAndSite(NodeState $state, array $preferredHashes): array
    {
        $document = null;
        $visited = [];
        $current = $state;
        while ($current !== null && !isset($visited[$current->nodeAggregateId])) {
            if ($document === null && ($this->isDocument)($current->nodeTypeName)) {
                $document = $current;
            }
            $visited[$current->nodeAggregateId] = true;
            $parent = $current->parentId === null
                ? null
                : $this->nodes->findAny($current->parentId, [...$preferredHashes, $state->originHash]);
            if ($parent?->nodeTypeName === NodeTypeNameFactory::NAME_SITES) {
                return [$document, $current->nodeAggregateId];
            }
            $current = $parent;
        }
        return [$document, null];
    }

    /**
     * @param list<string> $preferredHashes
     * @return array{id: string, label: string|null}|null
     */
    private function describeNode(?string $nodeAggregateId, array $preferredHashes): ?array
    {
        if ($nodeAggregateId === null) {
            return null;
        }
        return [
            'id' => $nodeAggregateId,
            'label' => $this->nodes->findAny($nodeAggregateId, $preferredHashes)?->label(),
        ];
    }

    /**
     * All events of one command share a correlation id. Imported events may have none.
     */
    private static function changesetId(EventEnvelope $eventEnvelope): string
    {
        return $eventEnvelope->event->correlationId->value ?? $eventEnvelope->event->id->value;
    }

    private static function initiatingUserId(EventEnvelope $eventEnvelope): ?string
    {
        $userId = $eventEnvelope->event->metadata?->get(InitiatingEventMetadata::INITIATING_USER_ID);
        return is_string($userId) ? $userId : null;
    }

    private static function formatDate(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * @return list<string>
     */
    private static function hashes(DimensionSpacePointSet $dimensions): array
    {
        return array_values($dimensions->getPointHashes());
    }

    private static function pointSet(DimensionSpacePoint ...$points): DimensionSpacePointSet
    {
        return DimensionSpacePointSet::fromArray($points);
    }

    /**
     * @param array<string,mixed> $before
     * @param array<string,mixed> $after
     * @param list<string>|null $names restricts the result to these names
     * @return list<Change>
     */
    private static function diff(ChangeType $type, array $before, array $after, ?array $names = null): array
    {
        return array_map(
            static fn (string $name) => new Change($type, $name, $before[$name] ?? null, $after[$name] ?? null),
            $names ?? array_keys($before + $after)
        );
    }

    /**
     * @return array<string,array{value: mixed, type: string}>
     */
    private static function propertiesToArray(SerializedPropertyValues $values): array
    {
        return json_decode(json_encode($values, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string,list<string>>
     */
    private static function referencesToArray(SerializedNodeReferences $references): array
    {
        $result = [];
        foreach ($references as $referencesForName) {
            $targets = [];
            foreach ($referencesForName->references as $reference) {
                $targets[] = $reference->targetNodeAggregateId->value;
            }
            $result[$referencesForName->referenceName->value] = $targets;
        }
        return $result;
    }
}
