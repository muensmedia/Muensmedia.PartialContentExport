<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Domain;

use Neos\Flow\Annotations as Flow;

/**
 * A node in one origin dimension space point
 */
#[Flow\Proxy(false)]
final readonly class Variant
{
    /**
     * @param array<string,string> $origin coordinates of the origin dimension space point
     * @param array<string,array{value: mixed, type: string}> $properties serialized property values
     * @param array<string,list<array{target: string, properties?: array<string,mixed>}>> $references indexed by name
     * @param list<string> $tags explicit subtree tags, such as "disabled"
     * @param int $position among the siblings in this dimension
     */
    public function __construct(
        public array $origin,
        public array $properties = [],
        public array $references = [],
        public array $tags = [],
        public int $position = 0,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self($data['origin'], $data['properties'] ?? [], $data['references'] ?? [], $data['tags'] ?? [], $data['position'] ?? 0);
    }
}
