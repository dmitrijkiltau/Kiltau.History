<?php

declare(strict_types=1);

namespace Kiltau\History\Tests\Functional;

use Kiltau\History\Domain\RestoreResult;
use Kiltau\History\Service\Restorer;
use Kiltau\History\Tests\Functional\Fixtures\AuthProvider;
use Kiltau\History\Tests\Functional\Fixtures\NodeTypeManagerFactory;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Command\SetNodeReferences;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Dto\NodeReferencesForName;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Dto\NodeReferencesToWrite;
use Neos\ContentRepository\Core\Feature\NodeRemoval\Command\RemoveNodeAggregate;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Command\TagSubtree;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindReferencesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateIds;
use Neos\ContentRepository\Core\SharedModel\Node\NodeVariantSelectionStrategy;
use Neos\ContentRepository\Core\SharedModel\Node\ReferenceName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Flow\ResourceManagement\ResourceManager;
use Neos\Media\Domain\Model\Document;
use Neos\Media\Domain\Repository\AssetRepository;
use Neos\Neos\Domain\Service\WorkspaceService;
use Neos\Neos\Domain\SubtreeTagging\NeosSubtreeTag;

/**
 * Restoring values and references
 */
class RestorerTest extends ContentRepositoryTestCase
{
    private WorkspaceName $live;

    /** @var list<Document> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->live = WorkspaceName::forLive();
    }

    protected function tearDown(): void
    {
        array_map($this->deleteFile(...), $this->files);
        parent::tearDown();
    }

    /**
     * The value of "text" was "old" and is "new" on the live site
     */
    private function givenAChangedText(string $language = self::LANGUAGE_EN): void
    {
        $this->setProperties($this->live, 'first', ['text' => 'old'], $language);
        $this->setProperties($this->live, 'first', ['text' => 'new'], $language);
    }

    public function testWritesTheOldValueIntoTheWorkspaceAndNeverLive(): void
    {
        $this->givenAChangedText();

        self::assertSame(RestoreResult::Restored, $this->restore('first', 'property:text'));
        self::assertSame('old', $this->property($this->workspace(), 'first', 'text'));
        self::assertSame('new', $this->property($this->live, 'first', 'text'));
    }

    public function testUnsetsAValueThatWasNotSetBefore(): void
    {
        $this->setProperties($this->live, 'first', ['text' => 'new']);

        self::assertSame(RestoreResult::Restored, $this->restore('first', 'property:text'));
        self::assertNull($this->property($this->workspace(), 'first', 'text'));
    }

    public function testRestoresOnlyTheLanguageOfTheEntry(): void
    {
        $this->givenAChangedText(self::LANGUAGE_EN);
        $this->givenAChangedText(self::LANGUAGE_DE);

        self::assertSame(RestoreResult::Restored, $this->restore('first', 'property:text', self::LANGUAGE_DE));
        self::assertSame('old', $this->property($this->workspace(), 'first', 'text', self::LANGUAGE_DE));
        self::assertSame('new', $this->property($this->workspace(), 'first', 'text', self::LANGUAGE_EN));
    }

    public function testUpdatesAnOutdatedWorkspaceWithoutChangesFirst(): void
    {
        $workspace = $this->workspace();
        $this->givenAChangedText();

        self::assertSame(RestoreResult::Restored, $this->restore('first', 'property:text'));
        self::assertSame('old', $this->property($workspace, 'first', 'text'));
    }

    public function testReportsAValueThatIsAlreadyRestored(): void
    {
        $this->givenAChangedText();
        $this->restore('first', 'property:text');

        self::assertSame(RestoreResult::AlreadyRestored, $this->restore('first', 'property:text'));
    }

    public function testKeepsAValueTheUserChanged(): void
    {
        $this->givenAChangedText();
        $this->setProperties($this->workspace(), 'first', ['text' => 'not yet published']);

        self::assertSame(RestoreResult::HasOwnChange, $this->restore('first', 'property:text'));
        self::assertSame('not yet published', $this->property($this->workspace(), 'first', 'text'));
    }

    public function testReportsANodeTheUserHasDeleted(): void
    {
        $this->givenAChangedText();
        $this->handle(TagSubtree::create(
            $this->workspace(),
            NodeAggregateId::fromString('first'),
            $this->dimension(self::LANGUAGE_EN),
            NodeVariantSelectionStrategy::STRATEGY_ALL_VARIANTS,
            NeosSubtreeTag::removed(),
        ));

        self::assertSame(RestoreResult::NodeMissing, $this->restore('first', 'property:text'));
    }

    public function testDoesNotRestoreFromTheEntryThatCreatedTheNode(): void
    {
        $this->createNode($this->live, 'second', NodeTypeManagerFactory::TEXT, values: ['text' => 'new']);

        self::assertSame(RestoreResult::NotRestorable, $this->restore('second', 'property:text'));
    }

    public function testReportsADeniedChange(): void
    {
        $this->givenAChangedText();
        AuthProvider::$denied = ['first'];

        self::assertSame(RestoreResult::Denied, $this->restore('first', 'property:text'));
        self::assertSame('new', $this->property($this->workspace(), 'first', 'text'));
    }

