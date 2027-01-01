<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Tests\Functional\Fixtures;

use Neos\ContentRepository\Core\NodeType\NodeTypeManager;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepositoryRegistry\Factory\NodeTypeManager\NodeTypeManagerFactoryInterface;

/**
 * The node types of the test repository, independent of those of the installation
 */
class NodeTypeManagerFactory implements NodeTypeManagerFactoryInterface
{
    public function build(ContentRepositoryId $contentRepositoryId, array $options): NodeTypeManager
    {
        return NodeTypeManager::createFromArrayConfiguration([
            'Neos.ContentRepository:Root' => [],
            'Neos.Neos:Sites' => ['superTypes' => ['Neos.ContentRepository:Root' => true]],
            'Neos.Neos:Document' => [
                'properties' => [
                    'title' => ['type' => 'string'],
                    'uriPathSegment' => ['type' => 'string'],
                    'hiddenInMenu' => ['type' => 'boolean'],
                ],
                'references' => ['tags' => []],
            ],
            'Neos.Neos:Site' => ['superTypes' => ['Neos.Neos:Document' => true]],
            'Test:Collection' => [],
            'Test:Page' => [
                'superTypes' => ['Neos.Neos:Document' => true],
                'childNodes' => ['main' => ['type' => 'Test:Collection']],
            ],
            'Test:Text' => [
                'properties' => [
                    'text' => ['type' => 'string'],
                    'count' => ['type' => 'integer'],
                    'date' => ['type' => 'DateTimeImmutable'],
                    'options' => ['type' => 'array'],
                ],
            ],
            'Test.Glossary:Root' => ['superTypes' => ['Neos.ContentRepository:Root' => true]],
            'Test.Glossary:Glossary' => ['properties' => ['title' => ['type' => 'string']]],
            'Test.Glossary:Term' => ['properties' => ['title' => ['type' => 'string']]],
        ]);
    }
}
