<?php

declare(strict_types=1);

namespace Kiltau\History\Domain;

use Neos\Flow\Annotations as Flow;

#[Flow\Proxy(false)]
final readonly class ChangedDocument
{
    public function __construct(
        public string $changesetId,
        /** NULL if the changes do not belong to a document */
        public ?string $id,
        /** The title when the changes were made */
        public ?string $label,
        /** NULL if the changes do not belong to a site */
        public ?string $siteId = null,
    ) {
    }
}
