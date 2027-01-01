<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Archive;

/**
 * The files an export can be packed into. The value is the file extension.
 */
enum ArchiveFormat: string
{
    case Zip = 'zip';
    case Tar = 'tar';
    case TarGz = 'tar.gz';
    case Json = 'json';
    case JsonGz = 'json.gz';

    public function label(): string
    {
        return strtoupper($this->value);
    }

    public function mediaType(): string
    {
        return match ($this) {
            self::Zip => 'application/zip',
            self::Tar => 'application/x-tar',
            self::TarGz, self::JsonGz => 'application/gzip',
            self::Json => 'application/json',
        };
    }
}
