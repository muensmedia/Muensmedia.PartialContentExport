<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Import;

use Muensmedia\PartialContentExport\Domain\Document;
use Muensmedia\PartialContentExport\Domain\Node;
use Muensmedia\PartialContentExport\Domain\Variant;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeCreation\Dto\NodeAggregateIdsByNodePaths;
use Neos\ContentRepository\Core\Feature\NodeModification\Command\SetNodeProperties;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\SerializedPropertyValue;
use Neos\ContentRepository\Core\Feature\NodeMove\Command\MoveNodeAggregate;
use Neos\ContentRepository\Core\Feature\NodeMove\Dto\RelationDistributionStrategy;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Command\SetNodeReferences;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Dto\NodeReferencesForName;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Dto\NodeReferencesToWrite;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Dto\NodeReferenceToWrite;
use Neos\ContentRepository\Core\Feature\NodeVariation\Command\CreateNodeVariant;
use Neos\ContentRepository\Core\Feature\RootNodeCreation\Command\CreateRootNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Command\TagSubtree;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Command\UntagSubtree;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Dto\SubtreeTag;
use Neos\ContentRepository\Core\NodeType\NodeType;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentGraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentSubgraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindChildNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindReferencesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node as GraphNode;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeVariantSelectionStrategy;
use Neos\ContentRepository\Core\SharedModel\Node\ReferenceName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Annotations as Flow;

/**
 * Recreates the nodes of a document with content repository commands, keeping their ids
 *
 * Everything is checked before the first write. The commands still run one by one, so import into a workspace of its
 * own, which can be discarded.
 */
#[Flow\Scope('singleton')]
class Importer
{
    #[Flow\Inject]
    protected ContentRepositoryRegistry $contentRepositoryRegistry;

    private ContentRepository $contentRepository;

    private PropertyConverterAccess $converter;

    private WorkspaceName $workspaceName;

    private ImportReport $report;

    /** @var array<string,true> ids of nodes this import created */
    private array $createdIds = [];

    /** @var array<string,true> ids of nodes this import changed */
    private array $changedIds = [];

    /** @var array<string,string> parent id of each top level node */
    private array $parentIds = [];

