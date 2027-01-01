<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Archive;

use Neos\Flow\Annotations as Flow;

/**
 * The directory an archive is unpacked into. Archives are untrusted: only the files an export consists of are written,
 * under names built here, and only up to a limit.
 */
#[Flow\Proxy(false)]
final class Target
{
    private const string FILE_PATTERN = '#(?:^|/)(content\.json|(?:Assets|ImageVariants)/[A-Za-z0-9\-]+\.json|Resources/[a-f0-9]{40})$#D';

    private const int MAXIMUM_FILES = 20000;

    private int $bytes = 0;

    private int $files = 0;

    public function __construct(
        private readonly string $directory,
        private readonly int $maximumBytes,
    ) {
    }

    /**
     * The part of an entry name which belongs to an export, or NULL for anything else. An archive packed by hand may
     * have a folder around the export.
     */
    public static function fileName(string $entryName): ?string
    {
        return preg_match(self::FILE_PATTERN, $entryName, $matches) === 1 ? $matches[1] : null;
    }

    /**
     * @param string $fileName as returned by {@see self::fileName()}
     * @return resource
     */
    public function open(string $fileName)
    {
        if (++$this->files > self::MAXIMUM_FILES) {
            throw new ArchiveException('The archive has too many files', 1798800101);
        }
        $path = $this->directory . '/' . $fileName;
        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0770, true)) {
            throw new ArchiveException('The archive could not be unpacked', 1798800102);
        }
        return fopen($path, 'wb') ?: throw new ArchiveException('The archive could not be unpacked', 1798800103);
    }

    /**
     * @param resource $handle
     */
    public function write($handle, string $data): void
    {
        $this->bytes += strlen($data);
        if ($this->bytes > $this->maximumBytes) {
            throw new ArchiveException(sprintf('The unpacked archive is larger than %d MB', intdiv($this->maximumBytes, 1024 * 1024)), 1798800104);
        }
        if (fwrite($handle, $data) !== strlen($data)) {
            throw new ArchiveException('The archive could not be unpacked', 1798800105);
        }
    }

    public function has(string $fileName): bool
    {
        return is_file($this->directory . '/' . $fileName);
    }
}
