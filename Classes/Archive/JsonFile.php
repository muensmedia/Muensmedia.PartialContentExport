<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Archive;

use Neos\Flow\Annotations as Flow;

/**
 * An export as one JSON file: "content.json" as "content:export" writes it, with the asset files as base64 below
 * "files". Writing streams the assets, reading holds the whole file in memory, so it needs a lower limit than the
 * other formats.
 */
#[Flow\Proxy(false)]
final class JsonFile
{
    // a multiple of 3, so that the chunks can be joined to one base64 string
    private const int CHUNK = 3 * 262144;

    public static function isJson(string $head): bool
    {
        return str_starts_with(ltrim($head, "\xEF\xBB\xBF \t\r\n"), '{');
    }

    /**
     * @param array<string,string> $files paths indexed by name, "content.json" among them
     */
    public static function pack(array $files, string $file, bool $compress): void
    {
        // "T" writes without compression
        $handle = gzopen($file, $compress ? 'wb' : 'wbT') ?: throw new ArchiveException('The JSON file could not be written', 1798800140);
        $content = rtrim((string)file_get_contents($files['content.json']));
        unset($files['content.json']);
        if ($files === []) {
            gzwrite($handle, $content);
            gzclose($handle);
            return;
        }
        // the assets go into the object of the content, before its closing brace
        gzwrite($handle, rtrim(substr($content, 0, -1)) . ",\n    \"files\": {");
        $separator = "\n";
        foreach ($files as $name => $path) {
            gzwrite($handle, $separator . '        ' . json_encode($name, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . ': "');
            $source = fopen($path, 'rb') ?: throw new ArchiveException('The JSON file could not be written', 1798800141);
            while (($data = (string)stream_get_contents($source, self::CHUNK)) !== '') {
                gzwrite($handle, base64_encode($data));
            }
            fclose($source);
            gzwrite($handle, '"');
            $separator = ",\n";
        }
        gzwrite($handle, "\n    }\n}\n");
        gzclose($handle);
    }

    /**
     * @param string $file an uncompressed JSON file
     */
    public static function unpack(string $file, Target $target, int $maximumBytes): void
    {
        if (filesize($file) > $maximumBytes) {
            throw new ArchiveException(sprintf('The JSON file is larger than %d MB, use ZIP or TAR for an export of this size', intdiv($maximumBytes, 1024 * 1024)), 1798800142);
        }
        $json = (string)file_get_contents($file);
        // a byte order mark is not part of JSON, but some editors add one
        $data = json_decode(str_starts_with($json, "\xEF\xBB\xBF") ? substr($json, 3) : $json, true);
        unset($json);
        if (!is_array($data)) {
            throw new ArchiveException('The JSON file is damaged', 1798800143);
        }
        if (!isset($data['format'], $data['nodes'])) {
            throw new ArchiveException('The JSON file holds no export', 1798800144);
        }
        $files = $data['files'] ?? [];
        unset($data['files']);
        $content = $target->open('content.json');
        $target->write($content, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        fclose($content);

        foreach (is_array($files) ? $files : [] as $name => $encoded) {
            $fileName = Target::fileName((string)$name);
            if ($fileName === null || $fileName === 'content.json') {
                continue;
            }
            $decoded = is_string($encoded) ? base64_decode($encoded, true) : false;
            if ($decoded === false) {
                throw new ArchiveException('The JSON file is damaged', 1798800145);
            }
            $handle = $target->open($fileName);
            $target->write($handle, $decoded);
            fclose($handle);
        }
    }
}
