<?php

declare(strict_types=1);

namespace Kiltau\History\Tests\Functional;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use GuzzleHttp\Psr7\ServerRequest;
use Kiltau\History\Domain\Entry;
use Kiltau\History\Domain\EntryMerger;
use Kiltau\History\Domain\HistoryFilter;
use Kiltau\History\Domain\RestoreResult;
use Kiltau\History\Projection\HistoryFinder;
use Kiltau\History\Projection\HistoryProjectionFactory;
use Kiltau\History\Service\HistoryPresenter;
use Kiltau\History\Service\LiveNodes;
use Kiltau\History\Service\Restorer;
use Kiltau\History\Tests\Functional\Fixtures\AuthProvider;
use Kiltau\History\Tests\Functional\Fixtures\AuthProviderFactory;
use Kiltau\History\Tests\Functional\Fixtures\NodeTypeManagerFactory;
use Neos\ContentRepository\Core\CommandHandler\CommandInterface;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Command\SetNodeProperties;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\Feature\NodeTypeChange\Command\ChangeNodeAggregateType;
use Neos\ContentRepository\Core\Feature\NodeTypeChange\Dto\NodeAggregateTypeChangeChildConstraintConflictResolutionMarkWithTagStrategy;
use Neos\ContentRepository\Core\Feature\NodeVariation\Command\CreateNodeVariant;
use Neos\ContentRepository\Core\Feature\RootNodeCreation\Command\CreateRootNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\WorkspaceCreation\Command\CreateRootWorkspace;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\Service\ContentRepositoryMaintainerFactory;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Workspace\ContentStreamId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Configuration\ConfigurationManager;
use Neos\Flow\Core\Booting\Scripts;
use Neos\Flow\Mvc\ActionRequest;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Flow\Security\Context;
use Neos\Flow\Tests\FunctionalTestCase;
use Neos\Flow\Utility\Algorithms;
use Neos\Neos\Domain\Model\User;
use Neos\Neos\Domain\Model\UserId;
use Neos\Neos\Domain\NodeLabel\NodeLabelGeneratorInterface;
use Neos\Neos\Domain\Repository\WorkspaceMetadataAndRoleRepository;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;
use Neos\Neos\Domain\Service\UserService;
use Neos\Neos\Domain\Service\WorkspaceService;
use Neos\Neos\Domain\SubtreeTagging\NeosSubtreeTag;
use Neos\Neos\Domain\SubtreeTagging\SoftRemoval\SoftRemovalGarbageCollector;
use Neos\Neos\Security\Authorization\ContentRepositoryAuthorizationService;
use Neos\Utility\ObjectAccess;

/**
 * A content repository of its own in the testing database, with the languages "en" and "de" and the history
 * projection. The live workspace has a site with a text element "first" in both languages. The logged in user has no
 * workspace until a test or a restore creates it.
 */
abstract class ContentRepositoryTestCase extends FunctionalTestCase
{
    protected const string LANGUAGE_EN = 'en';
    protected const string LANGUAGE_DE = 'de';

    protected ContentRepository $contentRepository;

    protected User $user;

    /** @var array<string,mixed> */
    private array $originalSettings;

    private UserService $originalUserService;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $objectManager = self::$bootstrap->getObjectManager();
        // an aborted run leaves tables without a migration history, which the migrations fail on
        (new SchemaTool($objectManager->get(EntityManagerInterface::class)))->dropDatabase();
        // workspaces have owners and roles, and files are stored, in tables that only the migrations create
        $settings = $objectManager->get(ConfigurationManager::class)
            ->getConfiguration(ConfigurationManager::CONFIGURATION_TYPE_SETTINGS, 'Neos.Flow');
        Scripts::executeCommand('neos.flow:doctrine:migrate', $settings, false);

