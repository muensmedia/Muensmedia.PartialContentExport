<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Tests\Functional;

use GuzzleHttp\Psr7\ServerRequest;
use Muensmedia\PartialContentExport\Tests\Functional\Fixtures\AuthProviderFactory;
use Muensmedia\PartialContentExport\Tests\Functional\Fixtures\NodeTypeManagerFactory;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\Feature\RootNodeCreation\Command\CreateRootNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\WorkspaceCreation\Command\CreateRootWorkspace;
use Neos\ContentRepository\Core\Service\ContentRepositoryMaintainerFactory;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\ContentStreamId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Configuration\ConfigurationManager;
use Neos\Flow\Mvc\ActionRequest;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Flow\Tests\FunctionalTestCase;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;
use Neos\Utility\ObjectAccess;

/**
 * A content repository of its own in the testing database, with the languages "en" and "de"
 */
abstract class ContentRepositoryTestCase extends FunctionalTestCase
{
    protected const string LANGUAGE_EN = 'en';
    protected const string LANGUAGE_DE = 'de';

    protected ContentRepository $contentRepository;

    /** @var array<string,mixed> */
    private array $originalSettings;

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
        $id = ContentRepositoryId::fromString('pce_test');
        $registry->injectSettings($this->settings($id));
        $registry->resetFactoryInstance($id);

        $maintainer = $registry->buildService($id, new ContentRepositoryMaintainerFactory());
        $error = $maintainer->setUp() ?? $maintainer->prune();
        self::assertNull($error, $error?->getMessage() ?? '');
        $this->contentRepository = $registry->get($id);
        $this->createRoots();
    }

    protected function tearDown(): void
    {
        $registry = $this->objectManager->get(ContentRepositoryRegistry::class);
        $registry->injectSettings($this->originalSettings);
        $registry->resetFactoryInstance($this->contentRepository->id);
        $this->tearDownWithoutDroppingTheDatabase();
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

    /**
     * @return array<string,mixed>
     */
    private function settings(ContentRepositoryId $id): array
    {
        $settings = $this->originalSettings;
        $repository = $settings['presets']['default'];
        // nothing of the installation takes part, so the tests run the same everywhere
        $repository['projections'] = [];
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

    private function createRoots(): void
    {
        $live = WorkspaceName::forLive();
        $this->contentRepository->handle(CreateRootWorkspace::create($live, ContentStreamId::create()));
        $this->contentRepository->handle(CreateRootNodeAggregateWithNode::create($live, NodeAggregateId::fromString('sites'), NodeTypeNameFactory::forSites()));
    }

    /**
     * Empties the repository, as if it were another installation
     */
    protected function reset(): void
    {
        $maintainer = $this->objectManager->get(ContentRepositoryRegistry::class)->buildService($this->contentRepository->id, new ContentRepositoryMaintainerFactory());
        self::assertNull($maintainer->prune());
        $this->createRoots();
    }
}
