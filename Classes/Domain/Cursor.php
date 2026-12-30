<?php

declare(strict_types=1);

namespace Kiltau\History\Domain;

use Neos\Flow\Annotations as Flow;

/**
 * The position of a changeset in the list. Unlike an offset it stays valid when new changes are published.
 */
#[Flow\Proxy(false)]
final readonly class Cursor
{
    public function __construct(
        public \DateTimeImmutable $recordedAt,
        public int $sequenceNumber,
    ) {
    }

    public static function fromString(string $value): ?self
    {
        if (preg_match('/^(\d{1,10})-(\d{1,18})$/', $value, $matches) !== 1) {
            return null;
        }
        return new self(
            (new \DateTimeImmutable('@' . $matches[1]))->setTimezone(new \DateTimeZone(date_default_timezone_get())),
            (int)$matches[2],
        );
    }

    public function toString(): string
    {
        return $this->recordedAt->getTimestamp() . '-' . $this->sequenceNumber;
    }
}
