<?php

declare(strict_types=1);

namespace Kiltau\History\Tests\Unit;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kiltau\History\Domain\Change;
use Kiltau\History\Domain\ChangeType;
use Kiltau\History\Domain\Cursor;
use Kiltau\History\Domain\DroppedValues;
use Kiltau\History\Domain\Entry;
use Kiltau\History\Domain\EntryKind;
use Kiltau\History\Domain\EntryMerger;
use Kiltau\History\Domain\HistoryFilter;
use Kiltau\History\Projection\HistoryFinder;
use Kiltau\History\Projection\HistoryProjection;
use Kiltau\History\Projection\HistoryTables;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\EventStore\EventInterface;
use Neos\ContentRepository\Core\Feature\NodeCreation\Event\NodeAggregateWithNodeWasCreated;
use Neos\ContentRepository\Core\Feature\NodeModification\Event\NodePropertiesWereSet;
use Neos\ContentRepository\Core\Feature\NodeMove\Event\NodeAggregateWasMoved;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Event\NodeReferencesWereSet;
use Neos\ContentRepository\Core\Feature\NodeRemoval\Event\NodeAggregateWasRemoved;
use Neos\ContentRepository\Core\Feature\NodeTypeChange\Event\NodeAggregateTypeWasChanged;
use Neos\ContentRepository\Core\Feature\NodeVariation\Event\NodePeerVariantWasCreated;
use Neos\ContentRepository\Core\Feature\RootNodeCreation\Event\RootNodeAggregateWithNodeWasCreated;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Event\SubtreeWasTagged;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Event\SubtreeWasUntagged;
use Neos\ContentRepository\Core\Feature\WorkspacePublication\Event\WorkspaceWasPublished;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\EventStore\Model\Event;
use Neos\EventStore\Model\Event\CorrelationId;
use Neos\EventStore\Model\Event\EventData;
use Neos\EventStore\Model\Event\EventId;
use Neos\EventStore\Model\Event\EventMetadata;
use Neos\EventStore\Model\Event\EventType;
use Neos\EventStore\Model\Event\SequenceNumber;
use Neos\EventStore\Model\Event\StreamName;
use Neos\EventStore\Model\Event\Version;
use Neos\EventStore\Model\EventEnvelope;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class HistoryProjectionTest extends TestCase
{
    private const array EN = ['language' => 'en'];
    private const array DE = ['language' => 'de'];

    private Connection $dbal;
    private HistoryProjection $projection;
    private HistoryFinder $finder;
    private int $sequenceNumber = 0;

    protected function setUp(): void
    {
        $this->dbal = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->projection = new HistoryProjection(
            $this->dbal,
            HistoryTables::forContentRepository(ContentRepositoryId::fromString('test')),
            static fn (string $nodeTypeName) => str_contains($nodeTypeName, ':Document'),
        );
        $this->projection->setUp();
        $this->finder = $this->projection->getState();
    }

    #[Test]
    public function onlyLiveEventsAreRecorded(): void
    {
        $this->create('home', title: 'Home', workspace: 'user-jane');
        self::assertSame(0, $this->countChangesets($this->filter()));

        $this->create('home', title: 'Home');
        self::assertSame(1, $this->countChangesets($this->filter()));
    }

    #[Test]
    public function aPublishKeepsAuthorAndPublisherApart(): void
    {
        $this->create('home', title: 'Home', correlation: 'publish-1', user: 'jane');
        $this->create('about', parent: 'home', title: 'About', correlation: 'publish-1', user: 'john');
        $this->publish('publish-1', user: 'jane', source: 'review');

        [$changeset] = $this->finder->findChangesets($this->filter(), 10);
        self::assertSame('jane', $changeset->userId);
        self::assertSame('review', $changeset->sourceWorkspaceName);
        self::assertSame(['jane', 'john'], array_map(static fn (Entry $entry) => $entry->authorId, $this->entries('publish-1')));
        self::assertEqualsCanonicalizing(['jane', 'john'], $this->finder->findPersonIds());
    }

    #[Test]
    public function changesKnowTheValueBefore(): void
    {
        $this->create('home', title: 'Home');
        $this->setProperties('home', ['title' => 'Welcome'], 'edit');

        [$entry] = $this->entries('edit');
        self::assertSame(EntryKind::Changed, $entry->kind);
        self::assertSame('Welcome', $entry->label);
        self::assertSame('Home', $entry->changes[0]->before['value']);
        self::assertSame('Welcome', $entry->changes[0]->after['value']);
    }

    #[Test]
    public function unsetPropertiesHaveNoValueAfter(): void
    {
        $this->create('home', title: 'Home');
        $this->apply(NodePropertiesWereSet::fromArray([
            ...$this->node('home'),
            'originDimensionSpacePoint' => self::EN,
            'affectedDimensionSpacePoints' => [self::EN],
            'propertyValues' => [],
            'propertiesToUnset' => ['title'],
        ]), 'edit');

        [$entry] = $this->entries('edit');
        self::assertSame('Home', $entry->changes[0]->before['value']);
        self::assertNull($entry->changes[0]->after);
        self::assertNull($entry->label);
    }

    #[Test]
    public function translationsStartWithTheSourceValuesAndChangeSeparately(): void
    {
        $this->create('home', title: 'Home');
        $this->apply(NodePeerVariantWasCreated::fromArray([
            ...$this->node('home'),
            'sourceOrigin' => self::EN,
            'peerOrigin' => self::DE,
            'peerSucceedingSiblings' => [['dimensionSpacePoint' => self::DE, 'nodeAggregateId' => null]],
        ]), 'translate');
        $this->setProperties('home', ['title' => 'Startseite'], 'edit-de', self::DE);
        $this->setProperties('home', ['title' => 'Welcome'], 'edit-en');

        self::assertSame(EntryKind::Translated, $this->entries('translate')[0]->kind);
        self::assertSame('Home', $this->entries('edit-de')[0]->changes[0]->before['value']);
        self::assertSame('Home', $this->entries('edit-en')[0]->changes[0]->before['value']);

        $german = HistoryFilter::create(dimension: DimensionSpacePoint::fromArray(self::DE)->hash);
        self::assertSame(2, $this->countChangesets($german));
    }

    #[Test]
    public function contentBelongsToTheDocumentItWasInAtThatTime(): void
    {
        $this->create('home', title: 'Home');
        $this->create('about', parent: 'home', title: 'About');
        $this->create('main', parent: 'home', type: 'Test:Collection', tethered: true);
        $this->create('text', parent: 'main', type: 'Test:Text', correlation: 'create');
        $this->move('text', 'about', 'move');

        self::assertSame('home', $this->entries('create')[0]->documentId);
        [$moved] = $this->entries('move');
        self::assertSame('about', $moved->documentId);
        self::assertSame('About', $moved->documentLabel);
        self::assertSame(ChangeType::Parent, $moved->changes[0]->type);
        self::assertSame('main', $moved->changes[0]->before['id']);
        self::assertSame(['id' => 'about', 'label' => 'About'], $moved->changes[0]->after);
    }

    #[Test]
    public function sortingIsAMoveWithoutChanges(): void
    {
        $this->create('home', title: 'Home');
        $this->move('home', null, 'sort');

        self::assertSame([], $this->entries('sort')[0]->changes);
    }

    #[Test]
    public function referencesAreCompared(): void
    {
        $this->create('home', title: 'Home');
        foreach (['first' => ['a'], 'second' => ['b', 'a']] as $correlation => $targets) {
            $this->apply(NodeReferencesWereSet::fromArray([
                ...$this->node('home'),
                'affectedSourceOriginDimensionSpacePoints' => [self::EN],
                'references' => [[
                    'referenceName' => 'related',
                    'references' => array_map(static fn (string $id) => ['target' => $id], $targets),
                ]],
            ]), $correlation);
        }

        self::assertNull($this->entries('first')[0]->changes[0]->before);
        self::assertSame(['a'], $this->entries('second')[0]->changes[0]->before);
        self::assertSame(['b', 'a'], $this->entries('second')[0]->changes[0]->after);
    }

    #[Test]
    public function softDeletionIsTheDeletionAndItsCleanUpIsTechnical(): void
    {
        $this->create('home', title: 'Home');
        $this->tag('home', 'removed', 'delete');
        $this->remove('home', 'clean-up');

        self::assertSame(EntryKind::Deleted, $this->entries('delete')[0]->kind);
        self::assertSame([], $this->entries('clean-up'));
        self::assertSame(EntryKind::Purged, $this->entries('clean-up', technical: true)[0]->kind);
    }

    #[Test]
    public function removalWithoutSoftDeletionIsTheDeletion(): void
    {
        $this->create('home', title: 'Home');
        $this->create('about', parent: 'home', title: 'About');
        $this->remove('home', 'delete');

        [$entry] = $this->entries('delete');
        self::assertSame(EntryKind::Deleted, $entry->kind);
        self::assertSame('Home', $entry->label);
        self::assertSame(0, (int)$this->dbal->fetchOne('SELECT COUNT(*) FROM cr_test_p_kiltau_history_node'));
    }

    #[Test]
    public function aRestoredNodeCanBeDeletedAgain(): void
    {
        $this->create('home', title: 'Home');
        $this->tag('home', 'removed', 'delete');
        $this->tag('home', 'removed', 'restore', false);
        $this->remove('home', 'delete-again');

        self::assertSame(EntryKind::Restored, $this->entries('restore')[0]->kind);
        self::assertSame(EntryKind::Deleted, $this->entries('delete-again')[0]->kind);
    }

    #[Test]
    public function hidingAndCustomTagsAreToldApart(): void
    {
        $this->create('home', title: 'Home');
        $this->tag('home', 'disabled', 'hide');
        $this->tag('home', 'disabled', 'show', false);
        $this->tag('home', 'members', 'tag');

        self::assertSame(EntryKind::Hidden, $this->entries('hide')[0]->kind);
        self::assertSame(EntryKind::Shown, $this->entries('show')[0]->kind);
        self::assertSame(EntryKind::Tagged, $this->entries('tag')[0]->kind);
        self::assertSame('members', $this->entries('tag')[0]->changes[0]->after);
    }

    #[Test]
    public function typeChangesAreRecorded(): void
    {
        $this->create('home', title: 'Home');
        $this->apply(NodeAggregateTypeWasChanged::fromArray([...$this->node('home'), 'newNodeTypeName' => 'Test:Document.Folder']), 'type');

        [$entry] = $this->entries('type');
        self::assertSame('Test:Document', $entry->changes[0]->before);
        self::assertSame('Test:Document.Folder', $entry->changes[0]->after);
        self::assertSame('home', $entry->documentId);
        self::assertSame([self::EN], array_values($entry->dimensions));
    }

    #[Test]
    public function onlyValuesLostWithTheOldTypeAreDropped(): void
    {
        $image = ['value' => 'a', 'type' => 'string'];
        $changes = [
            new Change(ChangeType::Property, 'image', $image, null),
            // of both types
            new Change(ChangeType::Property, 'ratio', ['value' => '4-3', 'type' => 'string'], null),
            // added by the new type
            new Change(ChangeType::Property, 'source', null, ['value' => 'local', 'type' => 'string']),
            // was never set
            new Change(ChangeType::Property, 'width', null, null),
            new Change(ChangeType::Reference, 'link', ['home'], []),
        ];

        self::assertSame(
            ['image' => $image],
            DroppedValues::of($changes, ['image', 'ratio', 'width', 'link'], ['ratio', 'source'])
        );
    }

    #[Test]
    public function eventsOnUnknownNodesDoNotFail(): void
    {
        $this->setProperties('unknown', ['title' => 'x'], 'edit');
        $this->move('unknown', 'nowhere', 'move');
        $this->tag('unknown', 'removed', 'delete');
        $this->remove('unknown', 'remove');

        self::assertSame(4, $this->countChangesets($this->filter()));
        self::assertNull($this->entries('edit')[0]->label);
    }

    #[Test]
    public function applyingAnEventAgainChangesNothing(): void
    {
        $this->create('home', title: 'Home');
        $before = $this->dbal->fetchAllAssociative('SELECT * FROM cr_test_p_kiltau_history_entry');
        $this->sequenceNumber = 0;
        $this->create('home', title: 'Home');

        self::assertSame($before, $this->dbal->fetchAllAssociative('SELECT * FROM cr_test_p_kiltau_history_entry'));
    }

    #[Test]
    public function filtersCombine(): void
    {
        $this->create('home', title: 'Home', correlation: 'one', user: 'jane');
        $this->create('about', parent: 'home', title: 'About', correlation: 'two', user: 'john');

        self::assertSame(1, $this->countChangesets(HistoryFilter::create(personId: 'jane')));
        self::assertSame(1, $this->countChangesets(HistoryFilter::create(documentId: 'about')));
        self::assertSame(0, $this->countChangesets(HistoryFilter::create(personId: 'jane', documentId: 'about')));
        self::assertSame(2, $this->countChangesets(HistoryFilter::create(from: '2026-01-01', to: '2026-01-01')));
        self::assertSame(0, $this->countChangesets(HistoryFilter::create(from: '2026-01-02')));
        self::assertSame(0, $this->countChangesets(HistoryFilter::create(to: '2025-12-31')));
        self::assertSame('About', $this->finder->findDocuments(['one', 'two'], $this->filter())['two'][0]->label);
    }

    #[Test]
    public function changesBelongToTheSiteTheyWereMadeIn(): void
    {
        $this->createSites('first', 'second');
        $this->create('about', parent: 'first', title: 'About', correlation: 'one');
        $this->create('text', parent: 'about', type: 'Test:Text', correlation: 'text');
        $this->create('contact', parent: 'second', title: 'Contact', correlation: 'two');

        self::assertSame('first', $this->entries('create-first')[0]->siteId);
        self::assertSame('first', $this->entries('text')[0]->siteId);
        self::assertSame('second', $this->entries('two')[0]->siteId);
        self::assertNull($this->entries('create-sites', technical: true)[0]->siteId);
        self::assertEqualsCanonicalizing(['first', 'second'], $this->finder->findSiteIds());
        self::assertSame(3, $this->countChangesets(HistoryFilter::create(siteId: 'first')));

        $this->move('text', 'contact', 'move');
        self::assertSame('second', $this->entries('move')[0]->siteId);
    }

    #[Test]
    public function hiddenSitesLeaveNoTrace(): void
    {
        $this->createSites('first', 'second');
        $this->create('open', parent: 'first', title: 'Open', correlation: 'publish', user: 'jane');
        $this->create('secret', parent: 'second', title: 'Secret', correlation: 'publish', user: 'john');
        $this->create('plan', parent: 'second', title: 'Plan', correlation: 'other', user: 'john');
        $this->publish('publish', user: 'jane', source: 'review');

        $filter = HistoryFilter::create()->withHiddenSites(['second']);
        self::assertSame(['publish', 'create-first'], array_map(static fn ($changeset) => $changeset->id, $this->finder->findChangesets($filter, 10)));
        self::assertSame(2, $this->countChangesets($filter));
        self::assertSame(['open'], array_map(static fn ($document) => $document->id, $this->finder->findDocuments(['publish'], $filter)['publish']));
        self::assertCount(1, $this->finder->findEntries('publish', $filter));
        self::assertSame([], $this->finder->findEntries('other', $filter));
        self::assertSame(['jane'], $this->finder->findPersonIds(['second']));
        self::assertNull($this->finder->findLatestDocumentLabel('secret', ['second']));
        self::assertSame('Secret', $this->finder->findLatestDocumentLabel('secret'));
        self::assertSame(0, $this->countChangesets(HistoryFilter::create(siteId: 'second')->withHiddenSites(['second'])));
        self::assertArrayNotHasKey('hiddenSiteIds', $filter->toArguments());
    }

    #[Test]
    public function changesetsAreListedNewestFirstAndOnce(): void
    {
        $this->create('home', title: 'Home', correlation: 'one', user: 'jane');
        $this->create('about', parent: 'home', title: 'About', correlation: 'two', user: 'jane');
        $this->setProperties('about', ['title' => 'Us'], 'two', user: 'jane');
        $this->create('contact', parent: 'home', title: 'Contact', correlation: 'three', user: 'jane');
        $this->publish('one', user: 'john', source: 'review');

        $ids = static fn (array $changesets) => array_map(static fn ($changeset) => $changeset->id, $changesets);
        $newest = $this->finder->findChangesets($this->filter(), 2);
        self::assertSame(['three', 'two'], $ids($newest));
        $cursor = new Cursor($newest[1]->recordedAt, $newest[1]->sequenceNumber);
        self::assertSame(['one'], $ids($this->finder->findChangesets($this->filter(), 2, $cursor)));
        self::assertSame(['two'], $ids($this->finder->findChangesets(HistoryFilter::create(documentId: 'about'), 10)));
        // john only published, jane only edited it
        self::assertSame(['one'], $ids($this->finder->findChangesets(HistoryFilter::create(personId: 'john'), 10)));
        self::assertEqualsCanonicalizing(['jane', 'john'], $this->finder->findPersonIds());
        self::assertEqualsCanonicalizing(['jane', 'john'], $this->finder->findPersonIds(['elsewhere']));
    }

    #[Test]
    public function editsThatCancelOutDisappearWhenMerged(): void
    {
        $this->create('home', title: 'Home');
        $this->setProperties('home', ['hidden' => true, 'title' => 'New'], 'publish');
        $this->setProperties('home', ['hidden' => false], 'publish');

        $merged = EntryMerger::merge($this->entries('publish'));
        self::assertCount(1, $merged);
        self::assertSame(['title'], array_map(static fn ($change) => $change->name, $merged[0]->changes));

        $this->setProperties('home', ['hidden' => true], 'nothing');
        $this->setProperties('home', ['hidden' => false], 'nothing');
        self::assertSame([], EntryMerger::merge($this->entries('nothing')));
    }

    #[Test]
    public function hidingAndShowingAgainCancelsOut(): void
    {
        $this->create('home', title: 'Home');
        // shown and hidden again, as when a hidden page gets a new date
        $this->tag('home', 'disabled', 'twice', isTagged: false);
        $this->tag('home', 'disabled', 'twice');
        self::assertSame([], EntryMerger::merge($this->entries('twice')));

        $this->tag('home', 'disabled', 'thrice', isTagged: false);
        $this->tag('home', 'disabled', 'thrice');
        $this->tag('home', 'disabled', 'thrice', isTagged: false);
        self::assertSame(
            [EntryKind::Shown],
            array_map(static fn (Entry $entry) => $entry->kind, EntryMerger::merge($this->entries('thrice')))
        );

        // who hid and who showed it stays visible
        $this->tag('home', 'disabled', 'shared', user: 'jane');
        $this->tag('home', 'disabled', 'shared', isTagged: false, user: 'john');
        self::assertCount(2, EntryMerger::merge($this->entries('shared')));
    }

    #[Test]
    public function editsOfANewNodeAreMergedIntoItsCreation(): void
    {
        $this->create('home', title: 'Home');
        $this->create('about', parent: 'home', title: 'New page', correlation: 'publish');
        $this->setProperties('about', ['title' => 'About'], 'publish');
        $this->move('about', null, 'publish');

        $merged = EntryMerger::merge($this->entries('publish'));
        self::assertCount(1, $merged);
        self::assertSame(EntryKind::Created, $merged[0]->kind);
        self::assertSame('About', $merged[0]->label);
        self::assertSame('About', $merged[0]->changes[0]->after['value']);
        self::assertNull($merged[0]->changes[0]->before);
    }

    #[Test]
    public function editsOfDifferentAuthorsStaySeparate(): void
    {
        $this->create('home', title: 'Home');
        $this->setProperties('home', ['title' => 'A'], 'publish', user: 'jane');
        $this->setProperties('home', ['title' => 'B'], 'publish', user: 'john');

        self::assertCount(2, EntryMerger::merge($this->entries('publish')));
    }

    #[Test]
    public function olderChangesetsFollowACursor(): void
    {
        $this->create('home', title: 'Home', correlation: 'first');
        $this->create('about', parent: 'home', title: 'About', correlation: 'second');
        $this->create('contact', parent: 'home', title: 'Contact', correlation: 'third');
        [$newest] = $this->finder->findChangesets($this->filter(), 1);

        // all three were recorded in the same second, and a newer one must not shift the list
        $this->create('imprint', parent: 'home', title: 'Imprint', correlation: 'fourth');
        $cursor = Cursor::fromString((new Cursor($newest->recordedAt, $newest->sequenceNumber))->toString());

        foreach ([$this->filter(), HistoryFilter::create(from: '2026-01-01')] as $filter) {
            self::assertSame(
                ['second', 'first'],
                array_map(static fn ($changeset) => $changeset->id, $this->finder->findChangesets($filter, 10, $cursor))
            );
        }
        self::assertNull(Cursor::fromString('1 OR 1=1'));
    }

    #[Test]
    public function recentDocumentsAreTheLastChangedOnes(): void
    {
        $this->create('home', title: 'Home');
        $this->create('about', parent: 'home', title: 'About');
        $this->setProperties('home', ['title' => 'Start'], 'edit');

        $documents = $this->finder->findRecentDocuments([], 10);

        self::assertSame(['home', 'about'], array_map(static fn ($document) => $document->id, $documents));
        self::assertSame('Start', $documents[0]->label);
        self::assertCount(1, $this->finder->findRecentDocuments([], 1));
    }

    #[Test]
    public function entriesCanBeReadForSomeDocuments(): void
    {
        $this->create('home', title: 'Home', correlation: 'publish');
        $this->create('about', parent: 'home', title: 'About', correlation: 'publish');

        $entries = $this->finder->findEntriesOfDocuments(['publish'], ['about'], $this->filter());

        self::assertSame(['about'], array_map(static fn (Entry $entry) => $entry->nodeAggregateId, $entries));
        self::assertSame([], $this->finder->findEntriesOfDocuments(['publish'], [], $this->filter()));
    }

    private function createSites(string ...$siteIds): void
    {
        $this->apply(RootNodeAggregateWithNodeWasCreated::fromArray([
            ...$this->node('sites'),
            'nodeTypeName' => 'Neos.Neos:Sites',
            'coveredDimensionSpacePoints' => [self::EN],
            'nodeAggregateClassification' => 'root',
        ]), 'create-sites');
        foreach ($siteIds as $siteId) {
            $this->create($siteId, parent: 'sites', title: ucfirst($siteId));
        }
    }

    private function countChangesets(HistoryFilter $filter): int
    {
        return count($this->finder->findChangesets($filter, 100));
    }

    private function filter(): HistoryFilter
    {
        return HistoryFilter::create();
    }

    /**
     * @return list<Entry>
     */
    private function entries(string $changesetId, bool $technical = false): array
    {
        return $this->finder->findEntries($changesetId, HistoryFilter::create(includeTechnical: $technical));
    }

    /**
     * @return array<string,string>
     */
    private function node(string $id, string $workspace = 'live'): array
    {
        return ['workspaceName' => $workspace, 'contentStreamId' => 'stream', 'nodeAggregateId' => $id];
    }

    private function create(
        string $id,
        string $parent = 'root',
        string $type = 'Test:Document',
        ?string $title = null,
        bool $tethered = false,
        string $workspace = 'live',
        ?string $correlation = null,
        string $user = 'jane',
    ): void {
        $this->apply(NodeAggregateWithNodeWasCreated::fromArray([
            ...$this->node($id, $workspace),
            'nodeTypeName' => $type,
            'originDimensionSpacePoint' => self::EN,
            'succeedingSiblingsForCoverage' => [['dimensionSpacePoint' => self::EN, 'nodeAggregateId' => null]],
            'parentNodeAggregateId' => $parent,
            'nodeName' => null,
            'initialPropertyValues' => $title === null ? [] : ['title' => ['value' => $title, 'type' => 'string']],
            'nodeAggregateClassification' => $tethered ? 'tethered' : 'regular',
            'nodeReferences' => [],
        ]), $correlation ?? 'create-' . $id, $user);
    }

    /**
     * @param array<string,string|bool> $values
     * @param array<string,string> $dimension
     */
    private function setProperties(string $id, array $values, string $correlation, array $dimension = self::EN, string $user = 'jane'): void
    {
        $this->apply(NodePropertiesWereSet::fromArray([
            ...$this->node($id),
            'originDimensionSpacePoint' => $dimension,
            'affectedDimensionSpacePoints' => [$dimension],
            'propertyValues' => array_map(static fn ($value) => ['value' => $value, 'type' => get_debug_type($value)], $values),
            'propertiesToUnset' => [],
        ]), $correlation, $user);
    }

    private function move(string $id, ?string $newParent, string $correlation): void
    {
        $this->apply(NodeAggregateWasMoved::fromArray([
            ...$this->node($id),
            'newParentNodeAggregateId' => $newParent,
            'succeedingSiblingsForCoverage' => [['dimensionSpacePoint' => self::EN, 'nodeAggregateId' => null]],
        ]), $correlation);
    }

    private function tag(string $id, string $tag, string $correlation, bool $isTagged = true, string $user = 'jane'): void
    {
        $values = [...$this->node($id), 'affectedDimensionSpacePoints' => [self::EN], 'tag' => $tag];
        $this->apply($isTagged ? SubtreeWasTagged::fromArray($values) : SubtreeWasUntagged::fromArray($values), $correlation, $user);
    }

    private function remove(string $id, string $correlation): void
    {
        $this->apply(NodeAggregateWasRemoved::fromArray([
            ...$this->node($id),
            'affectedCoveredDimensionSpacePoints' => [self::EN],
        ]), $correlation);
    }

    private function publish(string $correlation, string $user, string $source): void
    {
        $this->apply(WorkspaceWasPublished::fromArray([
            'sourceWorkspaceName' => $source,
            'targetWorkspaceName' => 'live',
            'newSourceContentStreamId' => 'new',
            'previousSourceContentStreamId' => 'old',
            'partial' => false,
        ]), $correlation, $user);
    }

    private function apply(EventInterface $event, string $correlation, string $user = 'jane'): void
    {
        $this->sequenceNumber++;
        $this->projection->apply($event, new EventEnvelope(
            new Event(
                EventId::create(),
                EventType::fromString('Test'),
                EventData::fromString('{}'),
                EventMetadata::fromArray([
                    'initiatingUserId' => $user,
                    'initiatingTimestamp' => '2026-01-01T10:00:00+02:00',
                ]),
                null,
                CorrelationId::fromString($correlation),
            ),
            StreamName::fromString('test'),
            Version::fromInteger($this->sequenceNumber),
            SequenceNumber::fromInteger($this->sequenceNumber),
            new \DateTimeImmutable('2026-01-01 12:00:00'),
        ));
    }
}
