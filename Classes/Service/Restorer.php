<?php

declare(strict_types=1);

namespace Kiltau\History\Service;

use Kiltau\History\Domain\Change;
use Kiltau\History\Domain\ChangeType;
use Kiltau\History\Domain\DroppedValues;
use Kiltau\History\Domain\Entry;
use Kiltau\History\Domain\EntryKind;
use Kiltau\History\Domain\RestoreResult;
use Neos\ContentRepository\Core\CommandHandler\CommandInterface;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\Feature\NodeModification\Command\SetNodeProperties;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\SerializedPropertyValue;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Command\SetNodeReferences;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Dto\NodeReferencesForName;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Dto\NodeReferencesToWrite;
use Neos\ContentRepository\Core\Feature\NodeTypeChange\Command\ChangeNodeAggregateType;
use Neos\ContentRepository\Core\Feature\NodeTypeChange\Dto\NodeAggregateTypeChangeChildConstraintConflictResolutionMarkWithTagStrategy;
use Neos\ContentRepository\Core\Feature\Security\Exception\AccessDenied;
use Neos\ContentRepository\Core\Feature\WorkspaceRebase\Command\RebaseWorkspace;
use Neos\ContentRepository\Core\NodeType\NodeType;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentGraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindReferencesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\Projection\ContentGraph\NodeAggregate;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\SharedModel\Exception\NodeConstraintException;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateIds;
use Neos\ContentRepository\Core\SharedModel\Node\ReferenceName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceStatus;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Log\ThrowableStorageInterface;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Media\Domain\Model\AssetInterface;
use Neos\Neos\Domain\Service\UserService;
use Neos\Neos\Domain\Service\WorkspaceService;
use Neos\Neos\Domain\SubtreeTagging\NeosSubtreeTag;

/**
 * Writes a value or the node type from the history back, as a change in the workspace of the current user. It never changes the live
 * workspace: the user checks and publishes the change like any other.
 */
#[Flow\Scope('singleton')]
class Restorer
{
    #[Flow\Inject]
    protected ContentRepositoryRegistry $contentRepositoryRegistry;

    #[Flow\Inject]
    protected WorkspaceService $workspaceService;

    #[Flow\Inject]
    protected UserService $userService;

    #[Flow\Inject]
    protected PersistenceManagerInterface $persistenceManager;

    #[Flow\Inject]
    protected ThrowableStorageInterface $throwableStorage;

    /**
     * Whether the old value of a change can be offered for restoring. It does not check permissions, these are checked
     * when the value is written.
     */
    public function canRestore(ContentRepository $contentRepository, LiveNodes $liveNodes, Entry $entry, Change $change): bool
    {
        $isTypeChange = $change->type === ChangeType::NodeType;
        if ($entry->kind !== ($isTypeChange ? EntryKind::TypeChanged : EntryKind::Changed) || $entry->nodeAggregateId === null) {
            return false;
        }
        $node = $liveNodes->findReadable($entry->nodeAggregateId, array_keys($entry->dimensions));
        if ($node === null) {
            return false;
        }
        $nodeTypeManager = $contentRepository->getNodeTypeManager();
        if ($isTypeChange) {
            $previousType = is_string($change->before) ? $nodeTypeManager->getNodeType($change->before) : null;
            // the type of a tethered node is defined by its parent
            return !$entry->isTethered && $previousType !== null && !$previousType->isAbstract();
        }
        $nodeType = $nodeTypeManager->getNodeType($node->nodeTypeName);
        return $nodeType !== null && $this->isDeclared($nodeType, $change);
    }

    /**
     * What the user sees as their current content, to tell whether there is anything to restore. Only reads: restoring
     * creates a missing workspace and updates an outdated one without changes, so live stands in for both.
     */
    public function currentContentGraph(ContentRepository $contentRepository): ContentGraphInterface
    {
        $workspaceName = WorkspaceName::forLive();
        $user = $this->userService->getCurrentUser();
        if ($user !== null) {
            try {
                $workspace = $this->workspaceService->getPersonalWorkspaceForUser($contentRepository->id, $user->getId());
                if ($workspace->status !== WorkspaceStatus::OUTDATED || $workspace->hasPublishableChanges()) {
                    $workspaceName = $workspace->workspaceName;
                }
            } catch (\RuntimeException) {
                // the user has no workspace yet
            }
        }
        return $contentRepository->getContentGraph($workspaceName);
    }

