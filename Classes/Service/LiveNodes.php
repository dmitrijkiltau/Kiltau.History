<?php

declare(strict_types=1);

namespace Kiltau\History\Service;

use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentGraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\NodeLabel\NodeLabelGeneratorInterface;
use Neos\Neos\Domain\SubtreeTagging\NeosSubtreeTag;
use Neos\Neos\Security\Authorization\ContentRepositoryAuthorizationService;

/**
 * Looks up the nodes of history entries on the live site, as far as the current user may see them.
 * Created for one request, it remembers what it has looked up.
 */
#[Flow\Proxy(false)]
final class LiveNodes
{
    private readonly ContentGraphInterface $contentGraph;

    /** @var array<string,list<Node>> */
    private array $nodes = [];

    /**
     * @param array<\Neos\Flow\Security\Policy\Role> $roles
     */
    public function __construct(
        ContentRepository $contentRepository,
        private readonly ContentRepositoryAuthorizationService $authorizationService,
        private readonly NodeLabelGeneratorInterface $nodeLabelGenerator,
        private readonly array $roles,
        private readonly bool $userIsAdministrator,
    ) {
        // denies access if the user may not read the live workspace
        $this->contentGraph = $contentRepository->getContentGraph(WorkspaceName::forLive());
    }

    /**
     * @param list<string> $originHashes the dimension space points in question, empty for all
     */
    public function visibility(?string $nodeAggregateId, array $originHashes = []): NodeVisibility
    {
        if ($nodeAggregateId === null) {
            return NodeVisibility::Everything;
        }
        $nodes = array_filter(
            $this->find($nodeAggregateId),
            static fn (Node $node) => $originHashes === [] || in_array($node->originDimensionSpacePoint->hash, $originHashes, true)
        );
        $exists = false;
        foreach ($nodes as $node) {
            if (!$this->authorizationService->getNodePermissions($node, $this->roles)->read) {
                return NodeVisibility::Nothing;
            }
            $exists = $exists || !$node->tags->contain(NeosSubtreeTag::removed());
        }
        return $exists || $this->userIsAdministrator ? NodeVisibility::Everything : NodeVisibility::WithoutValues;
    }

    /**
     * Whether the user may see that anything happened on a site. Who may read the site node in at least one dimension
     * may. A site that no longer exists cannot be checked, so it is for administrators only.
     */
    public function canAccessSite(string $siteId): bool
    {
        $nodes = $this->find($siteId);
        foreach ($nodes as $node) {
            if ($this->authorizationService->getNodePermissions($node, $this->roles)->read) {
                return true;
            }
        }
        return $nodes === [] && $this->userIsAdministrator;
    }

    /**
     * The node name of a site node, NULL if it no longer exists
     */
    public function nodeName(string $nodeAggregateId): ?string
    {
        return ($this->find($nodeAggregateId)[0] ?? null)?->name?->value;
    }

    /**
     * A node that exists, is not deleted and may be read
     *
     * @param list<string> $preferredOriginHashes
     */
    public function findReadable(string $nodeAggregateId, array $preferredOriginHashes = []): ?Node
    {
        $readableNodes = array_values(array_filter(
            $this->find($nodeAggregateId),
            fn (Node $node) => !$node->tags->contain(NeosSubtreeTag::removed())
                && $this->authorizationService->getNodePermissions($node, $this->roles)->read
        ));
        foreach ($readableNodes as $node) {
            if (in_array($node->originDimensionSpacePoint->hash, $preferredOriginHashes, true)) {
                return $node;
            }
        }
        return $readableNodes[0] ?? null;
    }

    public function label(Node $node): string
    {
        return trim(strip_tags($this->nodeLabelGenerator->getLabel($node)));
    }

    /**
     * @return list<Node> one per origin dimension space point
     */
    private function find(string $nodeAggregateId): array
    {
        if (!isset($this->nodes[$nodeAggregateId])) {
            $nodeAggregate = $this->contentGraph->findNodeAggregateById(NodeAggregateId::fromString($nodeAggregateId));
            $this->nodes[$nodeAggregateId] = [];
            foreach ($nodeAggregate->occupiedDimensionSpacePoints ?? [] as $originDimensionSpacePoint) {
                $this->nodes[$nodeAggregateId][] = $nodeAggregate->getNodeByOccupiedDimensionSpacePoint($originDimensionSpacePoint);
            }
        }
        return $this->nodes[$nodeAggregateId];
    }
}
