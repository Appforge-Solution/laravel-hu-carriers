<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Data;

use AppForge\HuCarriers\Enums\CarrierStatus;
use DateTimeImmutable;

final readonly class TrackingEvent
{
    /**
     * @param  array<array-key, mixed>  $raw
     */
    public function __construct(
        public CarrierStatus $status,
        public string $rawStatus,
        public string $description,
        public DateTimeImmutable $occurredAt,
        public ?string $location = null,
        public array $raw = [],
    ) {}

    /**
     * @return array{status: string, raw_status: string, description: string, occurred_at: string, location: ?string}
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status->value,
            'raw_status' => $this->rawStatus,
            'description' => $this->description,
            'occurred_at' => $this->occurredAt->format(DATE_ATOM),
            'location' => $this->location,
        ];
    }
}
