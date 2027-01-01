<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Archive;

use Neos\Flow\Annotations as Flow;

/**
 * The part of the TAR format an export needs: regular files with short names. PharData is not used, as it goes by file
 * extensions and unpacks whatever an archive holds.
 */
#[Flow\Proxy(false)]
final class TarFile
{
    private const int BLOCK = 512;

    public static function isTar(string $head): bool
    {
        return substr($head, 257, 5) === 'ustar';
    }

    /**
     * @param array<string,string> $files paths indexed by name, which is shorter than 100 characters
     */
    public static function pack(array $files, string $file, bool $compress): void
    {
        // "T" writes without compression
        $handle = gzopen($file, $compress ? 'wb' : 'wbT') ?: throw new ArchiveException('The TAR file could not be written', 1798800130);
        foreach ($files as $name => $path) {
            $size = (int)filesize($path);
            $header = pack(
                'a100a8a8a8a12a12a8a1a100a6a2a32a32a8a8a155a12',
                $name, '0000644', '0000000', '0000000', sprintf('%011o', $size), sprintf('%011o', time()), '        ', '0', '', 'ustar', '00', '', '', '', '', '', ''
            );
            $header = substr_replace($header, sprintf("%06o\0 ", array_sum(unpack('C*', $header) ?: [])), 148, 8);
            gzwrite($handle, $header);
            $source = fopen($path, 'rb') ?: throw new ArchiveException('The TAR file could not be written', 1798800131);
            while (!feof($source)) {
                $data = (string)fread($source, 65536);
                if ($data !== '') {
                    gzwrite($handle, $data);
                }
            }
            fclose($source);
            if ($size % self::BLOCK !== 0) {
                gzwrite($handle, str_repeat("\0", self::BLOCK - $size % self::BLOCK));
            }
        }
        gzwrite($handle, str_repeat("\0", 2 * self::BLOCK));
        gzclose($handle);
    }

    /**
     * @param string $file an uncompressed TAR file
     */
    public static function unpack(string $file, Target $target): void
    {
        $source = fopen($file, 'rb') ?: throw new ArchiveException('The TAR file could not be read', 1798800132);
        try {
            while (strlen($header = (string)fread($source, self::BLOCK)) === self::BLOCK && trim($header, "\0") !== '') {
                $name = rtrim(substr($header, 0, 100), "\0");
                $prefix = rtrim(substr($header, 345, 155), "\0");
                $size = trim(substr($header, 124, 12), "\0 ");
                if (!self::isTar($header) || preg_match('/^[0-7]+$/D', $size) !== 1) {
                    throw new ArchiveException('The TAR file is damaged', 1798800133);
                }
                $size = (int)octdec($size);
                $next = ftell($source) + intdiv($size + self::BLOCK - 1, self::BLOCK) * self::BLOCK;
                // directories, links and extension headers are skipped
                $fileName = in_array($header[156], ['0', "\0", '7'], true) ? Target::fileName($prefix === '' ? $name : $prefix . '/' . $name) : null;
                if ($fileName !== null) {
                    $handle = $target->open($fileName);
                    for ($left = $size; $left > 0; $left -= strlen($data)) {
                        $data = (string)fread($source, min($left, 65536));
                        if ($data === '') {
                            throw new ArchiveException('The TAR file is cut off', 1798800134);
                        }
                        $target->write($handle, $data);
                    }
                    fclose($handle);
                }
                fseek($source, $next);
            }
        } finally {
            fclose($source);
        }
    }
}
