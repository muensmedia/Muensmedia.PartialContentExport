<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Backend;

use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentSubgraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindAncestorNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindChildNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindDescendantNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\PropertyValue\Criteria\PropertyValueContains;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\PropertyName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\NodeLabel\NodeLabelGeneratorInterface;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;
use Neos\Neos\Domain\SubtreeTagging\NeosVisibilityConstraints;

/**
 * The pages to choose from. A site can have any number of them, so only as many are read as are listed.
 */
#[Flow\Scope('singleton')]
class Pages
{
    private const int LIMIT = 50;

    private const string INDENT = "\u{00A0}\u{00A0}\u{00A0}";

    #[Flow\Inject]
    protected NodeLabelGeneratorInterface $nodeLabelGenerator;

    /**
     * The first pages in the order of the tree, or those whose title contains the text
     *
     * @return array{pages: array<string,string>, hasMore: bool} labels by node aggregate id
     */
    public function find(ContentRepository $contentRepository, WorkspaceName $workspaceName, string $title = ''): array
    {
        $subgraphs = $this->subgraphs($contentRepository, $workspaceName);
        $pages = [];
        if ($title === '') {
            $walk = function (?NodeAggregateId $parent, int $level) use (&$walk, &$pages, $subgraphs): void {
                foreach ($this->childPages($subgraphs, $parent) as $id => $page) {
                    if (count($pages) > self::LIMIT) {
                        return;
                    }
                    $pages[$id] = str_repeat(self::INDENT, $level) . $this->label($page);
                    $walk($page->aggregateId, $level + 1);
                }
            };
            $walk(null, 0);
        } else {
            $filter = FindDescendantNodesFilter::create(
                nodeTypes: NodeTypeNameFactory::NAME_DOCUMENT,
                // the content repository takes the text for a pattern, in which these would stand for others
                propertyValue: PropertyValueContains::create(PropertyName::fromString('title'), addcslashes($title, '\\%_'), false),
                pagination: ['limit' => self::LIMIT + 1],
            );
            foreach ($subgraphs as $subgraph) {
                $sitesRoot = $subgraph->findRootNodeByType(NodeTypeNameFactory::forSites());
                foreach ($sitesRoot === null ? [] : $subgraph->findDescendantNodes($sitesRoot->aggregateId, $filter) as $page) {
                    $pages[$page->aggregateId->value] ??= $this->labelWithPath($subgraph, $page);
                }
            }
        }
        return ['pages' => array_slice($pages, 0, self::LIMIT, true), 'hasMore' => count($pages) > self::LIMIT];
    }

    /**
     * @return array{id: string, label: string}|null
     */
    public function get(ContentRepository $contentRepository, WorkspaceName $workspaceName, string $id): ?array
    {
        $aggregateId = NodeAggregateId::tryFromString($id);
        foreach ($aggregateId === null ? [] : $this->subgraphs($contentRepository, $workspaceName) as $subgraph) {
            $page = $subgraph->findNodeById($aggregateId);
            if ($page !== null) {
                return ['id' => $id, 'label' => $this->labelWithPath($subgraph, $page)];
            }
        }
        return null;
    }

    /**
     * @return list<ContentSubgraphInterface> one for each language
     */
    private function subgraphs(ContentRepository $contentRepository, WorkspaceName $workspaceName): array
    {
        $contentGraph = $contentRepository->getContentGraph($workspaceName);
        $subgraphs = [];
        foreach ($contentRepository->getVariationGraph()->getDimensionSpacePoints() as $point) {
            $subgraphs[] = $contentGraph->getSubgraph($point, NeosVisibilityConstraints::excludeRemoved());
        }
        return $subgraphs;
    }

    /**
     * @param list<ContentSubgraphInterface> $subgraphs
     * @param NodeAggregateId|null $parent NULL for the sites
     * @return array<string,Node> by id, the first language wins
     */
    private function childPages(array $subgraphs, ?NodeAggregateId $parent): array
    {
        $filter = FindChildNodesFilter::create(nodeTypes: NodeTypeNameFactory::NAME_DOCUMENT, pagination: ['limit' => self::LIMIT + 1]);
        $pages = [];
        foreach ($subgraphs as $subgraph) {
            $parentId = $parent ?? $subgraph->findRootNodeByType(NodeTypeNameFactory::forSites())?->aggregateId;
            foreach ($parentId === null ? [] : $subgraph->findChildNodes($parentId, $filter) as $page) {
                $pages[$page->aggregateId->value] ??= $page;
            }
        }
        return $pages;
    }

    private function label(Node $node): string
    {
        return trim(html_entity_decode(strip_tags($this->nodeLabelGenerator->getLabel($node)), ENT_QUOTES | ENT_HTML5));
    }

    /**
     * The title comes first, so that it stays visible when the label is cut off
     */
    private function labelWithPath(ContentSubgraphInterface $subgraph, Node $page): string
    {
        $path = [];
        $ancestors = $subgraph->findAncestorNodes($page->aggregateId, FindAncestorNodesFilter::create(nodeTypes: NodeTypeNameFactory::NAME_DOCUMENT));
        foreach ($ancestors->reverse() as $ancestor) {
            $path[] = $this->label($ancestor);
        }
        return $path === [] ? $this->label($page) : $this->label($page) . ' · ' . implode(' › ', $path);
    }
}