        // The workspace service needs the garbage collector, for which Neos configures a clock of
        // neos/contentrepository-testsuite in tests. None of these tests collects garbage, so a service with an empty
        // collector saves the dependency on that package.
        $objectManager->setInstance(WorkspaceService::class, new WorkspaceService(
            $objectManager->get(ContentRepositoryRegistry::class),
            $objectManager->get(WorkspaceMetadataAndRoleRepository::class),
            $objectManager->get(UserService::class),
            $objectManager->get(ContentRepositoryAuthorizationService::class),
            $objectManager->get(Context::class),
            (new \ReflectionClass(SoftRemovalGarbageCollector::class))->newInstanceWithoutConstructor(),
            null,
        ));
    }

    protected function setUp(): void
    {
        parent::setUp();
        // authorization checks are off, but reading content still asks for the roles of the request
        $this->securityContext->setRequest(ActionRequest::fromHttpRequest(
            new ServerRequest('GET', 'http://localhost/')
        ));
        $registry = $this->objectManager->get(ContentRepositoryRegistry::class);
        $this->originalSettings = $this->objectManager->get(ConfigurationManager::class)
            ->getConfiguration(ConfigurationManager::CONFIGURATION_TYPE_SETTINGS, 'Neos.ContentRepositoryRegistry');
        $id = ContentRepositoryId::fromString('history_test');
        $registry->injectSettings($this->settings($id));
        $registry->resetFactoryInstance($id);
        AuthProvider::$denied = AuthProvider::$failing = [];

        $maintainer = $registry->buildService($id, new ContentRepositoryMaintainerFactory());
        $error = $maintainer->setUp() ?? $maintainer->prune();
        self::assertNull($error, $error?->getMessage() ?? '');
        $this->contentRepository = $registry->get($id);

        // pruning the repository leaves owners and roles of its workspaces behind
        $connection = $this->objectManager->get(Connection::class);
        foreach (['neos_neos_workspace_metadata', 'neos_neos_workspace_role'] as $table) {
            $connection->delete($table, ['content_repository_id' => $id->value]);
        }
        $this->logIn();
        $this->createContent();
    }

    protected function tearDown(): void
    {
        $this->inject($this->objectManager->get(Restorer::class), 'userService', $this->originalUserService);
        $registry = $this->objectManager->get(ContentRepositoryRegistry::class);
        $registry->injectSettings($this->originalSettings);
        $registry->resetFactoryInstance($this->contentRepository->id);
        AuthProvider::$denied = AuthProvider::$failing = [];
        $this->tearDownWithoutDroppingTheDatabase();
    }

    protected function dimension(string $language): DimensionSpacePoint
    {
        return DimensionSpacePoint::fromArray(['language' => $language]);
    }

    protected function handle(CommandInterface $command): void
    {
        $this->contentRepository->handle($command);
    }

    /**
     * @param array<string,mixed> $values
     */
    protected function createNode(WorkspaceName $workspaceName, string $node, string $type, string $parent = 'site', array $values = []): void
    {
        $this->handle(CreateNodeAggregateWithNode::create(
            $workspaceName,
            NodeAggregateId::fromString($node),
            NodeTypeName::fromString($type),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimension(self::LANGUAGE_EN)),
            NodeAggregateId::fromString($parent),
            initialPropertyValues: PropertyValuesToWrite::fromArray($values),
        ));
    }

    protected function translate(string $node): void
    {
        $this->handle(CreateNodeVariant::create(
            WorkspaceName::forLive(),
            NodeAggregateId::fromString($node),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimension(self::LANGUAGE_EN)),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimension(self::LANGUAGE_DE)),
        ));
    }

    /**
     * @param array<string,mixed> $values NULL unsets
     */
    protected function setProperties(WorkspaceName $workspaceName, string $node, array $values, string $language = self::LANGUAGE_EN): void
    {
        $this->handle(SetNodeProperties::create(
            $workspaceName,
            NodeAggregateId::fromString($node),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimension($language)),
            PropertyValuesToWrite::fromArray($values),
        ));
    }

    protected function changeType(WorkspaceName $workspaceName, string $node, string $type): void
    {
        $this->handle(ChangeNodeAggregateType::create(
            $workspaceName,
            NodeAggregateId::fromString($node),
            NodeTypeName::fromString($type),
            new NodeAggregateTypeChangeChildConstraintConflictResolutionMarkWithTagStrategy(NeosSubtreeTag::removed()),
        ));
    }

    protected function node(WorkspaceName $workspaceName, string $node, string $language = self::LANGUAGE_EN): ?Node
    {
        return $this->contentRepository->getContentGraph($workspaceName)
            ->getSubgraph($this->dimension($language), VisibilityConstraints::createEmpty())
            ->findNodeById(NodeAggregateId::fromString($node));
    }

    protected function property(WorkspaceName $workspaceName, string $node, string $property, string $language = self::LANGUAGE_EN): mixed
    {
        return $this->node($workspaceName, $node, $language)?->getProperty($property);
    }

    protected function type(WorkspaceName $workspaceName, string $node): ?string
    {
        return $this->node($workspaceName, $node)?->nodeTypeName->value;
    }

    /**
     * The workspace of the logged in user, created on the current state of live if missing
     */
    protected function workspace(): WorkspaceName
    {
        $workspaceService = $this->objectManager->get(WorkspaceService::class);
        $workspaceService->createPersonalWorkspaceForUserIfMissing($this->contentRepository->id, $this->user);
        return $workspaceService->getPersonalWorkspaceForUser($this->contentRepository->id, $this->user->getId())->workspaceName;
    }

    /**
     * The newest entry of the history that lists this change of the node
     */
    protected function entry(string $node, string $changeKey, string $language = self::LANGUAGE_EN): Entry
    {
        $finder = $this->contentRepository->projectionState(HistoryFinder::class);
        $filter = HistoryFilter::create();
        foreach ($finder->findChangesets($filter, 100) as $changeset) {
            foreach (EntryMerger::merge($finder->findEntries($changeset->id, $filter)) as $entry) {
                if ($entry->nodeAggregateId !== $node || !isset($entry->dimensions[$this->dimension($language)->hash])) {
                    continue;
                }
                foreach ($entry->changes as $change) {
                    if ($change->key() === $changeKey) {
                        return $entry;
                    }
                }
            }
        }
        self::fail(sprintf('The history has no change "%s" of node "%s"', $changeKey, $node));
    }

    /**
     * What the button in the history does
     */
    protected function restore(string $node, string $changeKey, string $language = self::LANGUAGE_EN): RestoreResult
    {
        $entry = $this->entry($node, $changeKey, $language);
        return $this->objectManager->get(HistoryPresenter::class)->restore(
            $this->contentRepository,
            $this->liveNodes(),
            HistoryFilter::create(),
            $entry->changesetId,
            $entry->sequenceNumber,
            $changeKey,
        );
    }

    protected function liveNodes(): LiveNodes
    {
        return new LiveNodes(
            $this->contentRepository,
            $this->objectManager->get(ContentRepositoryAuthorizationService::class),
            $this->objectManager->get(NodeLabelGeneratorInterface::class),
            $this->securityContext->getRoles(),
            false,
        );
    }

    /**
     * A user that is not in the database is enough, the workspace only keeps the id
     */
    private function logIn(): void
    {
        $this->user = $this->createStub(User::class);
        $this->user->method('getId')->willReturn(UserId::fromString(Algorithms::generateUUID()));
        $this->user->method('getLabel')->willReturn('Editor');
        $userService = $this->createStub(UserService::class);
        $userService->method('getCurrentUser')->willReturn($this->user);

        $this->originalUserService = $this->objectManager->get(UserService::class);
        $this->inject($this->objectManager->get(Restorer::class), 'userService', $userService);
    }

    /**
     * @return array<string,mixed>
     */
    private function settings(ContentRepositoryId $id): array
    {
        $settings = $this->originalSettings;
        $repository = $settings['presets']['default'];
        // only the history of the installation takes part, so the tests run the same everywhere
        $repository['projections'] = [
            'Kiltau.History:HistoryProjection' => ['factoryObjectName' => HistoryProjectionFactory::class],
        ];
        $repository['commandHooks'] = [];
        $repository['contentGraphProjection']['catchUpHooks'] = [];
        $repository['nodeTypeManager'] = ['factoryObjectName' => NodeTypeManagerFactory::class];
        $repository['authProvider'] = ['factoryObjectName' => AuthProviderFactory::class];
        $repository['contentDimensions'] = [
            'language' => ['values' => [self::LANGUAGE_EN => [], self::LANGUAGE_DE => []]],
        ];
        $settings['contentRepositories'] = [$id->value => $repository];
        return $settings;
    }

    private function createContent(): void
    {
        $live = WorkspaceName::forLive();
        $english = OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimension(self::LANGUAGE_EN));
        $sites = NodeAggregateId::fromString('sites');

        $this->handle(CreateRootWorkspace::create($live, ContentStreamId::create()));
        $this->handle(CreateRootNodeAggregateWithNode::create($live, $sites, NodeTypeNameFactory::forSites()));
        $this->handle(CreateNodeAggregateWithNode::create(
            $live,
            NodeAggregateId::fromString('site'),
            NodeTypeName::fromString('Neos.Neos:Site'),
            $english,
            $sites,
        )->withNodeName(NodeName::fromString('site')));
        $this->createNode($live, 'first', NodeTypeManagerFactory::TEXT);
        $this->translate('site');
        $this->translate('first');
    }

    /**
     * Flow drops the whole database after each test if a "path" is set, which is meant for SQLite. The tables of the
     * migrations would have to be created again every time.
     */
    private function tearDownWithoutDroppingTheDatabase(): void
    {
        $persistenceManager = $this->objectManager->get(PersistenceManagerInterface::class);
        $settings = ObjectAccess::getProperty($persistenceManager, 'settings', true);
        $withoutPath = $settings;
        $withoutPath['backendOptions']['path'] = null;
        ObjectAccess::setProperty($persistenceManager, 'settings', $withoutPath, true);
        try {
            parent::tearDown();
        } finally {
            ObjectAccess::setProperty($persistenceManager, 'settings', $settings, true);
        }
    }
}
