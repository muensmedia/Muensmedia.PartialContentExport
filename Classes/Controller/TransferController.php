<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Controller;

use GuzzleHttp\Psr7\Response;
use Muensmedia\PartialContentExport\Archive\Archive;
use Muensmedia\PartialContentExport\Archive\ArchiveException;
use Muensmedia\PartialContentExport\Archive\ArchiveFormat;
use Muensmedia\PartialContentExport\Backend\Pages;
use Muensmedia\PartialContentExport\Backend\Preview;
use Muensmedia\PartialContentExport\Backend\Transfers;
use Muensmedia\PartialContentExport\Export\ContentGraphReader;
use Muensmedia\PartialContentExport\Import\ImportException;
use Muensmedia\PartialContentExport\Import\Importer;
use Muensmedia\PartialContentExport\TransferService;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Log\ThrowableStorageInterface;
use Neos\Flow\Security\Context;
use Neos\Fusion\View\FusionView;
use Neos\Neos\Controller\Module\AbstractModuleController;
use Neos\Neos\Domain\Service\UserService;
use Neos\Neos\Domain\Service\WorkspaceService;
use Neos\Neos\FrontendRouting\SiteDetection\SiteDetectionResult;
use Neos\Neos\Security\Authorization\ContentRepositoryAuthorizationService;
use Neos\Utility\Files;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Downloads an export, and imports an uploaded one into a new workspace. For administrators.
 */
#[Flow\Scope('singleton')]
class TransferController extends AbstractModuleController
{
    protected $defaultViewObjectName = FusionView::class;

    #[Flow\InjectConfiguration(path: 'maximumUnpackedSize', package: 'Muensmedia.PartialContentExport')]
    protected int $maximumUnpackedSize = 0;

    #[Flow\InjectConfiguration(path: 'maximumJsonSize', package: 'Muensmedia.PartialContentExport')]
    protected int $maximumJsonSize = 0;

    #[Flow\Inject]
    protected ContentRepositoryRegistry $contentRepositoryRegistry;

    #[Flow\Inject]
    protected TransferService $transferService;

    #[Flow\Inject]
    protected ContentGraphReader $reader;

    #[Flow\Inject]
    protected Importer $importer;

    #[Flow\Inject]
    protected Preview $preview;

    #[Flow\Inject]
    protected Pages $pages;

    #[Flow\Inject]
    protected Transfers $transfers;

    #[Flow\Inject]
    protected Context $securityContext;

    #[Flow\Inject]
    protected UserService $userService;

    #[Flow\Inject]
    protected WorkspaceService $workspaceService;

    #[Flow\Inject]
    protected ContentRepositoryAuthorizationService $authorizationService;

    // injected by method, Flow does not fill a typed property with this interface
    private ThrowableStorageInterface $throwableStorage;

    public function injectThrowableStorage(ThrowableStorageInterface $throwableStorage): void
    {
        $this->throwableStorage = $throwableStorage;
    }

    protected function initializeAction(): void
    {
        parent::initializeAction();
        // the module privilege guards the module, this guards the actions whichever way they are reached
        if (!$this->securityContext->hasRole('Neos.Neos:Administrator')) {
            $this->throwStatus(403);
        }
    }

    /**
     * @param string $view "export" or "import"
     */
    public function indexAction(string $view = 'export'): void
    {
        $contentRepository = $this->contentRepository();
        $this->view->assignMultiple([
            'view' => $view === 'import' ? 'import' : 'export',
            'workspaces' => $this->workspaces($contentRepository),
            'uploadLimit' => ini_get('upload_max_filesize'),
        ]);
    }

    /**
     * The choices of a page, loaded by htmx
     *
     * @param string $field the name of the radio buttons
     * @param string $find part of a title, empty for the first pages of the tree
     * @param string $workspace where to look
     */
    public function pagesAction(string $field = 'page', string $find = '', string $workspace = 'live'): void
    {
        $contentRepository = $this->contentRepository();
        $workspaceName = $this->readableWorkspace($contentRepository, $workspace);
        $field = $field === 'target' ? 'target' : 'page';
        $chosen = $this->request->hasArgument($field) ? (string)$this->request->getArgument($field) : '';
        $choices = $this->pages->find($contentRepository, $workspaceName, trim($find));

        $this->view->assignMultiple([
            'field' => $field,
            'chosen' => $chosen,
            // listed on its own only if the choices do not hold it
            'chosenPage' => $chosen === '' || isset($choices['pages'][$chosen]) ? null : $this->pages->get($contentRepository, $workspaceName, $chosen),
            'pages' => $choices['pages'],
            'hasMore' => $choices['hasMore'],
        ]);
    }

