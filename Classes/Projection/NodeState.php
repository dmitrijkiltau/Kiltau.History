<?php

declare(strict_types=1);

namespace Kiltau\History\Projection;

use Neos\Flow\Annotations as Flow;

/**
 * A live node in one origin dimension space point, as of the last applied event.
 *
 * @internal
 */
#[Flow\Proxy(false)]
final readonly class NodeState
{
    private const int MAX_LABEL_LENGTH = 200;

    /**
     * @param array<string,string> $origin coordinates of the origin dimension space point
     * @param array<string,array{value: mixed, type: string}> $properties
     * @param array<string,list<string>> $references target node aggregate ids, indexed by reference name
     */
    public function __construct(
        public string $nodeAggregateId,
        public string $originHash,
        public array $origin,
        public ?string $parentId,
        public string $nodeTypeName,
        public ?string $name,
        public bool $isTethered,
        public bool $isRemoved,
        public array $properties,
        public array $references,
    ) {
    }

    public function label(): ?string
    {
        $title = $this->properties['title']['value'] ?? null;
        if (!is_string($title)) {
            return null;
        }
        $title = trim(html_entity_decode(strip_tags($title), ENT_QUOTES | ENT_HTML5));
        return $title === '' ? null : mb_substr($title, 0, self::MAX_LABEL_LENGTH);
    }

    /**
     * @param array<string,mixed> $values
     */
    public function with(array $values): self
    {
        return new self(...array_merge(get_object_vars($this), $values));
    }
}