    /**
     * Checks whether the document can be imported, and returns the parent of each top level node
     *
     * @param bool $update whether nodes which exist already are updated
     * @param NodeAggregateId|null $targetParentId parent for the top level nodes which are not children of a root node
     * @return array<string,string> parent ids indexed by node id, empty for a root node which does not exist yet
     * @throws ImportException
     */
    public function check(ContentRepository $contentRepository, WorkspaceName $workspaceName, Document $document, bool $update = false, ?NodeAggregateId $targetParentId = null): array
    {
        $contentGraph = $contentRepository->getContentGraph($workspaceName);
        $nodeTypeManager = $contentRepository->getNodeTypeManager();
        $dimensionSpacePoints = $contentRepository->getVariationGraph()->getDimensionSpacePoints();
        $problems = [];
        $existing = [];

        foreach ($document->allNodes() as $node) {
            $nodeType = $nodeTypeManager->getNodeType($node->nodeType);
            if ($nodeType === null || $nodeType->isAbstract()) {
                $problems[sprintf('Node type "%s" is not available', $node->nodeType)] = true;
            }
            foreach ($node->variants as $variant) {
                $point = DimensionSpacePoint::fromArray($variant->origin);
                if (!$dimensionSpacePoints->contains($point)) {
                    $problems[sprintf('The dimensions %s are not configured here', $point->toJson())] = true;
                }
            }
            $aggregate = $contentGraph->findNodeAggregateById(NodeAggregateId::fromString($node->id));
            if ($aggregate !== null) {
                if ($aggregate->nodeTypeName->value !== $node->nodeType) {
                    $problems[sprintf('Node "%s" exists here with the type "%s" instead of "%s"', $node->id, $aggregate->nodeTypeName->value, $node->nodeType)] = true;
                }
                $existing[] = $node->id;
            }
        }
        if (!$update && $existing !== []) {
            $problems[sprintf('%d nodes exist already, for example "%s". Use --on-conflict update to update them', count($existing), $existing[0])] = true;
        }

        $parentIds = [];
        foreach ($document->nodes as $node) {
            if (in_array($node->id, $existing, true)) {
                continue;
            }
            if ($node->parentRootType !== null) {
                $rootType = NodeTypeName::fromString($node->parentRootType);
                if (!$nodeTypeManager->hasNodeType($rootType)) {
                    $problems[sprintf('Node type "%s" is not available', $node->parentRootType)] = true;
                    continue;
                }
                $root = $contentGraph->findRootNodeAggregateByType($rootType);
                $parentIds[$node->id] = $root?->nodeAggregateId->value ?? '';
                // below a root node, packages may look nodes up by name
                if ($root !== null && $node->name !== null) {
                    foreach ($contentGraph->findChildNodeAggregates($root->nodeAggregateId) as $sibling) {
                        if ($sibling->nodeName?->value === $node->name && $sibling->nodeAggregateId->value !== $node->id) {
                            $problems[sprintf('"%s" exists already below "%s" with another id', $node->name, $node->parentRootType)] = true;
                        }
                    }
                }
                continue;
            }
            $parentId = $targetParentId
                ?? ($node->parentId !== null ? NodeAggregateId::fromString($node->parentId) : null);
            if ($parentId === null || $contentGraph->findNodeAggregateById($parentId) === null) {
                $problems[sprintf('The parent of node "%s" does not exist, name one with --target', $node->id)] = true;
                continue;
            }
            if (!$this->allowsChild($contentRepository, $contentGraph, $parentId, $node->nodeType)) {
                $problems[sprintf('Node type "%s" is not allowed below the parent "%s", name another one with --target', $node->nodeType, $parentId->value)] = true;
                continue;
            }
            $parentIds[$node->id] = $parentId->value;
        }

        if ($problems !== []) {
            throw new ImportException(array_keys($problems));
        }
        return $parentIds;
    }

    /**
     * Whether the constraints of the parent allow the type. Below a tethered node, such as a content collection, they
     * are defined by the node above it. An unknown type is reported separately.
     */
    private function allowsChild(ContentRepository $contentRepository, ContentGraphInterface $contentGraph, NodeAggregateId $parentId, string $type): bool
    {
        $nodeTypeManager = $contentRepository->getNodeTypeManager();
        $nodeType = $nodeTypeManager->getNodeType($type);
        $parent = $contentGraph->findNodeAggregateById($parentId);
        if ($nodeType === null || $parent === null) {
            return true;
        }
        if ($parent->classification->isTethered() && $parent->nodeName !== null) {
            foreach ($contentGraph->findParentNodeAggregates($parentId) as $grandparent) {
                return $nodeTypeManager->isNodeTypeAllowedAsChildToTetheredNode($grandparent->nodeTypeName, $parent->nodeName, $nodeType->name);
            }
        }
        return $nodeTypeManager->getNodeType($parent->nodeTypeName)?->allowsChildNodeType($nodeType) ?? true;
    }

    /**
     * Creates the root nodes the document needs. Root nodes have no content, and the live workspace is the only one
     * where they may be created.
     */
    public function createMissingRootNodes(ContentRepository $contentRepository, Document $document): void
    {
        $contentGraph = $contentRepository->getContentGraph(WorkspaceName::forLive());
        $created = [];
        foreach ($document->nodes as $node) {
            $type = $node->parentRootType;
            if ($type === null || isset($created[$type]) || $contentGraph->findRootNodeAggregateByType(NodeTypeName::fromString($type)) !== null) {
                continue;
            }
            $contentRepository->handle(CreateRootNodeAggregateWithNode::create(WorkspaceName::forLive(), NodeAggregateId::create(), NodeTypeName::fromString($type)));
            $created[$type] = true;
        }
    }

