<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Data;

use AppForge\HuCarriers\Enums\PickupPointType;

/**
 * A parcel locker, partner shop or post office a parcel can be sent to.
 *
 * Pass `$id` (or the whole object) to ParcelRequest::pickupPoint(). For MPL
 * the object is the better choice: MPL addresses a point by its exact name
 * and needs to know whether it is a locker.
 */
final readonly class PickupPoint
{
    /**
     * @param  array<array-key, mixed>  $openingHours  as the carrier publishes them
     * @param  array<array-key, mixed>  $raw
     */
    public function __construct(
        public string $carrier,
        public string $id,
        public PickupPointType $type,
        public string $name,
        public string $postcode,
        public string $city,
        public string $street,
        public string $country = 'HU',
        public ?float $latitude = null,
        public ?float $longitude = null,
        public ?string $secondaryId = null,
        public array $openingHours = [],
        public ?bool $acceptsCash = null,
        public ?bool $acceptsCard = null,
        public ?int $maxWeightGrams = null,
        public bool $active = true,
        public array $raw = [],
    ) {}

    public function isLocker(): bool
    {
        return $this->type === PickupPointType::Locker;
    }

    public function address(): string
    {
        return trim(sprintf('%s %s, %s', $this->postcode, $this->city, $this->street), ' ,');
    }

    /**
     * Great-circle distance in kilometres, or null when the point has no coordinates.
     */
    public function distanceTo(float $latitude, float $longitude): ?float
    {
        if ($this->latitude === null || $this->longitude === null) {
            return null;
        }

        $earthRadiusKm = 6371.0;
        $dLat = deg2rad($latitude - $this->latitude);
        $dLng = deg2rad($longitude - $this->longitude);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($this->latitude)) * cos(deg2rad($latitude)) * sin($dLng / 2) ** 2;

        return $earthRadiusKm * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /**
     * @return array{carrier: string, id: string, type: string, name: string, postcode: string, city: string, street: string, country: string, latitude: ?float, longitude: ?float, secondary_id: ?string, accepts_cash: ?bool, accepts_card: ?bool, max_weight_grams: ?int, active: bool}
     */
    public function toArray(): array
    {
        return [
            'carrier' => $this->carrier,
            'id' => $this->id,
            'type' => $this->type->value,
            'name' => $this->name,
            'postcode' => $this->postcode,
            'city' => $this->city,
            'street' => $this->street,
            'country' => $this->country,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'secondary_id' => $this->secondaryId,
            'accepts_cash' => $this->acceptsCash,
            'accepts_card' => $this->acceptsCard,
            'max_weight_grams' => $this->maxWeightGrams,
            'active' => $this->active,
        ];
    }
}
