<?php

declare(strict_types=1);

namespace Kiltau\History\Controller;

use Kiltau\History\Domain\HistoryFilter;
use Kiltau\History\Domain\RestoreResult;
use Kiltau\History\Projection\HistoryFinder;
use Kiltau\History\Service\HistoryPresenter;
use Kiltau\History\Service\Labels;
use Kiltau\History\Service\LiveNodes;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Security\Context;
use Neos\Fusion\View\FusionView;
use Neos\Neos\Controller\Module\AbstractModuleController;
use Neos\Neos\Domain\NodeLabel\NodeLabelGeneratorInterface;
use Neos\Neos\Domain\Service\UserService;
use Neos\Neos\FrontendRouting\SiteDetection\SiteDetectionResult;
use Neos\Neos\Security\Authorization\ContentRepositoryAuthorizationService;

/**
 * Shows what was changed on the live site. The only thing it writes are restored values, into the user's workspace.
 */
#[Flow\Scope('singleton')]
class HistoryController extends AbstractModuleController
{
    private const int CHANGESETS_PER_PAGE = 20;
    private const int DOCUMENTS_PER_REQUEST = 20;

    protected $defaultViewObjectName = FusionView::class;

    #[Flow\Inject]
    protected ContentRepositoryRegistry $contentRepositoryRegistry;

    #[Flow\Inject]
    protected ContentRepositoryAuthorizationService $authorizationService;

    #[Flow\Inject]
    protected NodeLabelGeneratorInterface $nodeLabelGenerator;

    #[Flow\Inject]
    protected Context $securityContext;

    #[Flow\Inject]
    protected UserService $userService;

    #[Flow\Inject]
    protected HistoryPresenter $presenter;

    #[Flow\Inject]
    protected Labels $labels;

    public function indexAction(
        ?string $person = null,
        ?string $dimension = null,
        ?string $document = null,
        ?string $from = null,
        ?string $to = null,
        bool $technical = false,
        int $page = 1,
        ?string $site = null,
    ): void {
        $contentRepository = $this->contentRepository();
        $liveNodes = $this->liveNodes($contentRepository);
        $sites = $this->presenter->sites($contentRepository, $liveNodes);
        $filter = HistoryFilter::create($person, $dimension, $document, $from, $to, $technical, $site)
            ->withHiddenSites($sites['hidden']);
        $finder = $contentRepository->projectionState(HistoryFinder::class);
        // within one site, naming it on every row says nothing
        $showSites = count($sites['visible']) > 1 && $filter->siteId === null;

        // the upper bound keeps the offset an integer
        $page = min(max(1, $page), 1_000_000);
        $changesets = $this->presenter->changesets(
            $contentRepository,
            $liveNodes,
            $filter,
            $showSites ? $sites['visible'] : [],
            self::CHANGESETS_PER_PAGE,
            ($page - 1) * self::CHANGESETS_PER_PAGE
        );

        $this->view->assignMultiple([
            'changesets' => $changesets['items'],
            'filter' => $filter,
            'filterArguments' => $filter->toArguments(),
            'withoutDocumentArguments' => $filter->withoutDocument()->toArguments(),
            'documentLabel' => $filter->documentId === null
                ? null
                : $this->presenter->documentLabel($liveNodes, $filter->documentId, $finder->findLatestDocumentLabel($filter->documentId, $filter->hiddenSiteIds)),
            'persons' => $this->personOptions($finder, $filter->hiddenSiteIds),
            'sites' => $sites['visible'],
            'showSites' => $showSites,
            'dimensions' => $this->dimensionOptions($contentRepository),
            'page' => $page,
            'hasOlder' => $changesets['hasOlder'],
        ]);
    }

    /**
     * The changes of one changeset, loaded by htmx when its row is opened
     */
    public function detailsAction(
        string $changeset,
        ?string $person = null,
        ?string $dimension = null,
        ?string $document = null,
        ?string $from = null,
        ?string $to = null,
        bool $technical = false,
        int $offset = 0,
        ?string $site = null,
    ): void {
        $contentRepository = $this->contentRepository();
        $liveNodes = $this->liveNodes($contentRepository);
        $filter = HistoryFilter::create($person, $dimension, $document, $from, $to, $technical, $site)
            ->withHiddenSites($this->presenter->sites($contentRepository, $liveNodes)['hidden']);
        $offset = max(0, $offset);
        $documents = $this->presenter->documents(
            $contentRepository,
            $liveNodes,
            $filter,
            $changeset,
            self::DOCUMENTS_PER_REQUEST,
            $offset
        );
        $nextOffset = $offset + self::DOCUMENTS_PER_REQUEST;
        $this->view->assignMultiple([
            'documents' => $documents['items'],
            'isEmpty' => $documents['total'] === 0,
            'moreDocuments' => max(0, $documents['total'] - $nextOffset),
            'moreArguments' => ['changeset' => $changeset, 'offset' => $nextOffset, ...$filter->toArguments()],
        ]);
    }

    /**
     * Writes an old value into the workspace of the user, loaded by htmx in place of the button
     */
    public function restoreAction(
        string $changeset,
        int $entry,
        string $change,
        ?string $person = null,
        ?string $dimension = null,
        ?string $document = null,
        ?string $from = null,
        ?string $to = null,
        bool $technical = false,
        ?string $site = null,
    ): void {
        // Flow protects only unsafe methods against CSRF
        if ($this->request->getHttpRequest()->getMethod() !== 'POST') {
            $this->throwStatus(405);
        }
        $contentRepository = $this->contentRepository();
        $liveNodes = $this->liveNodes($contentRepository);
        $filter = HistoryFilter::create($person, $dimension, $document, $from, $to, $technical, $site)
            ->withHiddenSites($this->presenter->sites($contentRepository, $liveNodes)['hidden']);
        $result = $this->presenter->restore($contentRepository, $liveNodes, $filter, $changeset, $entry, $change);
        $this->view->assignMultiple([
            'result' => $result->value,
            'isRestored' => $result === RestoreResult::Restored,
        ]);
    }

    private function contentRepository(): ContentRepository
    {
        return $this->contentRepositoryRegistry->get(
            SiteDetectionResult::fromRequest($this->request->getHttpRequest())->contentRepositoryId
        );
    }

    private function liveNodes(ContentRepository $contentRepository): LiveNodes
    {
        return new LiveNodes(
            $contentRepository,
            $this->authorizationService,
            $this->nodeLabelGenerator,
            $this->securityContext->getRoles(),
            $this->userService->currentUserIsAdministrator(),
        );
    }

    /**
     * @param list<string> $hiddenSiteIds
     * @return array<string,string>
     */
    private function personOptions(HistoryFinder $finder, array $hiddenSiteIds): array
    {
        $options = [];
        foreach ($finder->findPersonIds($hiddenSiteIds) as $personId) {
            $options[$personId] = $this->labels->person($personId);
        }
        natcasesort($options);
        return $options;
    }

    /**
     * @return array<string,string>
     */
    private function dimensionOptions(ContentRepository $contentRepository): array
    {
        $options = [];
        foreach ($contentRepository->getVariationGraph()->getDimensionSpacePoints() as $dimensionSpacePoint) {
            $options[$dimensionSpacePoint->hash] = $this->labels->dimensionSpacePoint($contentRepository, $dimensionSpacePoint->coordinates);
        }
        return $options;
    }
}
