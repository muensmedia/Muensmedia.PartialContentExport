<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Archive;

use Neos\Flow\Annotations as Flow;

/**
 * Packs the directory of an export into one file, and back
 */
#[Flow\Proxy(false)]
final class Archive
{
    public static function pack(string $directory, ArchiveFormat $format, string $file): void
    {
        $files = self::files($directory);
        match ($format) {
            ArchiveFormat::Zip => ZipFile::pack($files, $file),
            ArchiveFormat::Tar => TarFile::pack($files, $file, false),
            ArchiveFormat::TarGz => TarFile::pack($files, $file, true),
            ArchiveFormat::Json => JsonFile::pack($files, $file, false),
            ArchiveFormat::JsonGz => JsonFile::pack($files, $file, true),
        };
    }

    /**
     * The format is detected from the content, not from the name of the file
     *
     * @param string $directory an empty directory
     * @param int $maximumBytes limit for the unpacked files
     * @param int|null $maximumJsonBytes lower limit for a JSON file, which is read into memory as a whole
     * @throws ArchiveException
     */
    public static function unpack(string $file, string $directory, int $maximumBytes, ?int $maximumJsonBytes = null): ArchiveFormat
    {
        $maximumJsonBytes = min($maximumBytes, $maximumJsonBytes ?? $maximumBytes);
        $head = (string)file_get_contents($file, length: 512);
        $target = new Target($directory, $maximumBytes);
        if (str_starts_with($head, "PK")) {
            ZipFile::unpack($file, $target);
            $format = ArchiveFormat::Zip;
        } elseif (str_starts_with($head, "\x1f\x8b")) {
            $format = self::unpackGzip($file, $directory, $maximumBytes, $maximumJsonBytes, $target);
        } elseif (JsonFile::isJson($head)) {
            JsonFile::unpack($file, $target, $maximumJsonBytes);
            $format = ArchiveFormat::Json;
        } elseif (TarFile::isTar($head)) {
            TarFile::unpack($file, $target);
            $format = ArchiveFormat::Tar;
        } else {
            throw new ArchiveException('This is not a ZIP, TAR, GZip or JSON file', 1798800110);
        }
        if (!$target->has('content.json')) {
            throw new ArchiveException('The file holds no export', 1798800111);
        }
        return $format;
    }

    private static function unpackGzip(string $file, string $directory, int $maximumBytes, int $maximumJsonBytes, Target $target): ArchiveFormat
    {
        // unpacked once, with the limit, so that both formats read a plain file
        $plain = $directory . '/.unpacked';
        $source = gzopen($file, 'rb') ?: throw new ArchiveException('The file could not be read', 1798800112);
        $handle = fopen($plain, 'wb') ?: throw new ArchiveException('The archive could not be unpacked', 1798800113);
        try {
            $bytes = 0;
            while (!gzeof($source)) {
                $data = @gzread($source, 65536);
                if ($data === false) {
                    throw new ArchiveException('The file is damaged', 1798800114);
                }
                // the headers of a TAR file come on top of the files
                if (($bytes += strlen($data)) > $maximumBytes * 1.1) {
                    throw new ArchiveException(sprintf('The unpacked archive is larger than %d MB', intdiv($maximumBytes, 1024 * 1024)), 1798800115);
                }
                fwrite($handle, $data);
            }
            $head = (string)file_get_contents($plain, length: 512);
            if (JsonFile::isJson($head)) {
                JsonFile::unpack($plain, $target, $maximumJsonBytes);
                return ArchiveFormat::JsonGz;
            }
            if (TarFile::isTar($head)) {
                TarFile::unpack($plain, $target);
                return ArchiveFormat::TarGz;
            }
            throw new ArchiveException('The GZip file holds neither a TAR nor a JSON file', 1798800116);
        } finally {
            gzclose($source);
            fclose($handle);
            unlink($plain);
        }
    }

    /**
     * @return array<string,string> paths indexed by their name in the archive, "content.json" first
     */
    private static function files(string $directory): array
    {
        $files = ['content.json' => $directory . '/content.json'];
        foreach (['Assets', 'ImageVariants', 'Resources'] as $folder) {
            foreach (glob($directory . '/' . $folder . '/*') ?: [] as $path) {
                $files[$folder . '/' . basename($path)] = $path;
            }
        }
        return $files;
    }
}