    public function testReportsAFailedChange(): void
    {
        $this->givenAChangedText();
        AuthProvider::$failing = ['first'];

        self::assertSame(RestoreResult::Failed, $this->restore('first', 'property:text'));
        self::assertSame('new', $this->property($this->workspace(), 'first', 'text'));
    }

    public function testRestoresReferences(): void
    {
        $this->givenChangedReferences('related');

        self::assertSame(RestoreResult::Restored, $this->restore('first', 'reference:related'));
        self::assertSame(['second'], $this->targets($this->workspace(), 'related'));
        self::assertSame(['third'], $this->targets($this->live, 'related'));
    }

    public function testReportsAReferenceToANodeThatNoLongerExists(): void
    {
        $this->givenChangedReferences('related');
        $this->handle(RemoveNodeAggregate::create(
            $this->live,
            NodeAggregateId::fromString('second'),
            $this->dimension(self::LANGUAGE_EN),
            NodeVariantSelectionStrategy::STRATEGY_ALL_VARIANTS,
        ));

        self::assertSame(RestoreResult::TargetMissing, $this->restore('first', 'reference:related'));
        self::assertSame(['third'], $this->targets($this->workspace(), 'related'));
    }

    public function testDoesNotRestoreReferencesThatHaveProperties(): void
    {
        $this->givenChangedReferences('annotated');

        self::assertSame(RestoreResult::NotRestorable, $this->restore('first', 'reference:annotated'));
    }

    public function testRestoresAFile(): void
    {
        $old = $this->createFile('old');
        $this->setProperties($this->live, 'first', ['file' => $old]);
        $this->setProperties($this->live, 'first', ['file' => $this->createFile('new')]);

        self::assertSame(RestoreResult::Restored, $this->restore('first', 'property:file'));
        self::assertSame($old, $this->property($this->workspace(), 'first', 'file'));
    }

    public function testReportsAFileThatNoLongerExists(): void
    {
        $old = $this->createFile('old');
        $this->setProperties($this->live, 'first', ['file' => $old]);
        $this->setProperties($this->live, 'first', ['file' => null]);
        $this->deleteFile($old);
        // Flow would still find the file it added itself. The history is used in a later request.
        $this->objectManager->get(PersistenceManagerInterface::class)->clearState();

        self::assertSame(RestoreResult::TargetMissing, $this->restore('first', 'property:file'));
    }

    public function testTellsWhatIsRestoredWithoutCreatingAWorkspace(): void
    {
        $this->givenAChangedText();
        $restorer = $this->objectManager->get(Restorer::class);
        $entry = $this->entry('first', 'property:text');
        $isRestored = fn () => $restorer->isRestored(
            $this->contentRepository,
            $restorer->currentContentGraph($this->contentRepository),
            $entry,
            $entry->changes[0],
        );

        self::assertFalse($isRestored());
        $workspaceService = $this->objectManager->get(WorkspaceService::class);
        try {
            $workspaceService->getPersonalWorkspaceForUser($this->contentRepository->id, $this->user->getId());
            self::fail('Reading created a workspace');
        } catch (\RuntimeException) {
        }

        $this->restore('first', 'property:text');
        self::assertTrue($isRestored());
    }

    /**
     * The reference of "first" pointed to "second" and points to "third" on the live site
     */
    private function givenChangedReferences(string $name): void
    {
        foreach (['second', 'third'] as $node) {
            $this->createNode($this->live, $node, NodeTypeManagerFactory::TEXT);
        }
        foreach (['second', 'third'] as $target) {
            $this->handle(SetNodeReferences::create(
                $this->live,
                NodeAggregateId::fromString('first'),
                OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimension(self::LANGUAGE_EN)),
                NodeReferencesToWrite::create(NodeReferencesForName::fromTargets(
                    ReferenceName::fromString($name),
                    NodeAggregateIds::fromArray([$target]),
                )),
            ));
        }
    }

    /**
     * @return list<string>
     */
    private function targets(WorkspaceName $workspaceName, string $name): array
    {
        $references = $this->contentRepository->getContentGraph($workspaceName)
            ->getSubgraph($this->dimension(self::LANGUAGE_EN), VisibilityConstraints::createEmpty())
            ->findReferences(
                NodeAggregateId::fromString('first'),
                FindReferencesFilter::create(referenceName: $name),
            );
        $targets = [];
        foreach ($references as $reference) {
            $targets[] = $reference->node->aggregateId->value;
        }
        return $targets;
    }

    private function createFile(string $content): Document
    {
        $file = new Document($this->objectManager->get(ResourceManager::class)->importResourceFromContent($content, $content . '.txt'));
        $this->objectManager->get(AssetRepository::class)->add($file);
        $this->objectManager->get(PersistenceManagerInterface::class)->persistAll();
        return $this->files[] = $file;
    }

    private function deleteFile(Document $file): void
    {
        $this->files = array_values(array_filter($this->files, static fn (Document $other) => $other !== $file));
        // not through the repository, which asks the repositories configured for Neos where the file is used
        $persistenceManager = $this->objectManager->get(PersistenceManagerInterface::class);
        $persistenceManager->remove($file);
        $persistenceManager->persistAll();
    }
}
