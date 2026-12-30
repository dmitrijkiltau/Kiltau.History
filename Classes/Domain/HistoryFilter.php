<?php

declare(strict_types=1);

namespace Kiltau\History\Domain;

use Neos\Flow\Annotations as Flow;

#[Flow\Proxy(false)]
final readonly class HistoryFilter
{
    private function __construct(
        /** Author or publisher */
        public ?string $personId,
        /** Hash of a dimension space point */
        public ?string $dimension,
        public ?string $documentId,
        /** First and last day as Y-m-d, both inclusive */
        public ?string $from,
        public ?string $to,
        public bool $includeTechnical,
    ) {
    }

    /**
     * Accepts raw request arguments: empty and malformed values are ignored.
     */
    public static function create(
        ?string $personId = null,
        ?string $dimension = null,
        ?string $documentId = null,
        ?string $from = null,
        ?string $to = null,
        bool $includeTechnical = false,
    ): self {
        return new self(
            $personId ?: null,
            preg_match('/^[0-9a-f]{32}$/', $dimension ?? '') === 1 ? $dimension : null,
            $documentId ?: null,
            self::parseDay($from)?->format('Y-m-d'),
            self::parseDay($to)?->format('Y-m-d'),
            $includeTechnical,
        );
    }

    /**
     * Start of the first day in the time zone of the server
     */
    public function fromDate(): ?\DateTimeImmutable
    {
        return self::parseDay($this->from);
    }

    /**
     * Start of the day after the last one
     */
    public function untilDate(): ?\DateTimeImmutable
    {
        return self::parseDay($this->to)?->modify('+1 day');
    }

    public function isActive(): bool
    {
        return $this->toArguments() !== [];
    }

    public function withDocument(string $documentId): self
    {
        return new self(...array_merge(get_object_vars($this), ['documentId' => $documentId]));
    }

    public function withoutDocument(): self
    {
        return new self(...array_merge(get_object_vars($this), ['documentId' => null]));
    }

    /**
     * The filter as arguments of the controller actions
     *
     * @return array<string,string>
     */
    public function toArguments(): array
    {
        return array_filter([
            'person' => $this->personId,
            'dimension' => $this->dimension,
            'document' => $this->documentId,
            'from' => $this->from,
            'to' => $this->to,
            'technical' => $this->includeTechnical ? '1' : null,
        ], static fn (?string $value) => $value !== null);
    }

    private static function parseDay(?string $day): ?\DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day ?? '');
        return $date !== false && $date->format('Y-m-d') === $day ? $date : null;
    }
}
