<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Import;

/**
 * Nothing has been written when this is thrown
 */
final class ImportException extends \RuntimeException
{
    /**
     * @param list<string> $problems
     */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(implode("\n", $problems), 1798800020);
    }
}