    /**
     * What an export of a node would hold
     *
     * @param string $page the chosen page
     * @param string $id of any node, which is exported instead of the page
     */
    public function exportPreviewAction(string $page = '', string $id = '', string $workspace = 'live'): void
    {
        $contentRepository = $this->contentRepository();
        $workspaceName = $this->readableWorkspace($contentRepository, $workspace);
        $node = trim($id) === '' ? $page : trim($id);
        $document = null;
        $error = null;
        if ($node !== '') {
            try {
                $document = $this->reader->read($contentRepository, $workspaceName, [NodeAggregateId::fromString($node)]);
                // a root node has no parent to import it to
                if ($document->nodes[0]->parentId === null && $document->nodes[0]->parentRootType === null) {
                    $document = null;
                    $error = 'root';
                }
            } catch (\InvalidArgumentException) {
                $error = 'missing';
            }
        }

        $assets = $document === null ? null : $this->preview->assets($document);
        // a JSON file which could not be uploaded again is not offered
        $isTooLargeForJson = $document !== null
            && strlen($document->toJson()) + intdiv($assets['bytes'] * 4, 3) > $this->maximumJsonSize;
        $formats = [];
        foreach (ArchiveFormat::cases() as $format) {
            if (!$isTooLargeForJson || !in_array($format, [ArchiveFormat::Json, ArchiveFormat::JsonGz], true)) {
                $formats[$format->value] = $format->label();
            }
        }

        $this->view->assignMultiple([
            'error' => $error,
            'node' => $node,
            'workspace' => $workspaceName->value,
            'tree' => $document === null ? null : $this->preview->tree($contentRepository, $document),
            'assets' => $assets,
            'outsideReferences' => $document === null ? 0 : $this->preview->outsideReferences($document),
            'formats' => $formats,
            'isTooLargeForJson' => $isTooLargeForJson,
        ]);
    }

    public function downloadAction(string $node, string $format, string $workspace = 'live'): ResponseInterface
    {
        $contentRepository = $this->contentRepository();
        $workspaceName = $this->readableWorkspace($contentRepository, $workspace);
        $archiveFormat = ArchiveFormat::tryFrom($format) ?? $this->throwStatus(400);
        $token = $this->transfers->create($this->account());
        try {
            $directory = (string)($this->transfers->find($token, $this->account())['directory'] ?? '');
            Files::createDirectoryRecursively($directory . '/export');
            $this->transferService->export($contentRepository, $workspaceName, [NodeAggregateId::fromString($node)], $directory . '/export');
            Archive::pack($directory . '/export', $archiveFormat, $directory . '/archive');
            $size = (int)filesize($directory . '/archive');
            $stream = fopen($directory . '/archive', 'rb') ?: throw new \RuntimeException('The export could not be read', 1798800200);
        } finally {
            // the open stream stays readable
            $this->transfers->remove($token);
        }

        return new Response(200, [
            'Content-Type' => $archiveFormat->mediaType(),
            'Content-Length' => (string)$size,
            'Content-Disposition' => sprintf(
                'attachment; filename="content-%s-%s.%s"',
                preg_replace('/[^a-zA-Z0-9_-]/', '', substr($node, 0, 40)),
                date('Ymd-His'),
                $archiveFormat->value
            ),
            'Cache-Control' => 'no-store',
        ], $stream);
    }