    /**
     * Whether the content already has the old value or type of a change
     */
    public function isRestored(ContentRepository $contentRepository, ContentGraphInterface $contentGraph, Entry $entry, Change $change): bool
    {
        $nodeAggregate = $contentGraph->findNodeAggregateById(NodeAggregateId::fromString((string)$entry->nodeAggregateId));
        $node = $this->nodeOfEntry($nodeAggregate, $entry);
        return $node !== null
            && !$node->tags->contain(NeosSubtreeTag::removed())
            && $this->hasOldValue($contentRepository, $node, $change);
    }

    private function hasOldValue(ContentRepository $contentRepository, Node $node, Change $change): bool
    {
        if ($change->type === ChangeType::NodeType) {
            return $node->nodeTypeName->value === $change->before;
        }
        $current = $this->value($contentRepository, $node, $change);
        return !(new Change($change->type, $change->name, $current, $change->before))->hasEffect();
    }

    /**
     * @param list<Entry> $edits for a type change, the edits of the node made along with it
     */
    public function restore(ContentRepository $contentRepository, LiveNodes $liveNodes, Entry $entry, Change $change, array $edits = []): RestoreResult
    {
        if (!$this->canRestore($contentRepository, $liveNodes, $entry, $change)) {
            return RestoreResult::NotRestorable;
        }
        try {
            return $change->type === ChangeType::NodeType
                ? $this->writeNodeType($contentRepository, $liveNodes, $entry, $change, $edits)
                : $this->write($contentRepository, $liveNodes, $entry, $change);
        } catch (AccessDenied) {
            return RestoreResult::Denied;
        } catch (\Exception $exception) {
            $this->throwableStorage->logThrowable($exception);
            return RestoreResult::Failed;
        }
    }

    private function write(ContentRepository $contentRepository, LiveNodes $liveNodes, Entry $entry, Change $change): RestoreResult
    {
        $workspaceName = $this->personalWorkspaceName($contentRepository);
        $nodeAggregateId = NodeAggregateId::fromString((string)$entry->nodeAggregateId);
        $contentGraph = $contentRepository->getContentGraph($workspaceName);
        $nodeAggregate = $contentGraph->findNodeAggregateById($nodeAggregateId);

        $node = $this->nodeOfEntry($nodeAggregate, $entry);
        $liveNode = $liveNodes->findReadable($nodeAggregateId->value, array_keys($entry->dimensions));
        if ($node === null || $liveNode === null || $node->tags->contain(NeosSubtreeTag::removed())) {
            return RestoreResult::NodeMissing;
        }

        if ($this->hasOldValue($contentRepository, $node, $change)) {
            return RestoreResult::AlreadyRestored;
        }
        $current = $this->value($contentRepository, $node, $change);
        $live = $this->value($contentRepository, $liveNode, $change);
        if ((new Change($change->type, $change->name, $current, $live))->hasEffect()) {
            return RestoreResult::HasOwnChange;
        }

        $command = $change->type === ChangeType::Property
            ? $this->propertyCommand($contentRepository, $node, $change)
            : $this->referenceCommand($contentRepository, $node, $change);
        if ($command === null) {
            return RestoreResult::TargetMissing;
        }
        $contentRepository->handle($command);
        return RestoreResult::Restored;
    }

