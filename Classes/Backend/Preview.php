<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Backend;

use Muensmedia\PartialContentExport\Domain\Document;
use Muensmedia\PartialContentExport\Domain\Node;
use Muensmedia\PartialContentExport\Domain\Variant;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindReferencesFilter;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Media\Domain\Model\Asset;
use Neos\Media\Domain\Model\AssetVariantInterface;
use Neos\Media\Domain\Repository\AssetRepository;
use Neos\Neos\Domain\SubtreeTagging\NeosVisibilityConstraints;
use Neos\Utility\Files;

/**
 * What a document holds, and what importing it would do to the content which is here
 */
#[Flow\Scope('singleton')]
class Preview
{
    /** rows of the tree, more would make the page slow */
    private const int LIMIT = 500;

    #[Flow\Inject]
    protected Labels $labels;

    #[Flow\Inject]
    protected AssetRepository $assetRepository;

    /**
     * @param WorkspaceName|null $compareWith marks each node as new, changed, unchanged or of another type
     * @return array{rows: list<array<string,mixed>>, isTruncated: bool, documents: int, contents: int,
     *               languages: list<string>, states: array<string,int>}
     */
    public function tree(ContentRepository $contentRepository, Document $document, ?WorkspaceName $compareWith = null): array
    {
        $rows = [];
        $languages = [];
        $states = ['new' => 0, 'changed' => 0, 'unchanged' => 0, 'conflict' => 0];
        $documents = $contents = 0;
        $walk = function (Node $node, int $depth) use (&$walk, &$rows, &$languages, &$states, &$documents, &$contents, $contentRepository, $compareWith): void {
            $isDocument = (bool)$contentRepository->getNodeTypeManager()->getNodeType($node->nodeType)?->isOfType('Neos.Neos:Document');
            $isDocument ? $documents++ : $contents++;
            $nodeLanguages = [];
            $isHidden = false;
            foreach ($node->variants as $variant) {
                $language = $this->labels->language($contentRepository, $variant->origin);
                $nodeLanguages[] = $language;
                $languages[$language] = true;
                $isHidden = $isHidden || in_array('disabled', $variant->tags, true);
            }
            [$state, $changes] = $compareWith === null ? [null, []] : $this->compare($contentRepository, $compareWith, $node);
            if ($state !== null) {
                $states[$state]++;
            }
            if (count($rows) < self::LIMIT) {
                $rows[] = [
                    'depth' => $depth,
                    'label' => $this->labels->node($contentRepository, $node),
                    'type' => $this->labels->nodeType($contentRepository, $node->nodeType),
                    'isDocument' => $isDocument,
                    'isHidden' => $isHidden,
                    'languages' => array_values(array_filter($nodeLanguages)),
                    'state' => $state,
                    'changes' => $changes,
                ];
            }
            foreach ($node->children as $child) {
                $walk($child, $depth + 1);
            }
        };
        foreach ($document->nodes as $node) {
            $walk($node, 0);
        }
        return [
            'rows' => $rows,
            'isTruncated' => $documents + $contents > self::LIMIT,
            'documents' => $documents,
            'contents' => $contents,
            'languages' => array_values(array_filter(array_keys($languages))),
            'states' => $states,
        ];
    }

    /**
     * References which lead out of the document, such as a link to another page. The target of an import needs them.
     */
    public function outsideReferences(Document $document): int
    {
        $inside = [];
        foreach ($document->allNodes() as $node) {
            $inside[$node->id] = true;
        }
        $outside = [];
        foreach ($document->allNodes() as $node) {
            foreach ($node->variants as $variant) {
                foreach ($variant->references as $references) {
                    foreach ($references as $reference) {
                        if (!isset($inside[$reference['target']])) {
                            $outside[$reference['target']] = true;
                        }
                    }
                }
            }
        }
        return count($outside);
    }

    /**
     * The assets of the document, as far as they are here. An image and its crops count once.
     *
     * @return array{count: int, bytes: int, size: string, missing: int}
     */
    public function assets(Document $document): array
    {
        $assets = [];
        $missing = 0;
        foreach ($document->assetIds() as $id) {
            $asset = $this->assetRepository->findByIdentifier($id);
            if ($asset instanceof AssetVariantInterface) {
                $asset = $asset->getOriginalAsset();
            }
            if ($asset instanceof Asset) {
                $assets[$asset->getIdentifier()] = (int)$asset->getResource()?->getFileSize();
            } else {
                $missing++;
            }
        }
        $bytes = array_sum($assets);
        return ['count' => count($assets), 'bytes' => $bytes, 'size' => Files::bytesToSizeString($bytes), 'missing' => $missing];
    }

    /**
     * Compares properties, references and visibility the way the importer does, not the order of nodes
     *
     * @return array{string, list<string>} the state and the names of what differs
     */
    private function compare(ContentRepository $contentRepository, WorkspaceName $workspaceName, Node $node): array
    {
        $contentGraph = $contentRepository->getContentGraph($workspaceName);
        $aggregate = $contentGraph->findNodeAggregateById(NodeAggregateId::fromString($node->id));
        if ($aggregate === null) {
            return ['new', []];
        }
        if ($aggregate->nodeTypeName->value !== $node->nodeType) {
            return ['conflict', []];
        }
        $changes = [];
        foreach ($node->variants as $variant) {
            $point = OriginDimensionSpacePoint::fromArray($variant->origin);
            $subgraph = $contentGraph->getSubgraph(DimensionSpacePoint::fromArray($variant->origin), NeosVisibilityConstraints::excludeRemoved());
            $current = $aggregate->occupiesDimensionSpacePoint($point) ? $subgraph->findNodeById($aggregate->nodeAggregateId) : null;
            if ($current === null) {
                $changes[$this->labels->language($contentRepository, $variant->origin)] = true;
                continue;
            }
            $references = [];
            foreach ($subgraph->findReferences($current->aggregateId, FindReferencesFilter::create()) as $reference) {
                $references[$reference->name->value][] = $reference->node->aggregateId->value;
            }
            foreach ($this->differences($variant, self::toArray($current->properties->serialized()), $references, $current->tags->withoutInherited()->toStringArray()) as $name) {
                $changes[$name] = true;
            }
        }
        return [$changes === [] ? 'unchanged' : 'changed', array_map(strval(...), array_keys($changes))];
    }

    /**
     * @param array<string,mixed> $properties
     * @param array<string,list<string>> $references
     * @param list<string> $tags
     * @return list<string>
     */
    private function differences(Variant $variant, array $properties, array $references, array $tags): array
    {
        $names = [];
        foreach (array_keys($variant->properties + $properties) as $name) {
            // DateTime values are stored with the type DateTimeImmutable
            if (str_replace('"DateTimeImmutable"', '"DateTime"', json_encode($variant->properties[$name] ?? null, JSON_THROW_ON_ERROR))
                !== str_replace('"DateTimeImmutable"', '"DateTime"', json_encode($properties[$name] ?? null, JSON_THROW_ON_ERROR))) {
                $names[] = (string)$name;
            }
        }
        foreach (array_keys($variant->references + $references) as $name) {
            if (array_column($variant->references[$name] ?? [], 'target') !== ($references[$name] ?? [])) {
                $names[] = (string)$name;
            }
        }
        return [...$names, ...array_diff($variant->tags, $tags), ...array_diff($tags, $variant->tags)];
    }

    private static function toArray(\JsonSerializable $value): array
    {
        return json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }
}
