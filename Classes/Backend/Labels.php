<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Backend;

use Muensmedia\PartialContentExport\Domain\Node;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\Dimension\ContentDimensionId;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\I18n\EelHelper\TranslationHelper;

/**
 * Names for the nodes of a document, which may not exist here
 */
#[Flow\Scope('singleton')]
class Labels
{
    private const int LENGTH = 60;

    /**
     * The title, else the text which is edited in the page, else the node name. Empty if there is none of them.
     * Other strings are mostly settings, such as the size of a text.
     */
    public function node(ContentRepository $contentRepository, Node $node): string
    {
        $nodeType = $contentRepository->getNodeTypeManager()->getNodeType(NodeTypeName::fromString($node->nodeType));
        $properties = $node->variants[0]->properties ?? [];
        $names = ['title', ...array_filter(
            array_map(strval(...), array_keys($properties)),
            static fn (string $name) => (bool)$nodeType?->getConfiguration('properties.' . $name . '.ui.inlineEditable')
        )];
        foreach ($names as $name) {
            $value = $properties[$name]['value'] ?? null;
            if (!is_string($value)) {
                continue;
            }
            $text = trim(html_entity_decode(strip_tags(str_replace('<', ' <', $value)), ENT_QUOTES | ENT_HTML5));
            if ($text !== '') {
                return mb_strimwidth((string)preg_replace('/\s+/u', ' ', $text), 0, self::LENGTH, '…');
            }
        }
        return $node->name ?? '';
    }

    public function nodeType(ContentRepository $contentRepository, string $name): string
    {
        $label = $contentRepository->getNodeTypeManager()->getNodeType(NodeTypeName::fromString($name))?->getLabel();
        // labels are plain text or a "Package:Source:id" shorthand
        return $label === null || $label === '' ? $name : (string)((new TranslationHelper())->translate($label) ?: $label);
    }

    /**
     * @param array<string,string> $coordinates
     */
    public function language(ContentRepository $contentRepository, array $coordinates): string
    {
        $labels = [];
        foreach ($coordinates as $dimensionId => $value) {
            $label = $contentRepository->getContentDimensionSource()
                ->getDimension(new ContentDimensionId($dimensionId))
                ?->getValue($value)
                ?->configuration['label'] ?? $value;
            $labels[] = (string)((new TranslationHelper())->translate($label) ?: $label);
        }
        return implode(', ', $labels);
    }
}
