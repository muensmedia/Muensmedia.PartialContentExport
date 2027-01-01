<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Import;

use Neos\Flow\Annotations as Flow;

#[Flow\Proxy(false)]
final class ImportReport
{
    public int $created = 0;

    public int $updated = 0;

    public int $unchanged = 0;

    /** @var list<string> */
    public array $warnings = [];
}
