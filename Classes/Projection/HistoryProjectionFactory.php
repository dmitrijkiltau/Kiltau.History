<?php

declare(strict_types=1);

namespace Kiltau\History\Projection;

use Doctrine\DBAL\Connection;
use Neos\ContentRepository\Core\Factory\SubscriberFactoryDependencies;
use Neos\ContentRepository\Core\NodeType\NodeTypeManager;
use Neos\ContentRepository\Core\Projection\ProjectionFactoryInterface;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;

/**
 * @implements ProjectionFactoryInterface<HistoryProjection>
 */
class HistoryProjectionFactory implements ProjectionFactoryInterface
{
    public function __construct(
        private readonly Connection $dbal,
    ) {
    }

    /**
     * @param array<string,mixed> $options
     */
    public function build(
        SubscriberFactoryDependencies $projectionFactoryDependencies,
        array $options,
    ): HistoryProjection {
        $nodeTypeManager = $projectionFactoryDependencies->nodeTypeManager;
        return new HistoryProjection(
            $this->dbal,
            HistoryTables::forContentRepository($projectionFactoryDependencies->contentRepositoryId),
            static fn (string $nodeTypeName): bool => self::isDocument($nodeTypeManager, $nodeTypeName),
        );
    }

    private static function isDocument(NodeTypeManager $nodeTypeManager, string $nodeTypeName): bool
    {
        // the node type may have been removed since the event was recorded
        return $nodeTypeManager->getNodeType($nodeTypeName)?->isOfType(NodeTypeNameFactory::NAME_DOCUMENT) ?? false;
    }
}
