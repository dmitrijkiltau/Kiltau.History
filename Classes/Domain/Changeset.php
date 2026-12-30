<?php

declare(strict_types=1);

namespace Kiltau\History\Domain;

use Neos\Flow\Annotations as Flow;

/**
 * Everything one command changed on the live site, usually one publish.
 */
#[Flow\Proxy(false)]
final readonly class Changeset
{
    public function __construct(
        public string $id,
        public \DateTimeImmutable $recordedAt,
        /** Who published. Or, without a source workspace, who changed the live workspace directly. */
        public ?string $userId,
        public ?string $sourceWorkspaceName,
        public int $sequenceNumber,
    ) {
    }
}
