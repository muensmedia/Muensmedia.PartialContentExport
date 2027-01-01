<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Export;

use Muensmedia\PartialContentExport\Domain\Document;
use Muensmedia\PartialContentExport\Domain\Node;
use Muensmedia\PartialContentExport\Domain\Variant;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentSubgraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindReferencesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindSubtreeFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Subtree;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\SubtreeTagging\NeosVisibilityConstraints;

/**
 * Reads subtrees with all their language variants. Hidden nodes are included, deleted ones are not.
 */
#[Flow\Scope('singleton')]
class ContentGraphReader
{
    /**
     * @param list<NodeAggregateId> $rootIds
     */
    public function read(ContentRepository $contentRepository, WorkspaceName $workspaceName, array $rootIds): Document
    {
        $contentGraph = $contentRepository->getContentGraph($workspaceName);
        $nodes = [];
        foreach ($rootIds as $rootId) {
            $top = null;
            $known = [];
            foreach ($contentRepository->getVariationGraph()->getDimensionSpacePoints() as $dimensionSpacePoint) {
                $subgraph = $contentGraph->getSubgraph($dimensionSpacePoint, NeosVisibilityConstraints::excludeRemoved());
                $subtree = $subgraph->findSubtree($rootId, FindSubtreeFilter::create());
                if ($subtree === null) {
                    continue;
                }
                $this->visit($subgraph, $subtree, $dimensionSpacePoint->hash, 0, null, $top, $known);
            }
            if ($top === null) {
                throw new \InvalidArgumentException(sprintf('Node "%s" does not exist in workspace "%s"', $rootId->value, $workspaceName->value), 1798800002);
            }
            $this->describeParent($contentGraph->findParentNodeAggregates($rootId), $top);
            $nodes[] = $top;
        }
        return new Document($nodes);
    }

    /**
     * @param array<string,Node> $known
     */
    private function visit(ContentSubgraphInterface $subgraph, Subtree $subtree, string $dimensionHash, int $position, ?Node $parent, ?Node &$top, array &$known): void
    {
        $node = $subtree->node;
        $id = $node->aggregateId->value;
        if (!isset($known[$id])) {
            $known[$id] = new Node($id, $node->nodeTypeName->value, $node->name?->value);
            if ($parent === null) {
                $top = $known[$id];
            } else {
                $parent->children[] = $known[$id];
            }
        }
        // in other dimension space points the node only shines through
        if ($node->originDimensionSpacePoint->hash === $dimensionHash) {
            $references = [];
            foreach ($subgraph->findReferences($node->aggregateId, FindReferencesFilter::create()) as $reference) {
                $references[$reference->name->value][] = array_filter([
                    'target' => $reference->node->aggregateId->value,
                    'properties' => $reference->properties === null ? [] : self::toArray($reference->properties->serialized()),
                ]);
            }
            $known[$id]->variants[] = new Variant(
                $node->originDimensionSpacePoint->coordinates,
                self::toArray($node->properties->serialized()),
                $references,
                $node->tags->withoutInherited()->toStringArray(),
                $position,
            );
        }
        $childPosition = 0;
        foreach ($subtree->children as $child) {
            $this->visit($subgraph, $child, $dimensionHash, $childPosition++, $known[$id], $top, $known);
        }
    }

    private function describeParent(iterable $parents, Node $top): void
    {
        foreach ($parents as $parent) {
            if ($parent->classification->isRoot()) {
                $top->parentRootType = $parent->nodeTypeName->value;
            } else {
                $top->parentId = $parent->nodeAggregateId->value;
            }
            return;
        }
    }

    private static function toArray(\JsonSerializable $value): array
    {
        return json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }
}
