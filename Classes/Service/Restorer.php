<?php

declare(strict_types=1);

namespace Kiltau\History\Service;

use Kiltau\History\Domain\Change;
use Kiltau\History\Domain\ChangeType;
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
use Neos\ContentRepository\Core\Feature\Security\Exception\AccessDenied;
use Neos\ContentRepository\Core\Feature\WorkspaceRebase\Command\RebaseWorkspace;
use Neos\ContentRepository\Core\NodeType\NodeType;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindReferencesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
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
 * Writes a value from the history back, as a change in the workspace of the current user. It never changes the live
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
        if ($entry->kind !== EntryKind::Changed || $entry->nodeAggregateId === null) {
            return false;
        }
        $node = $liveNodes->findReadable($entry->nodeAggregateId, array_keys($entry->dimensions));
        $nodeType = $node === null ? null : $contentRepository->getNodeTypeManager()->getNodeType($node->nodeTypeName);
        return $nodeType !== null && $this->isDeclared($nodeType, $change);
    }

    public function restore(ContentRepository $contentRepository, LiveNodes $liveNodes, Entry $entry, Change $change): RestoreResult
    {
        if (!$this->canRestore($contentRepository, $liveNodes, $entry, $change)) {
            return RestoreResult::NotRestorable;
        }
        try {
            return $this->write($contentRepository, $liveNodes, $entry, $change);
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

        // the change applies to the one dimension space point among the affected ones that the node originates in
        $node = null;
        foreach ($nodeAggregate->occupiedDimensionSpacePoints ?? [] as $origin) {
            if (isset($entry->dimensions[$origin->hash])) {
                $node = $nodeAggregate->getNodeByOccupiedDimensionSpacePoint($origin);
                break;
            }
        }
        $liveNode = $liveNodes->findReadable($nodeAggregateId->value, array_keys($entry->dimensions));
        if ($node === null || $liveNode === null || $node->tags->contain(NeosSubtreeTag::removed())) {
            return RestoreResult::NodeMissing;
        }

        $current = $this->value($contentRepository, $node, $change);
        if (!(new Change($change->type, $change->name, $current, $change->before))->hasEffect()) {
            return RestoreResult::AlreadyRestored;
        }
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
            $value = $node->properties->serialized()->getProperty($change->name);
            // the same plain arrays as in the history
            return $value === null ? null : json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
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
     * @return CommandInterface|null NULL if the old value refers to an asset that no longer exists
     */
    private function propertyCommand(ContentRepository $contentRepository, Node $node, Change $change): ?CommandInterface
    {
        $value = null;
        if ($change->before !== null) {
            if (!$this->assetsExist($change->before['value'])) {
                return null;
            }
            $value = $this->contentRepositoryRegistry
                ->buildService($contentRepository->id, new PropertyConverterServiceFactory())
                ->propertyConverter
                ->deserializePropertyValue(SerializedPropertyValue::fromArray($change->before));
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
