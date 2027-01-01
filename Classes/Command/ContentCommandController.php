<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Command;

use Muensmedia\PartialContentExport\Import\ImportException;
use Muensmedia\PartialContentExport\TransferService;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Cli\CommandController;
use Neos\Utility\Files;

class ContentCommandController extends CommandController
{
    #[Flow\Inject]
    protected TransferService $transferService;

    #[Flow\Inject]
    protected ContentRepositoryRegistry $contentRepositoryRegistry;

    /**
     * Export nodes with their descendants, all language variants and assets
     *
     * Writes content.json and the assets to a directory, which "content:import" reads.
     *
     * @param string $path Directory to write to
     * @param string|null $source Id of the node to export
     * @param string $workspace Workspace to read from
     * @param string $contentRepository Content repository identifier
     */
    public function exportCommand(string $path, ?string $source = null, string $workspace = 'live', string $contentRepository = 'default'): void
    {
        if ($source === null) {
            $this->outputLine('<error>Name the node to export with --source</error>');
            $this->quit(1);
        }
        if (is_file($path . '/content.json')) {
            $this->outputLine('<error>"%s" holds an export already</error>', [$path]);
            $this->quit(1);
        }
        Files::createDirectoryRecursively($path);

        $this->outputWarnings($this->transferService->export(
            $this->contentRepository($contentRepository),
            WorkspaceName::fromString($workspace),
            [NodeAggregateId::fromString($source)],
            $path,
        ));
        $this->outputLine('Exported to "%s"', [$path]);
    }

    /**
     * Import an export into a new workspace, to be checked and published
     *
     * Reads the directory written by "content:export".
     *
     * @param string $path Directory of an export
     * @param string|null $workspace Workspace to write to, created if missing. Default: "import-<date>"
     * @param string|null $target Id of the parent node, if it differs from the source
     * @param string $onConflict What to do with nodes which exist already: "fail" or "update"
     * @param bool $dryRun Only check whether the import is possible
     * @param string $contentRepository Content repository identifier
     */
    public function importCommand(
        string $path,
        ?string $workspace = null,
        ?string $target = null,
        string $onConflict = 'fail',
        bool $dryRun = false,
        string $contentRepository = 'default',
    ): void {
        if (!in_array($onConflict, ['fail', 'update'], true)) {
            $this->outputLine('<error>--on-conflict must be "fail" or "update"</error>');
            $this->quit(1);
        }
        $repository = $this->contentRepository($contentRepository);
        $workspaceName = WorkspaceName::fromString($workspace ?? 'import-' . date('Ymd-His'));
        if (!file_exists($path)) {
            $this->outputLine('<error>"%s" does not exist</error>', [$path]);
            $this->quit(1);
        }
        $problems = [];
        try {
            $report = $this->transferService->import(
                $repository,
                $workspaceName,
                $this->transferService->read($path),
                $path,
                $onConflict === 'update',
                $target === null ? null : NodeAggregateId::fromString($target),
                $dryRun,
            );
        } catch (ImportException $exception) {
            $problems = $exception->problems;
        }
        if ($problems !== []) {
            foreach ($problems as $problem) {
                $this->outputLine('<error>%s</error>', [$problem]);
            }
            $this->outputLine('Nothing was imported.');
            $this->quit(1);
        }

        $this->outputWarnings($report->warnings);
        if ($dryRun) {
            $this->outputLine('The import is possible, nothing was written.');
            return;
        }
        $this->outputLine('Created %d, updated %d, unchanged %d nodes in the workspace "%s"', [$report->created, $report->updated, $report->unchanged, $workspaceName->value]);
        if (!$workspaceName->isLive()) {
            $this->outputLine('Check the workspace in the backend, then publish it, or run: ./flow workspace:publish %s', [$workspaceName->value]);
        }
    }

    private function contentRepository(string $identifier): ContentRepository
    {
        return $this->contentRepositoryRegistry->get(ContentRepositoryId::fromString($identifier));
    }

    /**
     * @param list<string> $warnings
     */
    private function outputWarnings(array $warnings): void
    {
        foreach ($warnings as $warning) {
            $this->outputLine('<comment>Warning:</comment> %s', [$warning]);
        }
    }
}
