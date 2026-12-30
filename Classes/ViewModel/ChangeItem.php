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
     */
    public function __construct(
        public string $label,
        public array $blocks,
        public ?ImageInterface $imageBefore = null,
        public ?ImageInterface $imageAfter = null,
    ) {
    }
}
