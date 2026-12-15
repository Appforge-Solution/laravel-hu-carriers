<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Data;

/**
 * What a carrier answered to createParcel().
 *
 * Keep both numbers: `trackingNumber` is what the customer tracks, and
 * `parcelId` is what getLabel() and deleteParcel() need for carriers that
 * address parcels by an internal id (GLS).
 */
final readonly class ParcelResult
{
    /**
     * @param  list<string>  $trackingNumbers  every parcel number of a multi-parcel shipment, the first equals $trackingNumber
     * @param  list<string>  $parcelIds
     * @param  array<array-key, mixed>  $raw  the carrier's own response
     */
    public function __construct(
        public string $carrier,
        public string $trackingNumber,
        public ?string $parcelId = null,
        public array $trackingNumbers = [],
        public array $parcelIds = [],
        public ?LabelResult $label = null,
        public array $raw = [],
    ) {}

    public function hasLabel(): bool
    {
        return $this->label !== null;
    }

    /**
     * The id to pass to getLabel() and deleteParcel().
     */
    public function reference(): string
    {
        return $this->parcelId ?? $this->trackingNumber;
    }

    public function labelBase64(): ?string
    {
        return $this->label?->base64();
    }

    /**
     * @return array{carrier: string, tracking_number: string, parcel_id: ?string, tracking_numbers: list<string>, parcel_ids: list<string>, has_label: bool}
     */
    public function toArray(): array
    {
        return [
            'carrier' => $this->carrier,
            'tracking_number' => $this->trackingNumber,
            'parcel_id' => $this->parcelId,
            'tracking_numbers' => $this->trackingNumbers,
            'parcel_ids' => $this->parcelIds,
            'has_label' => $this->hasLabel(),
        ];
    }
}
