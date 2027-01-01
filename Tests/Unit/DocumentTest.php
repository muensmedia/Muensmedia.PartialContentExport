<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Tests\Unit;

use Muensmedia\PartialContentExport\Domain\Document;
use Muensmedia\PartialContentExport\Domain\Node;
use Muensmedia\PartialContentExport\Domain\Variant;
use Neos\Flow\Tests\UnitTestCase;

class DocumentTest extends UnitTestCase
{
    public function testFindsAssetsInPropertiesAndTexts(): void
    {
        $image = ['__identifier' => 'image', '__flow_object_type' => 'Neos\Media\Domain\Model\Image'];
        $child = new Node('child', 'Test:Text');
        $child->variants = [new Variant([], ['text' => ['value' => '<a href="asset://linked-1">x</a>', 'type' => 'string']])];
        $node = new Node('node', 'Test:Text');
        $node->variants = [new Variant([], ['images' => ['value' => [$image, $image], 'type' => 'array']])];
        $node->children = [$child];

        self::assertSame(['image', 'linked-1'], (new Document([$node]))->assetIds());
    }
}