    /**
     * @throws ImportException before anything is written
     */
    public function import(ContentRepository $contentRepository, WorkspaceName $workspaceName, Document $document, bool $update = false, ?NodeAggregateId $targetParentId = null): ImportReport
    {
        $this->parentIds = $this->check($contentRepository, $workspaceName, $document, $update, $targetParentId);
        $this->contentRepository = $contentRepository;
        $this->workspaceName = $workspaceName;
        $this->converter = $this->contentRepositoryRegistry->buildService($contentRepository->id, new PropertyConverterAccess());
        $this->report = new ImportReport();
        $this->createdIds = [];
        $this->changedIds = [];

        foreach ($document->nodes as $node) {
            $parentId = $this->parentIds[$node->id] ?? null;
            if ($parentId === '') {
                $parentId = $this->contentGraph()->findRootNodeAggregateByType(NodeTypeName::fromString((string)$node->parentRootType))?->nodeAggregateId->value
                    ?? throw new ImportException([sprintf('The root node "%s" is missing in the workspace "%s"', $node->parentRootType, $workspaceName->value)]);
            }
            $this->importNode($node, $parentId === null ? null : NodeAggregateId::fromString($parentId), null);
        }
        // once all nodes exist, references and order can be set
        foreach ($document->allNodes() as $node) {
            $this->importReferences($node);
        }
        $this->order($document->nodes);
        foreach ($document->allNodes() as $node) {
            $this->order($node->children);
        }

        foreach ($document->allNodes() as $node) {
            match (true) {
                isset($this->createdIds[$node->id]) => $this->report->created++,
                isset($this->changedIds[$node->id]) => $this->report->updated++,
                default => $this->report->unchanged++,
            };
        }
        $this->report->warnings = array_values(array_unique($this->report->warnings));
        return $this->report;
    }

    private function importNode(Node $node, ?NodeAggregateId $parentId, ?NodeType $parentType): void
    {
        $id = NodeAggregateId::fromString($node->id);
        $nodeType = $this->contentRepository->getNodeTypeManager()->getNodeType($node->nodeType);
        assert($nodeType !== null);
        $variants = $this->sorted($node->variants);
        if ($variants === []) {
            return;
        }
        $exists = $this->contentGraph()->findNodeAggregateById($id) !== null;

        if (!$exists && $this->isTethered($parentType, $node)) {
            $this->report->warnings[] = sprintf('The tethered node "%s" of type "%s" was not created with its parent and was skipped', $node->name, $node->nodeType);
            return;
        }
        if (!$exists) {
            if ($parentId === null) {
                throw new ImportException([sprintf('Node "%s" has no parent', $node->id)]);
            }
            $first = $variants[0];
            $command = CreateNodeAggregateWithNode::create(
                $this->workspaceName,
                $id,
                $nodeType->name,
                OriginDimensionSpacePoint::fromArray($first->origin),
                $parentId,
                initialPropertyValues: $this->values($this->uniqueUriPathSegment($nodeType, $parentId, $first, $node), $node),
            )->withTetheredDescendantNodeAggregateIds(
                NodeAggregateIdsByNodePaths::fromArray($this->tetheredIds($node, $nodeType, ''))
            );
            if ($node->name !== null && !$this->nameIsTaken($parentId, $node->name)) {
                $command = $command->withNodeName(NodeName::fromString($node->name));
            }
            $this->contentRepository->handle($command);
            foreach ($this->createdWith($node, $nodeType) as $createdId) {
                $this->createdIds[$createdId] = true;
            }
        }

        foreach ($variants as $index => $variant) {
            $origin = OriginDimensionSpacePoint::fromArray($variant->origin);
            $aggregate = $this->contentGraph()->findNodeAggregateById($id);
            assert($aggregate !== null);
            if (!$aggregate->occupiesDimensionSpacePoint($origin)) {
                $source = $aggregate->occupiedDimensionSpacePoints->getIterator()->current();
                foreach ($variants as $other) {
                    $point = OriginDimensionSpacePoint::fromArray($other->origin);
                    if ($aggregate->occupiesDimensionSpacePoint($point)) {
                        $source = $point;
                        break;
                    }
                }
                if ($parentId !== null && !$this->contentGraph()->findNodeAggregateById($parentId)?->coversDimensionSpacePoint($origin->toDimensionSpacePoint())) {
                    $this->report->warnings[] = sprintf('Node "%s" was skipped in %s, its parent is missing there', $node->id, $origin->toJson());
                    continue;
                }
                $this->contentRepository->handle(CreateNodeVariant::create($this->workspaceName, $id, $source, $origin));
                $this->changedIds[$node->id] = true;
            }
            // creation has set the values of the first variant already
            $this->importProperties($node, $variant, !$exists && $index === 0);
            $this->importTags($node, $variant);
        }

        foreach ($node->children as $child) {
            $this->importNode($child, $id, $nodeType);
        }
    }

