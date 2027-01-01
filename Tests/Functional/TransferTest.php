<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Tests\Functional;

use Muensmedia\PartialContentExport\Domain\Document;
use Muensmedia\PartialContentExport\Export\ContentGraphReader;
use Muensmedia\PartialContentExport\Import\ImportException;
use Muensmedia\PartialContentExport\Import\Importer;
use Muensmedia\PartialContentExport\Import\ImportReport;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Command\SetNodeProperties;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\Feature\NodeMove\Command\MoveNodeAggregate;
use Neos\ContentRepository\Core\Feature\NodeMove\Dto\RelationDistributionStrategy;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Command\SetNodeReferences;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Dto\NodeReferencesForName;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Dto\NodeReferencesToWrite;
use Neos\ContentRepository\Core\Feature\NodeVariation\Command\CreateNodeVariant;
use Neos\ContentRepository\Core\Feature\RootNodeCreation\Command\CreateRootNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Command\TagSubtree;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Dto\SubtreeTag;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateIds;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeVariantSelectionStrategy;
use Neos\ContentRepository\Core\SharedModel\Node\ReferenceName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;

class TransferTest extends ContentRepositoryTestCase
{
    public function testRecreatesEverythingElsewhere(): void
    {
        $this->createContent();
        $exported = $this->export();
        $this->reset();

        $report = $this->import($exported);

        self::assertSame([], $report->warnings);
        self::assertSame(0, $report->updated);
        self::assertSame($this->normalized($exported), $this->normalized($this->export()));
    }

    public function testImportingAgainChangesNothing(): void
    {
        $this->createContent();
        $exported = $this->export();

        $report = $this->import($exported, true);

        self::assertSame([0, 0], [$report->created, $report->updated]);
    }

    public function testUpdatesWhatHasChangedSince(): void
    {
        $this->createContent();
        $exported = $this->export();
        $this->set('text', self::LANGUAGE_DE, ['text' => 'Anders', 'count' => null]);

        $report = $this->import($exported, true);

        self::assertSame(1, $report->updated);
        self::assertSame($this->normalized($exported), $this->normalized($this->export()));
    }

    public function testRefusesToTouchExistingNodes(): void
    {
        $this->createContent();

        $this->expectException(ImportException::class);
        $this->import($this->export());
    }

    public function testAsksForAParentThatIsMissing(): void
    {
        $this->createContent();
        $exported = $this->export(['page']);
        $this->reset();

        $this->expectException(ImportException::class);
        $this->import($exported);
    }

