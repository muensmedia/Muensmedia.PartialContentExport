<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Domain;

use Neos\Flow\Annotations as Flow;

/**
 * The content of one transfer, independent of where it was read from. Assets live next to it as files.
 */
#[Flow\Proxy(false)]
final readonly class Document
{
    public const int FORMAT = 1;

    /**
     * @param list<Node> $nodes the top level nodes
     */
    public function __construct(
        public array $nodes,
    ) {
    }

    /**
     * @return iterable<Node> all nodes, parents first
     */
    public function allNodes(): iterable
    {
        foreach ($this->nodes as $node) {
            yield from $node->all();
        }
    }

    public function toJson(): string
    {
        return json_encode([
            'format' => self::FORMAT,
            'nodes' => array_map(static fn (Node $node) => $node->toArray(), $this->nodes),
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (($data['format'] ?? null) !== self::FORMAT) {
            throw new \InvalidArgumentException(sprintf('Unknown format "%s", expected %d', $data['format'] ?? '', self::FORMAT), 1798800001);
        }
        return new self(array_map(Node::fromArray(...), $data['nodes']));
    }

    /**
     * Ids of the assets used by properties or linked in texts
     *
     * @return list<string>
     */
    public function assetIds(): array
    {
        $ids = [];
        $collect = static function (mixed $value) use (&$collect, &$ids): void {
            if (is_array($value)) {
                if (isset($value['__identifier'], $value['__flow_object_type'])) {
                    $ids[$value['__identifier']] = true;
                    return;
                }
                array_walk($value, $collect);
            } elseif (is_string($value) && preg_match_all('#asset://([a-zA-Z0-9\-]+)#', $value, $matches)) {
                foreach ($matches[1] as $id) {
                    $ids[$id] = true;
                }
            }
        };
        foreach ($this->allNodes() as $node) {
            foreach ($node->variants as $variant) {
                $collect($variant->properties);
                $collect($variant->references);
            }
        }
        return array_map(strval(...), array_keys($ids));
    }
}
