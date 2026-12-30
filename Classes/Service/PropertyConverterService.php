<?php

declare(strict_types=1);

namespace Kiltau\History\Service;

use Neos\ContentRepository\Core\Factory\ContentRepositoryServiceInterface;
use Neos\ContentRepository\Core\Infrastructure\Property\PropertyConverter;
use Neos\Flow\Annotations as Flow;

/**
 * The history holds values as they are stored, but the public commands expect the PHP values. Writing the stored
 * values with the internal commands instead would skip the check of the edit permissions.
 */
#[Flow\Proxy(false)]
final readonly class PropertyConverterService implements ContentRepositoryServiceInterface
{
    public function __construct(
        public PropertyConverter $propertyConverter,
    ) {
    }
}