    /**
     * DateTime values are stored with the type DateTimeImmutable
     */
    private static function comparable(mixed $property): mixed
    {
        if (is_array($property) && ($property['type'] ?? null) === 'DateTime') {
            $property['type'] = 'DateTimeImmutable';
        }
        return $property;
    }

    private function importProperties(Node $node, Variant $variant, bool $justCreated): void
    {
        $graphNode = $this->findNode($node->id, $variant->origin);
        if ($graphNode === null) {
            return;
        }
        $current = json_decode(json_encode($graphNode->properties->serialized(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $changed = [];
        foreach ($variant->properties as $name => $value) {
            // keep the suffix a taken URL path segment was given
            if ($justCreated && $name === 'uriPathSegment') {
                continue;
            }
            if (self::comparable($current[$name] ?? null) != self::comparable($value)) {
                $changed[$name] = $value;
            }
        }
        // defaults of a new node stay, values copied from another variant or removed at the source do not
        $unset = $justCreated ? [] : array_keys(array_diff_key($current, $variant->properties));
        $values = $this->values($changed, $node)->values + array_fill_keys($unset, null);
        if ($values === []) {
            return;
        }
        $this->contentRepository->handle(SetNodeProperties::create(
            $this->workspaceName,
            $graphNode->aggregateId,
            $graphNode->originDimensionSpacePoint,
            PropertyValuesToWrite::fromArray($values),
        ));
        $this->changedIds[$node->id] = true;
    }

    /**
     * @param array<string,array{value: mixed, type: string}> $serialized
     */
    private function values(array $serialized, Node $node): PropertyValuesToWrite
    {
        $values = [];
        foreach ($serialized as $name => $value) {
            try {
                $object = $this->converter->propertyConverter?->deserializePropertyValue(SerializedPropertyValue::fromArray($value));
            } catch (\Exception $exception) {
                $this->report->warnings[] = sprintf('Property "%s" of node "%s" was skipped: %s', $name, $node->id, $exception->getMessage());
                continue;
            }
            if ($object !== null) {
                $values[$name] = $object;
            }
        }
        return PropertyValuesToWrite::fromArray($values);
    }

    private function importTags(Node $node, Variant $variant): void
    {
        $graphNode = $this->findNode($node->id, $variant->origin);
        if ($graphNode === null) {
            return;
        }
        $current = $graphNode->tags->withoutInherited()->toStringArray();
        $changes = [
            [TagSubtree::class, array_diff($variant->tags, $current)],
            [UntagSubtree::class, array_diff($current, $variant->tags)],
        ];
        foreach ($changes as [$command, $tags]) {
            foreach ($tags as $tag) {
                $this->contentRepository->handle($command::create(
                    $this->workspaceName,
                    $graphNode->aggregateId,
                    $graphNode->originDimensionSpacePoint->toDimensionSpacePoint(),
                    NodeVariantSelectionStrategy::STRATEGY_ALL_SPECIALIZATIONS,
                    SubtreeTag::fromString($tag),
                ));
                $this->changedIds[$node->id] = true;
            }
        }
    }

    private function importReferences(Node $node): void
    {
        $nodeType = $this->contentRepository->getNodeTypeManager()->getNodeType($node->nodeType);
        foreach ($node->variants as $variant) {
            $graphNode = $this->findNode($node->id, $variant->origin);
            if ($graphNode === null) {
                continue;
            }
            $current = [];
            foreach ($this->subgraph($variant->origin)->findReferences($graphNode->aggregateId, FindReferencesFilter::create()) as $reference) {
                $current[$reference->name->value][] = $reference->node->aggregateId->value;
            }
            $write = [];
            foreach (array_unique([...array_keys($variant->references), ...array_keys($current)]) as $name) {
                if (!$nodeType?->hasReference($name)) {
                    continue;
                }
                $references = [];
                foreach ($variant->references[$name] ?? [] as $reference) {
                    if ($this->contentGraph()->findNodeAggregateById(NodeAggregateId::fromString($reference['target'])) === null) {
                        $this->report->warnings[] = sprintf('Reference "%s" of node "%s": the target "%s" does not exist', $name, $node->id, $reference['target']);
                        continue;
                    }
                    $references[] = $reference;
                }
                if (array_column($references, 'target') !== ($current[$name] ?? [])) {
                    $write[] = $references === []
                        ? NodeReferencesForName::createEmpty(ReferenceName::fromString($name))
                        : NodeReferencesForName::fromReferences(ReferenceName::fromString($name), array_map(
                            fn (array $reference) => NodeReferenceToWrite::fromTargetAndProperties(
                                NodeAggregateId::fromString($reference['target']),
                                $this->values($reference['properties'] ?? [], $node),
                            ),
                            $references,
                        ));
                }
            }
            if ($write === []) {
                continue;
            }
            $this->contentRepository->handle(SetNodeReferences::create(
                $this->workspaceName,
                $graphNode->aggregateId,
                $graphNode->originDimensionSpacePoint,
                NodeReferencesToWrite::fromArray($write),
            ));
            $this->changedIds[$node->id] = true;
        }
    }

    /**
     * Brings siblings into the order of the source, per dimension
     *
     * @param list<Node> $siblings
     */
    private function order(array $siblings): void
    {
        $desired = [];
        $points = [];
        foreach ($siblings as $node) {
            foreach ($node->variants as $variant) {
                $point = DimensionSpacePoint::fromArray($variant->origin);
                $points[$point->hash] = $variant->origin;
                $desired[$point->hash][$node->id] = $variant->position;
            }
        }
        foreach ($desired as $hash => $positions) {
            if (count($positions) < 2) {
                continue;
            }
            asort($positions);
            $ids = array_map(strval(...), array_keys($positions));
            $first = $this->findNode($ids[0], $points[$hash]);
            $parent = $first === null ? null : $this->subgraph($points[$hash])->findParentNode($first->aggregateId);
            if ($parent === null) {
                continue;
            }
            $current = [];
            foreach ($this->subgraph($points[$hash])->findChildNodes($parent->aggregateId, FindChildNodesFilter::create()) as $child) {
                if (isset($positions[$child->aggregateId->value])) {
                    $current[] = $child->aggregateId->value;
                }
            }
            $ids = array_values(array_intersect($ids, $current));
            if ($ids === $current) {
                continue;
            }
            for ($i = count($ids) - 2; $i >= 0; $i--) {
                $this->contentRepository->handle(MoveNodeAggregate::create(
                    $this->workspaceName,
                    DimensionSpacePoint::fromArray($points[$hash]),
                    NodeAggregateId::fromString($ids[$i]),
                    RelationDistributionStrategy::STRATEGY_GATHER_SPECIALIZATIONS,
                    newSucceedingSiblingNodeAggregateId: NodeAggregateId::fromString($ids[$i + 1]),
                ));
            }
            foreach ($ids as $id) {
                $this->changedIds[$id] = true;
            }
        }
    }

    /**
     * General dimensions first, so that specializations can be created from them
     *
     * @param list<Variant> $variants
     * @return list<Variant>
     */
    private function sorted(array $variants): array
    {
        $rank = [];
        foreach ($this->contentRepository->getVariationGraph()->getDimensionSpacePoints() as $point) {
            $rank[$point->hash] = count($rank);
        }
        usort($variants, static fn (Variant $a, Variant $b) => $rank[DimensionSpacePoint::fromArray($a->origin)->hash] <=> $rank[DimensionSpacePoint::fromArray($b->origin)->hash]);
        return $variants;
    }

    private function isTethered(?NodeType $parentType, Node $node): bool
    {
        if ($parentType === null || $node->name === null) {
            return false;
        }
        foreach ($parentType->tetheredNodeTypeDefinitions as $definition) {
            if ($definition->name->value === $node->name) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array<string,string> ids of the tethered descendants, indexed by node path
     */
    private function tetheredIds(Node $node, NodeType $nodeType, string $path): array
    {
        $ids = [];
        foreach ($node->children as $child) {
            $childType = $this->contentRepository->getNodeTypeManager()->getNodeType($child->nodeType);
            if ($childType !== null && $this->isTethered($nodeType, $child)) {
                $childPath = ltrim($path . '/' . $child->name, '/');
                $ids[$childPath] = $child->id;
                $ids += $this->tetheredIds($child, $childType, $childPath);
            }
        }
        return $ids;
    }

    /**
     * @return list<string> the node and the tethered descendants which were created with it
     */
    private function createdWith(Node $node, NodeType $nodeType): array
    {
        return [$node->id, ...array_values($this->tetheredIds($node, $nodeType, ''))];
    }

    private function nameIsTaken(NodeAggregateId $parentId, string $name): bool
    {
        foreach ($this->contentGraph()->findChildNodeAggregates($parentId) as $child) {
            if ($child->nodeName?->value === $name) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array<string,array{value: mixed, type: string}>
     */
    private function uniqueUriPathSegment(NodeType $nodeType, NodeAggregateId $parentId, Variant $variant, Node $node): array
    {
        $properties = $variant->properties;
        $segment = $properties['uriPathSegment']['value'] ?? null;
        if (!is_string($segment) || !$nodeType->isOfType('Neos.Neos:Document')) {
            return $properties;
        }
        $taken = [];
        foreach ($this->subgraph($variant->origin)->findChildNodes($parentId, FindChildNodesFilter::create()) as $sibling) {
            $taken[$sibling->getProperty('uriPathSegment')] = true;
        }
        $unique = $segment;
        for ($i = 1; isset($taken[$unique]); $i++) {
            $unique = $segment . '-' . $i;
        }
        if ($unique !== $segment) {
            $this->report->warnings[] = sprintf('The URL path segment "%s" of node "%s" was taken, it is now "%s"', $segment, $node->id, $unique);
            $properties['uriPathSegment']['value'] = $unique;
        }
        return $properties;
    }

    private function contentGraph(): ContentGraphInterface
    {
        return $this->contentRepository->getContentGraph($this->workspaceName);
    }

    /**
     * @param array<string,string> $coordinates
     */
    private function subgraph(array $coordinates): ContentSubgraphInterface
    {
        return $this->contentGraph()->getSubgraph(DimensionSpacePoint::fromArray($coordinates), VisibilityConstraints::createEmpty());
    }

    /**
     * @param array<string,string> $coordinates
     */
    private function findNode(string $id, array $coordinates): ?GraphNode
    {
        $node = $this->subgraph($coordinates)->findNodeById(NodeAggregateId::fromString($id));
        return $node?->originDimensionSpacePoint->hash === DimensionSpacePoint::fromArray($coordinates)->hash ? $node : null;
    }
}
