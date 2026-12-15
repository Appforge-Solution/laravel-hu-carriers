<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Data;

use AppForge\HuCarriers\Enums\CarrierStatus;

final readonly class TrackingResult
{
    /** @var list<TrackingEvent> oldest first */
    public array $events;

    public CarrierStatus $status;

    public ?string $rawStatus;

    /**
     * @param  list<TrackingEvent>  $events
     * @param  array<array-key, mixed>  $raw
     */
    public function __construct(
        public string $carrier,
        public string $trackingNumber,
        array $events,
        public array $raw = [],
    ) {
        usort($events, static fn (TrackingEvent $a, TrackingEvent $b): int => $a->occurredAt <=> $b->occurredAt);
        $this->events = $events;

        $current = null;

        foreach (array_reverse($events) as $event) {
            if ($event->status !== CarrierStatus::Unknown) {
                $current = $event;
                break;
            }
        }

        $latest = $events === [] ? null : $events[count($events) - 1];

        $this->status = match (true) {
            $current !== null => $current->status,
            $latest !== null => CarrierStatus::Unknown,
            default => CarrierStatus::Pending,
        };
        $this->rawStatus = ($current ?? $latest)?->rawStatus;
    }

    /**
     * The most recent event, whatever its status.
     */
    public function latestEvent(): ?TrackingEvent
    {
        return $this->events === [] ? null : $this->events[count($this->events) - 1];
    }

    public function isDelivered(): bool
    {
        return $this->status === CarrierStatus::Delivered;
    }

    public function isFinal(): bool
    {
        return $this->status->isFinal();
    }

    /**
     * @return array{carrier: string, tracking_number: string, status: string, raw_status: ?string, events: list<array{status: string, raw_status: string, description: string, occurred_at: string, location: ?string}>}
     */
    public function toArray(): array
    {
        return [
            'carrier' => $this->carrier,
            'tracking_number' => $this->trackingNumber,
            'status' => $this->status->value,
            'raw_status' => $this->rawStatus,
            'events' => array_map(static fn (TrackingEvent $event): array => $event->toArray(), $this->events),
        ];
    }
}
