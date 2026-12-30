<?php

declare(strict_types=1);

namespace Kiltau\History\Domain;

use Neos\Flow\Annotations as Flow;

/**
 * One changed aspect of a node. {@see ChangeType} documents the shape of $before and $after.
 */
#[Flow\Proxy(false)]
final readonly class Change implements \JsonSerializable
{
    public function __construct(
        public ChangeType $type,
        public string $name,
        public mixed $before,
        public mixed $after,
    ) {
    }

    /**
     * @param array{type: string, name: string, before: mixed, after: mixed} $values
     */
    public static function fromArray(array $values): self
    {
        return new self(ChangeType::from($values['type']), $values['name'], $values['before'], $values['after']);
    }

    public function key(): string
    {
        return $this->type->value . ':' . $this->name;
    }

    public function withAfter(mixed $after): self
    {
        return new self($this->type, $this->name, $this->before, $after);
    }

    /**
     * An unset value, an empty one and an unchecked checkbox look the same to an editor.
     */
    public function hasEffect(): bool
    {
        $before = $this->comparableValue($this->before);
        $after = $this->comparableValue($this->after);
        return $before !== $after && !($this->isEmpty($before) && $this->isEmpty($after));
    }

    private function comparableValue(mixed $value): mixed
    {
        return match ($this->type) {
            ChangeType::Property => $value['value'] ?? null,
            ChangeType::Parent => $value['id'] ?? null,
            default => $value,
        };
    }

    private function isEmpty(mixed $value): bool
    {
        return in_array($value, [null, false, '', []], true);
    }

    /**
     * @return array<string,mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'type' => $this->type->value,
            'name' => $this->name,
            'before' => $this->before,
            'after' => $this->after,
        ];
    }
}