    /**
     * Unpacks an upload and shows what importing it would do. Nothing is imported yet.
     */
    public function uploadAction(): void
    {
        $this->requirePost();
        $contentRepository = $this->contentRepository();
        $file = $this->request->getHttpRequest()->getUploadedFiles()['moduleArguments']['file'] ?? null;
        if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
            $this->view->assign('error', 'upload');
            return;
        }
        $account = $this->account();
        $token = $this->transfers->create($account);
        $directory = (string)($this->transfers->find($token, $account)['directory'] ?? '');
        try {
            $file->moveTo($directory . '/.upload');
            $format = Archive::unpack($directory . '/.upload', $directory, $this->maximumUnpackedSize, $this->maximumJsonSize);
            unlink($directory . '/.upload');
        } catch (ArchiveException $exception) {
            $this->transfers->remove($token);
            $this->view->assignMultiple(['error' => 'file', 'message' => $exception->getMessage()]);
            return;
        }
        $this->transfers->describe($token, $account, $format->value);
        $this->assignImportPreview($contentRepository, $token, '');
    }

    /**
     * The preview again, for another parent
     */
    public function previewAction(string $token, string $target = ''): void
    {
        $this->assignImportPreview($this->contentRepository(), $token, trim($target));
    }

    /**
     * Imports an upload into a new workspace
     *
     * @param bool $update whether nodes which exist already are updated
     */
    public function importAction(string $token, string $target = '', bool $update = false): void
    {
        $this->requirePost();
        $contentRepository = $this->contentRepository();
        $upload = $this->transfers->find($token, $this->account());
        if ($upload === null) {
            $this->view->assign('error', 'expired');
            return;
        }
        $workspaceName = WorkspaceName::fromString('import-' . date('Ymd-His') . '-' . substr($token, 0, 4));
        $problems = [];
        $report = null;
        $failure = null;
        try {
            $report = $this->transferService->import(
                $contentRepository,
                $workspaceName,
                $this->transferService->read($upload['directory']),
                $upload['directory'],
                $update,
                trim($target) === '' ? null : NodeAggregateId::fromString(trim($target)),
            );
            $this->transfers->remove($token);
        } catch (ImportException $exception) {
            $problems = $exception->problems;
        } catch (\Throwable $exception) {
            $this->throwableStorage->logThrowable($exception);
            $failure = $exception->getMessage();
        }

        $this->view->assignMultiple([
            'report' => $report,
            'problems' => $problems,
            'failure' => $failure,
            'workspaceName' => $workspaceName->value,
        ]);
    }

    private function assignImportPreview(ContentRepository $contentRepository, string $token, string $target): void
    {
        $upload = $this->transfers->find($token, $this->account());
        if ($upload === null) {
            $this->view->assign('error', 'expired');
            return;
        }
        $live = WorkspaceName::forLive();
        try {
            $document = $this->transferService->read($upload['directory']);
            $targetId = $target === '' ? null : NodeAggregateId::fromString($target);
            $problems = [];
            try {
                // the choice to update is made below the preview
                $this->importer->check($contentRepository, $live, $document, true, $targetId);
            } catch (ImportException $exception) {
                $problems = $exception->problems;
            }
            $tree = $this->preview->tree($contentRepository, $document, $live);
        } catch (\Throwable $exception) {
            $this->view->assignMultiple(['error' => 'file', 'message' => $exception->getMessage()]);
            return;
        }

        $this->view->assignMultiple([
            'token' => $token,
            'format' => ArchiveFormat::from($upload['format'])->label(),
            'target' => $target,
            'targetPage' => $target === '' ? null : $this->pages->get($contentRepository, $live, $target),
            'problems' => $problems,
            'tree' => $tree,
            'existing' => $tree['states']['changed'] + $tree['states']['unchanged'] + $tree['states']['conflict'],
            'assetCount' => count(glob($upload['directory'] . '/Assets/*.json') ?: []),
        ]);
    }

    /**
     * @return array<string,string> titles by workspace name, live first
     */
    private function workspaces(ContentRepository $contentRepository): array
    {
        $userId = $this->userService->getCurrentUser()?->getId();
        $workspaces = ['live' => ''];
        foreach ($contentRepository->findWorkspaces() as $workspace) {
            $name = $workspace->workspaceName;
            if ($this->authorizationService->getWorkspacePermissions($contentRepository->id, $name, $this->securityContext->getRoles(), $userId)->read) {
                $workspaces[$name->value] = $this->workspaceService->getWorkspaceMetadata($contentRepository->id, $name)->title->value;
            }
        }
        return $workspaces;
    }

    private function readableWorkspace(ContentRepository $contentRepository, string $name): WorkspaceName
    {
        return isset($this->workspaces($contentRepository)[$name]) ? WorkspaceName::fromString($name) : WorkspaceName::forLive();
    }

    private function account(): string
    {
        return (string)$this->securityContext->getAccount()?->getAccountIdentifier();
    }

    /**
     * Flow protects only unsafe methods against CSRF
     */
    private function requirePost(): void
    {
        if ($this->request->getHttpRequest()->getMethod() !== 'POST') {
            $this->throwStatus(405);
        }
    }

    private function contentRepository(): ContentRepository
    {
        return $this->contentRepositoryRegistry->get(
            SiteDetectionResult::fromRequest($this->request->getHttpRequest())->contentRepositoryId
        );
    }
}
