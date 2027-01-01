<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Tests\Unit;

use Muensmedia\PartialContentExport\Archive\Archive;
use Muensmedia\PartialContentExport\Archive\ArchiveException;
use Muensmedia\PartialContentExport\Archive\ArchiveFormat;
use Neos\Flow\Tests\UnitTestCase;
use Neos\Utility\Files;
use PHPUnit\Framework\Attributes\DataProvider;

class ArchiveTest extends UnitTestCase
{
    private const string SHA1 = 'da39a3ee5e6b4b0d3255bfef95601890afd80709';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/archive-' . bin2hex(random_bytes(8));
        mkdir($this->directory . '/source/Assets', 0770, true);
        mkdir($this->directory . '/source/Resources');
    }

    protected function tearDown(): void
    {
        Files::removeDirectoryRecursively($this->directory);
    }

    /**
     * @return iterable<string,array{ArchiveFormat}>
     */
    public static function formats(): iterable
    {
        foreach (ArchiveFormat::cases() as $format) {
            yield $format->value => [$format];
        }
    }

    #[DataProvider('formats')]
    public function testKeepsContentAndFiles(ArchiveFormat $format): void
    {
        $content = [
            'format' => 1,
            'nodes' => [['id' => 'a', 'values' => [null, true, false, 0, -3, 1.5, '', ' 007 ', "<b>\r\n\t&amp;</b>", "bell \x07", 'Ünïcode 🎉']]],
            'asset://x y' => ['0' => 'a', '2' => 'b'],
        ];
        $resource = random_bytes(2_000_000);
        file_put_contents($this->directory . '/source/content.json', json_encode($content));
        file_put_contents($this->directory . '/source/Assets/abc-1.json', '{}');
        file_put_contents($this->directory . '/source/Resources/' . self::SHA1, $resource);

        Archive::pack($this->directory . '/source', $format, $this->directory . '/archive');
        mkdir($this->directory . '/target');
        $detected = Archive::unpack($this->directory . '/archive', $this->directory . '/target', 10_000_000);

        self::assertSame($format, $detected);
        self::assertSame($content, json_decode((string)file_get_contents($this->directory . '/target/content.json'), true));
        self::assertSame('{}', file_get_contents($this->directory . '/target/Assets/abc-1.json'));
        self::assertTrue($resource === file_get_contents($this->directory . '/target/Resources/' . self::SHA1));
    }

    public function testWritesOnlyFilesOfAnExport(): void
    {
        $zip = new \ZipArchive();
        $zip->open($this->directory . '/archive', \ZipArchive::CREATE);
        $zip->addFromString('folder/content.json', '{}');
        $zip->addFromString('../evil.php', 'x');
        $zip->addFromString('Assets/../../evil.json', 'x');
        $zip->addFromString('../../Assets/abc.json', 'x');
        $zip->close();
        mkdir($this->directory . '/target');

        Archive::unpack($this->directory . '/archive', $this->directory . '/target', 1000);

        $found = array_map(
            fn (string $path) => substr($path, strlen($this->directory . '/target/')),
            iterator_to_array(Files::getRecursiveDirectoryGenerator($this->directory . '/target'), false)
        );
        sort($found);
        self::assertSame(['Assets/abc.json', 'content.json'], $found);
        self::assertFileDoesNotExist($this->directory . '/evil.php');
    }

    public function testWritesOnlyAssetFilesOfAJsonFile(): void
    {
        $files = ['Assets/abc.json' => 'e30=', '../evil.php' => 'eA==', 'content.json' => 'eA=='];
        file_put_contents($this->directory . '/archive', json_encode(['format' => 1, 'nodes' => [], 'files' => $files]));
        mkdir($this->directory . '/target');

        Archive::unpack($this->directory . '/archive', $this->directory . '/target', 1000);

        self::assertSame('{"format":1,"nodes":[]}', file_get_contents($this->directory . '/target/content.json'));
        self::assertSame('{}', file_get_contents($this->directory . '/target/Assets/abc.json'));
        self::assertFileDoesNotExist($this->directory . '/evil.php');
    }

    public function testLimitsJsonFilesFurther(): void
    {
        file_put_contents($this->directory . '/archive', json_encode(['format' => 1, 'nodes' => [], 'x' => str_repeat('a', 2000)]));
        mkdir($this->directory . '/target');

        $this->expectExceptionMessage('use ZIP or TAR');
        Archive::unpack($this->directory . '/archive', $this->directory . '/target', 10_000, 1000);
    }

    #[DataProvider('formats')]
    public function testStopsAtTheLimit(ArchiveFormat $format): void
    {
        file_put_contents($this->directory . '/source/content.json', json_encode(['text' => str_repeat('a', 100_000)]));
        Archive::pack($this->directory . '/source', $format, $this->directory . '/archive');
        mkdir($this->directory . '/target');

        $this->expectExceptionMessage('larger than');
        Archive::unpack($this->directory . '/archive', $this->directory . '/target', 1000);
    }

    /**
     * @return iterable<string,array{string}>
     */
    public static function brokenFiles(): iterable
    {
        yield 'unknown' => ['hello'];
        yield 'XML' => ['<site/>'];
        yield 'other JSON' => ['{"name": "x"}'];
        yield 'cut off JSON' => ['{"format": 1, "nodes": ['];
        yield 'damaged asset' => ['{"format": 1, "nodes": [], "files": {"Assets/a.json": "!!!"}}'];
        yield 'gzip of text' => [(string)gzencode('hello')];
        yield 'broken ZIP' => ['PK nonsense'];
    }

    #[DataProvider('brokenFiles')]
    public function testRejects(string $content): void
    {
        file_put_contents($this->directory . '/archive', $content);
        mkdir($this->directory . '/target');

        $this->expectException(ArchiveException::class);
        Archive::unpack($this->directory . '/archive', $this->directory . '/target', 1000);
    }
}
