<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Import;

use Neos\ContentRepository\Core\Factory\ContentRepositoryServiceFactoryDependencies;
use Neos\ContentRepository\Core\Factory\ContentRepositoryServiceFactoryInterface;
use Neos\ContentRepository\Core\Factory\ContentRepositoryServiceInterface;
use Neos\ContentRepository\Core\Infrastructure\Property\PropertyConverter;
use Neos\Flow\Annotations as Flow;

/**
 * Gives access to the property converter of a content repository, which turns stored values back into objects.
 *
 * The content repository marks it as internal: check this after Neos updates.
 *
 * @implements ContentRepositoryServiceFactoryInterface<PropertyConverterAccess>
 */
#[Flow\Proxy(false)]
final class PropertyConverterAccess implements ContentRepositoryServiceInterface, ContentRepositoryServiceFactoryInterface
{
    public function __construct(
        public readonly ?PropertyConverter $propertyConverter = null,
    ) {
    }

    public function build(ContentRepositoryServiceFactoryDependencies $serviceFactoryDependencies): ContentRepositoryServiceInterface
    {
        return new self($serviceFactoryDependencies->propertyConverter);
    }
}