    private function createContent(): void
    {
        $this->create('site', 'Neos.Neos:Site', 'sites', ['title' => 'Home', 'uriPathSegment' => 'site'], 'site');
        $this->create('page', 'Test:Page', 'site', ['title' => 'Page', 'uriPathSegment' => 'page', 'hiddenInMenu' => true], 'page');
        $this->create('other', 'Test:Page', 'site', ['title' => 'Other', 'uriPathSegment' => 'other'], 'other');
        $main = $this->contentRepository->getContentGraph(WorkspaceName::forLive())
            ->getSubgraph($this->point(self::LANGUAGE_EN), \Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints::createEmpty())
            ->findNodeByPath(\Neos\ContentRepository\Core\Projection\ContentGraph\NodePath::fromString('main'), NodeAggregateId::fromString('page'));
        $this->create('text', 'Test:Text', $main->aggregateId->value, ['text' => '<p>Hello</p>', 'count' => 3, 'date' => new \DateTimeImmutable('2020-05-01T10:00:00+00:00'), 'options' => ['a', 'b']]);
        $this->create('second', 'Test:Text', $main->aggregateId->value, ['text' => 'Second']);
        foreach (['site', 'page', 'other', 'text', 'second'] as $id) {
            $this->contentRepository->handle(CreateNodeVariant::create(WorkspaceName::forLive(), NodeAggregateId::fromString($id), $this->origin(self::LANGUAGE_EN), $this->origin(self::LANGUAGE_DE)));
        }
        $this->set('text', self::LANGUAGE_DE, ['text' => '<p>Hallo</p>']);
        // another order in German
        $this->contentRepository->handle(MoveNodeAggregate::create(
            WorkspaceName::forLive(),
            $this->point(self::LANGUAGE_DE),
            NodeAggregateId::fromString('second'),
            RelationDistributionStrategy::STRATEGY_SCATTER,
            newSucceedingSiblingNodeAggregateId: NodeAggregateId::fromString('text'),
        ));
        $this->contentRepository->handle(TagSubtree::create(WorkspaceName::forLive(), NodeAggregateId::fromString('second'), $this->point(self::LANGUAGE_DE), NodeVariantSelectionStrategy::STRATEGY_ALL_SPECIALIZATIONS, SubtreeTag::fromString('disabled')));

        $this->contentRepository->handle(CreateRootNodeAggregateWithNode::create(WorkspaceName::forLive(), NodeAggregateId::fromString('glossaries'), NodeTypeName::fromString('Test.Glossary:Root')));
        $this->create('colors', 'Test.Glossary:Glossary', 'glossaries', ['title' => 'Colors'], 'colors');
        $this->create('red', 'Test.Glossary:Term', 'colors', ['title' => 'Red'], 'red');
        // a reference from content to a term
        $this->contentRepository->handle(SetNodeReferences::create(
            WorkspaceName::forLive(),
            NodeAggregateId::fromString('page'),
            $this->origin(self::LANGUAGE_EN),
            NodeReferencesToWrite::create(NodeReferencesForName::fromTargets(ReferenceName::fromString('tags'), NodeAggregateIds::fromArray(['red']))),
        ));
    }

    /**
     * @param array<string,mixed> $properties
     */
    private function create(string $id, string $type, string $parent, array $properties, ?string $name = null): void
    {
        $command = CreateNodeAggregateWithNode::create(
            WorkspaceName::forLive(),
            NodeAggregateId::fromString($id),
            NodeTypeName::fromString($type),
            $this->origin(self::LANGUAGE_EN),
            NodeAggregateId::fromString($parent),
            initialPropertyValues: PropertyValuesToWrite::fromArray($properties),
        );
        $this->contentRepository->handle($name === null ? $command : $command->withNodeName(NodeName::fromString($name)));
    }

    /**
     * @param array<string,mixed> $values
     */
    private function set(string $id, string $language, array $values): void
    {
        $this->contentRepository->handle(SetNodeProperties::create(WorkspaceName::forLive(), NodeAggregateId::fromString($id), $this->origin($language), PropertyValuesToWrite::fromArray($values)));
    }

    /**
     * Glossaries first, as the command does
     *
     * @param list<string>|null $ids
     */
    private function export(?array $ids = null): Document
    {
        return $this->objectManager->get(ContentGraphReader::class)->read(
            $this->contentRepository,
            WorkspaceName::forLive(),
            array_map(NodeAggregateId::fromString(...), $ids ?? ['colors', 'site']),
        );
    }

    private function import(Document $document, bool $update = false): ImportReport
    {
        // as it would arrive from a file
        $document = Document::fromJson($document->toJson());
        $importer = $this->objectManager->get(Importer::class);
        $importer->createMissingRootNodes($this->contentRepository, $document);
        return $importer->import($this->contentRepository, WorkspaceName::forLive(), $document, $update);
    }

    /**
     * Without what differs between installations: the order in which properties are stored
     */
    private function normalized(Document $document): string
    {
        $data = json_decode($document->toJson(), true);
        $sort = static function (array &$value) use (&$sort): void {
            foreach ($value as &$item) {
                if (is_array($item)) {
                    $sort($item);
                }
            }
            if (!array_is_list($value)) {
                ksort($value);
            }
        };
        $sort($data);
        return json_encode($data, JSON_PRETTY_PRINT);
    }

    private function point(string $language): DimensionSpacePoint
    {
        return DimensionSpacePoint::fromArray(['language' => $language]);
    }

    private function origin(string $language): OriginDimensionSpacePoint
    {
        return OriginDimensionSpacePoint::fromDimensionSpacePoint($this->point($language));
    }
}
