<?php

declare(strict_types=1);

namespace Kiltau\History\Tests\Functional;

use Kiltau\History\Domain\RestoreResult;
use Kiltau\History\Tests\Functional\Fixtures\NodeTypeManagerFactory;
use Neos\ContentRepository\Core\Feature\NodeMove\Command\MoveNodeAggregate;
use Neos\ContentRepository\Core\Feature\NodeMove\Dto\RelationDistributionStrategy;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindChildNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Neos\Domain\SubtreeTagging\NeosSubtreeTag;

/**
 * Changing a node back to its old type
 */
class RestorerNodeTypeTest extends ContentRepositoryTestCase
{
    private const string CHANGE = 'nodeType:nodeType';

    private WorkspaceName $live;

    protected function setUp(): void
    {
        parent::setUp();
        $this->live = WorkspaceName::forLive();
    }

    public function testRestoresTheTypeAndTheValuesLostWithItInEveryLanguage(): void
    {
        $this->setProperties($this->live, 'first', ['text' => 'Text', 'subtitle' => 'Subtitle']);
        $this->setProperties($this->live, 'first', ['subtitle' => 'Untertitel'], self::LANGUAGE_DE);
        $this->changeType($this->live, 'first', NodeTypeManagerFactory::HEADLINE);
        self::assertNull($this->property($this->live, 'first', 'subtitle'));

        self::assertSame(RestoreResult::Restored, $this->restore('first', self::CHANGE));

        $workspace = $this->workspace();
        self::assertSame(NodeTypeManagerFactory::TEXT, $this->type($workspace, 'first'));
        self::assertSame('Subtitle', $this->property($workspace, 'first', 'subtitle'));
        self::assertSame('Untertitel', $this->property($workspace, 'first', 'subtitle', self::LANGUAGE_DE));
        self::assertSame('Text', $this->property($workspace, 'first', 'text'));
        self::assertSame(NodeTypeManagerFactory::HEADLINE, $this->type($this->live, 'first'));
    }

    public function testReportsATypeThatIsAlreadyRestored(): void
    {
        $this->changeType($this->live, 'first', NodeTypeManagerFactory::HEADLINE);
        $this->restore('first', self::CHANGE);

        self::assertSame(RestoreResult::AlreadyRestored, $this->restore('first', self::CHANGE));
    }

    public function testKeepsAValueTheUserWroteIntoAPropertyTheOldTypeLacks(): void
    {
        $this->changeType($this->live, 'first', NodeTypeManagerFactory::HEADLINE);
        $this->setProperties($this->workspace(), 'first', ['level' => '2']);

        self::assertSame(RestoreResult::HasOwnChange, $this->restore('first', self::CHANGE));
        self::assertSame('2', $this->property($this->workspace(), 'first', 'level'));
    }

    public function testKeepsContentThatTheOldTypeDoesNotAllow(): void
    {
        $this->createNode($this->live, 'box', NodeTypeManagerFactory::BOX);
        $this->changeType($this->live, 'box', NodeTypeManagerFactory::CONTAINER);
        $this->createNode($this->live, 'content', NodeTypeManagerFactory::TEXT, 'box');

        self::assertSame(RestoreResult::ContentNotAllowed, $this->restore('box', self::CHANGE));
        self::assertSame(NodeTypeManagerFactory::CONTAINER, $this->type($this->workspace(), 'box'));
        self::assertNotNull($this->node($this->workspace(), 'content'));
    }

    public function testKeepsContentOfACollectionThatTheOldTypeLacks(): void
    {
        $this->changeType($this->live, 'first', NodeTypeManagerFactory::TEASER);
        $this->createNode($this->live, 'content', NodeTypeManagerFactory::TEXT, $this->collectionOf('first'));

        self::assertSame(RestoreResult::ContentNotAllowed, $this->restore('first', self::CHANGE));
        self::assertNotNull($this->node($this->workspace(), 'content'));
    }

    public function testRemovesAnEmptyCollectionThatTheOldTypeLacks(): void
    {
        $this->changeType($this->live, 'first', NodeTypeManagerFactory::TEASER);
        $collection = $this->collectionOf('first');

        self::assertSame(RestoreResult::Restored, $this->restore('first', self::CHANGE));
        self::assertSame(NodeTypeManagerFactory::TEXT, $this->type($this->workspace(), 'first'));
        self::assertTrue($this->node($this->workspace(), $collection)?->tags->contain(NeosSubtreeTag::removed()));
    }

    public function testReportsAnOldTypeThatIsNotAllowedWhereTheNodeIsNow(): void
    {
        $this->changeType($this->live, 'first', NodeTypeManagerFactory::HEADLINE);
        $this->createNode($this->live, 'headlines', NodeTypeManagerFactory::HEADLINES);
        $this->translate('headlines');
        $this->handle(MoveNodeAggregate::create(
            $this->live,
            $this->dimension(self::LANGUAGE_EN),
            NodeAggregateId::fromString('first'),
            RelationDistributionStrategy::STRATEGY_GATHER_ALL,
            NodeAggregateId::fromString('headlines'),
        ));

        self::assertSame(RestoreResult::TypeNotAllowed, $this->restore('first', self::CHANGE));
        self::assertSame(NodeTypeManagerFactory::HEADLINE, $this->type($this->workspace(), 'first'));
    }

    /**
     * The id of the tethered collection of a teaser
     */
    private function collectionOf(string $node): string
    {
        $children = $this->contentRepository->getContentGraph($this->live)
            ->getSubgraph($this->dimension(self::LANGUAGE_EN), VisibilityConstraints::createEmpty())
            ->findChildNodes(NodeAggregateId::fromString($node), FindChildNodesFilter::create());
        return $children->first()?->aggregateId->value ?? self::fail('The node has no collection');
    }
}