    /**
     * Changes the node back to its old type, and writes the values that were lost when it was changed
     *
     * @param list<Entry> $edits
     */
    private function writeNodeType(ContentRepository $contentRepository, LiveNodes $liveNodes, Entry $entry, Change $change, array $edits): RestoreResult
    {
        $workspaceName = $this->personalWorkspaceName($contentRepository);
        $nodeAggregateId = NodeAggregateId::fromString((string)$entry->nodeAggregateId);
        $contentGraph = $contentRepository->getContentGraph($workspaceName);
        $nodeAggregate = $contentGraph->findNodeAggregateById($nodeAggregateId);

        $node = $this->nodeOfEntry($nodeAggregate, $entry);
        $liveNode = $liveNodes->findReadable($nodeAggregateId->value, array_keys($entry->dimensions));
        if ($nodeAggregate === null || $node === null || $liveNode === null || $node->tags->contain(NeosSubtreeTag::removed())) {
            return RestoreResult::NodeMissing;
        }

        $previousTypeName = NodeTypeName::fromString($change->before);
        if ($this->hasOldValue($contentRepository, $node, $change)) {
            return RestoreResult::AlreadyRestored;
        }
        if (!$node->nodeTypeName->equals($liveNode->nodeTypeName)) {
            return RestoreResult::HasOwnChange;
        }
        $nodeTypeManager = $contentRepository->getNodeTypeManager();
        $previousType = $nodeTypeManager->getNodeType($previousTypeName) ?? throw new \RuntimeException('Unknown node type ' . $previousTypeName->value, 1767100001);
        $previousNames = array_keys($previousType->getProperties());
        $currentNames = array_keys($nodeTypeManager->getNodeType($node->nodeTypeName)?->getProperties() ?? []);
        if ($this->hasOwnValues($nodeAggregate, $liveNodes, array_values(array_diff($currentNames, $previousNames)))) {
            return RestoreResult::HasOwnChange;
        }
        if (!$this->allowsContentOf($contentRepository, $contentGraph, $nodeAggregate, $previousType)) {
            return RestoreResult::ContentNotAllowed;
        }

        try {
            $contentRepository->handle(ChangeNodeAggregateType::create(
                $workspaceName,
                $nodeAggregateId,
                $previousTypeName,
                // the same as when the type is changed in the backend
                new NodeAggregateTypeChangeChildConstraintConflictResolutionMarkWithTagStrategy(NeosSubtreeTag::removed()),
            ));
        } catch (NodeConstraintException) {
            return RestoreResult::TypeNotAllowed;
        }

        $result = RestoreResult::Restored;
        $nodeAggregate = $contentRepository->getContentGraph($workspaceName)->findNodeAggregateById($nodeAggregateId);
        foreach ($edits as $edit) {
            $variant = $this->nodeOfEntry($nodeAggregate, $edit);
            if ($variant === null) {
                continue;
            }
            $values = [];
            foreach (DroppedValues::of($edit->changes, $previousNames, $currentNames) as $name => $value) {
                if ($this->assetsExist($value['value'])) {
                    $values[$name] = $this->deserialize($contentRepository, $value);
                } else {
                    $result = RestoreResult::RestoredPartly;
                }
            }
            if ($values !== []) {
                $contentRepository->handle(SetNodeProperties::create(
                    $workspaceName,
                    $nodeAggregateId,
                    $variant->originDimensionSpacePoint,
                    PropertyValuesToWrite::fromArray($values)
                ));
            }
        }
        return $result;
    }

    /**
     * An entry applies to the one dimension space point among the affected ones that the node originates in
     */
    private function nodeOfEntry(?NodeAggregate $nodeAggregate, Entry $entry): ?Node
    {
        foreach ($nodeAggregate->occupiedDimensionSpacePoints ?? [] as $origin) {
            if (isset($entry->dimensions[$origin->hash])) {
                return $nodeAggregate?->getNodeByOccupiedDimensionSpacePoint($origin);
            }
        }
        return null;
    }

