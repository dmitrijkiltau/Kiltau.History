<?php

declare(strict_types=1);

namespace Kiltau\History\Service;

use Neos\ContentRepository\Core\Factory\ContentRepositoryServiceFactoryDependencies;
use Neos\ContentRepository\Core\Factory\ContentRepositoryServiceFactoryInterface;
use Neos\Flow\Annotations as Flow;

/**
 * @implements ContentRepositoryServiceFactoryInterface<PropertyConverterService>
 */
#[Flow\Proxy(false)]
final class PropertyConverterServiceFactory implements ContentRepositoryServiceFactoryInterface
{
    public function build(ContentRepositoryServiceFactoryDependencies $serviceFactoryDependencies): PropertyConverterService
    {
        return new PropertyConverterService($serviceFactoryDependencies->propertyConverter);
    }
}
