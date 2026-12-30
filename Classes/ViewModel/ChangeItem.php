<?php

declare(strict_types=1);

namespace Kiltau\History\ViewModel;

use Neos\Flow\Annotations as Flow;
use Neos\Media\Domain\Model\ImageInterface;

/**
 * One changed value. It is shown as images if there are any, else as text blocks.
 */
#[Flow\Proxy(false)]
final readonly class ChangeItem
{
    /**
     * @param list<array{before: string, after: string}> $blocks HTML, safe to output
     * @param array<string,string|int>|null $restoreArguments
     */
    public function __construct(
        public string $label,
        public array $blocks,
        public ?ImageInterface $imageBefore = null,
        public ?ImageInterface $imageAfter = null,
        /** Arguments to restore the old value, NULL if it cannot be restored */
        public ?array $restoreArguments = null,
        /** Message id saying why the restore button is disabled, NULL if it is not */
        public ?string $restoreBlockedReason = null,
        public bool $isImageBeforeDeleted = false,
        public bool $isImageAfterDeleted = false,
    ) {
    }

    /**
     * @param array<string,string|int> $restoreArguments
     */
    public function withRestoreArguments(array $restoreArguments): self
    {
        return new self(...array_merge(get_object_vars($this), ['restoreArguments' => $restoreArguments]));
    }

    public function withRestoreBlocked(string $reason): self
    {
        return new self(...array_merge(get_object_vars($this), ['restoreBlockedReason' => $reason]));
    }
}
