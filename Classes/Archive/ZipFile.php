<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Archive;

use Neos\Flow\Annotations as Flow;

#[Flow\Proxy(false)]
final class ZipFile
{
    /**
     * @param array<string,string> $files paths indexed by name
     */
    public static function pack(array $files, string $file): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new ArchiveException('The ZIP file could not be written', 1798800120);
        }
        foreach ($files as $name => $path) {
            $zip->addFile($path, $name);
        }
        if (!$zip->close()) {
            throw new ArchiveException('The ZIP file could not be written', 1798800121);
        }
    }

    public static function unpack(string $file, Target $target): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::RDONLY) !== true) {
            throw new ArchiveException('The ZIP file is damaged', 1798800122);
        }
        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entryName = (string)$zip->getNameIndex($index);
                $fileName = Target::fileName($entryName);
                if ($fileName === null) {
                    continue;
                }
                // fails for encrypted entries and unknown compressions
                $source = $zip->getStreamIndex($index) ?: throw new ArchiveException('The ZIP file cannot be read', 1798800123);
                $handle = $target->open($fileName);
                while (!feof($source)) {
                    $target->write($handle, (string)fread($source, 65536));
                }
                fclose($handle);
                fclose($source);
            }
        } finally {
            $zip->close();
        }
    }
}
