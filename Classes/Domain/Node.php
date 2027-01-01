<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Domain;

use Neos\Flow\Annotations as Flow;

/**
 * A node aggregate with its variants and descendants
 */
#[Flow\Proxy(false)]
final class Node
{
    /** @var list<Variant> */
    public array $variants = [];

    /** @var list<Node> */
    public array $children = [];

    public function __construct(
        public readonly string $id,
        public readonly string $nodeType,
        public readonly ?string $name = null,
        // where a top level node hangs, descendants leave these empty
        public ?string $parentId = null,
        // set for children of a root node, whose ids differ between installations
        public ?string $parentRootType = null,
    ) {
    }

    /**
     * @return iterable<Node> this node and all its descendants, parents first
     */
    public function all(): iterable
    {
        yield $this;
        foreach ($this->children as $child) {
            yield from $child->all();
        }
    }

    public function toArray(): array
    {
        return array_filter([
            'id' => $this->id,
            'type' => $this->nodeType,
            'name' => $this->name,
            'parentId' => $this->parentId,
            'parentRootType' => $this->parentRootType,
            'variants' => array_map(get_object_vars(...), $this->variants),
            'children' => array_map(static fn (self $child) => $child->toArray(), $this->children),
        ], static fn (mixed $value) => $value !== null && $value !== []);
    }

    public static function fromArray(array $data): self
    {
        $node = new self($data['id'], $data['type'], $data['name'] ?? null, $data['parentId'] ?? null, $data['parentRootType'] ?? null);
        $node->variants = array_map(Variant::fromArray(...), $data['variants'] ?? []);
        $node->children = array_map(self::fromArray(...), $data['children'] ?? []);
        return $node;
    }
}
