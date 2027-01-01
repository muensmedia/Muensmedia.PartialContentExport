<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport;

use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Muensmedia\PartialContentExport\Domain\Document;
use Muensmedia\PartialContentExport\Export\ContentGraphReader;
use Muensmedia\PartialContentExport\Import\Importer;
use Muensmedia\PartialContentExport\Import\ImportReport;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepository\Export\Asset\Adapters\AssetRepositoryAssetLoader;
use Neos\ContentRepository\Export\Asset\Adapters\ResourceManagerResourceLoader;
use Neos\ContentRepository\Export\Asset\AssetExporter;
use Neos\ContentRepository\Export\ProcessingContext;
use Neos\ContentRepository\Export\Processors\AssetRepositoryImportProcessor;
use Neos\ContentRepository\Export\Severity;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Flow\ResourceManagement\ResourceManager;
use Neos\Flow\ResourceManagement\ResourceRepository;
use Neos\Media\Domain\Repository\AssetRepository;
use Neos\Neos\Domain\Model\WorkspaceDescription;
use Neos\Neos\Domain\Model\WorkspaceRole;
use Neos\Neos\Domain\Model\WorkspaceRoleAssignment;
use Neos\Neos\Domain\Model\WorkspaceRoleAssignments;
use Neos\Neos\Domain\Model\WorkspaceTitle;
use Neos\Neos\Domain\Service\WorkspaceService;

/**
 * Entry point for commands and other packages.
 *
 * A transfer is a directory with "content.json" and the assets in "Assets/", "ImageVariants/" and "Resources/".
 *
 * @api
 */
#[Flow\Scope('singleton')]
class TransferService
{
    private const string CONTENT_FILE = 'content.json';

    #[Flow\Inject]
    protected ContentGraphReader $reader;

    #[Flow\Inject]
    protected Importer $importer;

    #[Flow\Inject]
    protected AssetRepository $assetRepository;

    #[Flow\Inject]
    protected ResourceRepository $resourceRepository;

    #[Flow\Inject]
    protected ResourceManager $resourceManager;

    #[Flow\Inject]
    protected PersistenceManagerInterface $persistenceManager;

    #[Flow\Inject]
    protected WorkspaceService $workspaceService;

    /**
     * Writes the subtrees below the given nodes, with their assets, into a directory
     *
     * @param list<NodeAggregateId> $rootIds
     * @return list<string> warnings
     */
    public function export(ContentRepository $contentRepository, WorkspaceName $workspaceName, array $rootIds, string $directory): array
    {
        $document = $this->reader->read($contentRepository, $workspaceName, $rootIds);
        $files = self::filesystem($directory);
        $files->write(self::CONTENT_FILE, $document->toJson());

        $warnings = [];
        $exporter = new AssetExporter($files, new AssetRepositoryAssetLoader($this->assetRepository), new ResourceManagerResourceLoader($this->resourceManager));
        foreach ($document->assetIds() as $assetId) {
            try {
                $exporter->exportAsset($assetId);
            } catch (\InvalidArgumentException | \RuntimeException $exception) {
                $warnings[] = $exception->getMessage();
            }
        }
        return $warnings;
    }

    public function read(string $directory): Document
    {
        $file = $directory . '/' . self::CONTENT_FILE;
        if (!is_file($file)) {
            throw new \InvalidArgumentException(sprintf('There is no "%s" in "%s"', self::CONTENT_FILE, $directory), 1798800030);
        }
        return Document::fromJson((string)file_get_contents($file));
    }

    /**
     * Imports a document. A workspace other than live is created if it does not exist.
     *
     * @param string $assetDirectory where the assets of the document are
     * @param bool $dryRun only check, write nothing
     */
    public function import(
        ContentRepository $contentRepository,
        WorkspaceName $workspaceName,
        Document $document,
        string $assetDirectory,
        bool $update = false,
        ?NodeAggregateId $targetParentId = null,
        bool $dryRun = false,
    ): ImportReport {
        $exists = $contentRepository->findWorkspaceByName($workspaceName) !== null;
        // check before anything is created
        $this->importer->check($contentRepository, $exists ? $workspaceName : WorkspaceName::forLive(), $document, $update, $targetParentId);
        if ($dryRun) {
            return new ImportReport();
        }

        $assetWarnings = $this->importAssets($assetDirectory);
        $this->importer->createMissingRootNodes($contentRepository, $document);
        if (!$exists) {
            $this->workspaceService->createSharedWorkspace(
                $contentRepository->id,
                $workspaceName,
                WorkspaceTitle::fromString($workspaceName->value),
                WorkspaceDescription::fromString('Imported content, to be checked before publishing'),
                WorkspaceName::forLive(),
                WorkspaceRoleAssignments::create(WorkspaceRoleAssignment::createForGroup('Neos.Neos:AbstractEditor', WorkspaceRole::COLLABORATOR)),
            );
        }
        $report = $this->importer->import($contentRepository, $workspaceName, $document, $update, $targetParentId);
        $report->warnings = [...$assetWarnings, ...$report->warnings];
        return $report;
    }

    /**
     * @return list<string> warnings
     */
    private function importAssets(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }
        $warnings = [];
        $processor = new AssetRepositoryImportProcessor($this->assetRepository, $this->resourceRepository, $this->resourceManager, $this->persistenceManager);
        $processor->run(new ProcessingContext(self::filesystem($directory), static function (Severity $severity, string $message) use (&$warnings): void {
            if ($severity !== Severity::NOTICE) {
                $warnings[] = $message;
            }
        }));
        return $warnings;
    }

    private static function filesystem(string $directory): Filesystem
    {
        return new Filesystem(new LocalFilesystemAdapter($directory));
    }
}