    /**
     * Whether one of these properties has a value in the workspace that is not live, which a type change would remove
     *
     * @param list<string> $propertyNames
     */
    private function hasOwnValues(NodeAggregate $nodeAggregate, LiveNodes $liveNodes, array $propertyNames): bool
    {
        foreach ($nodeAggregate->occupiedDimensionSpacePoints as $origin) {
            $node = $nodeAggregate->getNodeByOccupiedDimensionSpacePoint($origin);
            $liveNode = $liveNodes->findReadable($node->aggregateId->value, [$origin->hash]);
            // a translation that only exists in the workspace has nothing live to fall back to
            $isLive = $liveNode !== null && $liveNode->originDimensionSpacePoint->equals($origin);
            foreach ($propertyNames as $name) {
                $current = $this->propertyValue($node, $name);
                $live = $isLive ? $this->propertyValue($liveNode, $name) : null;
                if ((new Change(ChangeType::Property, $name, $current, $live))->hasEffect()) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Whether the node can have this type without losing any of its content
     */
    private function allowsContentOf(ContentRepository $contentRepository, ContentGraphInterface $contentGraph, NodeAggregate $nodeAggregate, NodeType $nodeType): bool
    {
        $nodeTypeManager = $contentRepository->getNodeTypeManager();
        foreach ($contentGraph->findChildNodeAggregates($nodeAggregate->nodeAggregateId) as $child) {
            if (!$child->classification->isTethered()) {
                $childType = $nodeTypeManager->getNodeType($child->nodeTypeName);
                if ($childType === null || !$nodeType->allowsChildNodeType($childType)) {
                    return false;
                }
                continue;
            }
            // a tethered child that the type does not have is removed, which is fine as long as it is empty
            $isKept = $child->nodeName !== null
                && $nodeType->tetheredNodeTypeDefinitions->get($child->nodeName)?->nodeTypeName->equals($child->nodeTypeName) === true;
            foreach ($contentGraph->findChildNodeAggregates($child->nodeAggregateId) as $grandchild) {
                if (!$isKept || !$nodeTypeManager->isNodeTypeAllowedAsChildToTetheredNode($nodeType->name, $child->nodeName, $grandchild->nodeTypeName)) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * A workspace without changes may lag behind the live workspace, which the backend also fixes on its own
     */
    private function personalWorkspaceName(ContentRepository $contentRepository): WorkspaceName
    {
        $user = $this->userService->getCurrentUser() ?? throw new \RuntimeException('No user is logged in', 1767100000);
        $this->workspaceService->createPersonalWorkspaceForUserIfMissing($contentRepository->id, $user);
        $workspace = $this->workspaceService->getPersonalWorkspaceForUser($contentRepository->id, $user->getId());
        if ($workspace->status === WorkspaceStatus::OUTDATED && !$workspace->hasPublishableChanges()) {
            $contentRepository->handle(RebaseWorkspace::create($workspace->workspaceName));
        }
        return $workspace->workspaceName;
    }

    private function isDeclared(NodeType $nodeType, Change $change): bool
    {
        return match ($change->type) {
            ChangeType::Property => $nodeType->hasProperty($change->name),
            // the history does not record the properties of references, restoring would remove them
            ChangeType::Reference => $nodeType->hasReference($change->name)
                && ($nodeType->getReferences()[$change->name]['properties'] ?? []) === [],
            default => false,
        };
    }

    /**
     * The value of a node, in the shape of {@see Change::$before}
     */
    private function value(ContentRepository $contentRepository, Node $node, Change $change): mixed
    {
        if ($change->type === ChangeType::Property) {
            return $this->propertyValue($node, $change->name);
        }
        $references = $contentRepository->getContentGraph($node->workspaceName)
            ->getSubgraph($node->dimensionSpacePoint, VisibilityConstraints::createEmpty())
            ->findReferences($node->aggregateId, FindReferencesFilter::create(referenceName: $change->name));
        $targets = [];
        foreach ($references as $reference) {
            $targets[] = $reference->node->aggregateId->value;
        }
        return $targets;
    }

    /**
     * The value of a property as the same plain array as in the history
     */
    private function propertyValue(Node $node, string $name): mixed
    {
        $value = $node->properties->serialized()->getProperty($name);
        return $value === null ? null : json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array{value: mixed, type: string} $value
     */
    private function deserialize(ContentRepository $contentRepository, array $value): mixed
    {
        return $this->contentRepositoryRegistry
            ->buildService($contentRepository->id, new PropertyConverterServiceFactory())
            ->propertyConverter
            ->deserializePropertyValue(SerializedPropertyValue::fromArray($value));
    }

    /**
     * @return CommandInterface|null NULL if the old value refers to an asset that no longer exists
     */
    private function propertyCommand(ContentRepository $contentRepository, Node $node, Change $change): ?CommandInterface
    {
        $value = null;
        if ($change->before !== null) {
            if (!$this->assetsExist($change->before['value'])) {
                return null;
            }
            $value = $this->deserialize($contentRepository, $change->before);
        }
        return SetNodeProperties::create(
            $node->workspaceName,
            $node->aggregateId,
            $node->originDimensionSpacePoint,
            // NULL unsets the property
            PropertyValuesToWrite::fromArray([$change->name => $value])
        );
    }

    /**
     * @return CommandInterface|null NULL if a target of the old value no longer exists
     */
    private function referenceCommand(ContentRepository $contentRepository, Node $node, Change $change): ?CommandInterface
    {
        $name = ReferenceName::fromString($change->name);
        $targets = $change->before ?? [];
        $contentGraph = $contentRepository->getContentGraph($node->workspaceName);
        foreach ($targets as $target) {
            if ($contentGraph->findNodeAggregateById(NodeAggregateId::fromString($target)) === null) {
                return null;
            }
        }
        return SetNodeReferences::create(
            $node->workspaceName,
            $node->aggregateId,
            $node->originDimensionSpacePoint,
            NodeReferencesToWrite::create($targets === []
                ? NodeReferencesForName::createEmpty($name)
                : NodeReferencesForName::fromTargets($name, NodeAggregateIds::fromArray($targets)))
        );
    }

    private function assetsExist(mixed $value): bool
    {
        if (!is_array($value)) {
            return true;
        }
        $identifier = $value['__identifier'] ?? null;
        $className = $value['__flow_object_type'] ?? null;
        if (is_string($identifier) && is_string($className) && is_a($className, AssetInterface::class, true)) {
            return $this->persistenceManager->getObjectByIdentifier($identifier, $className) !== null;
        }
        foreach ($value as $item) {
            if (!$this->assetsExist($item)) {
                return false;
            }
        }
        return true;
    }
}
