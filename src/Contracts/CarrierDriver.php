<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Contracts;

use AppForge\HuCarriers\Data\LabelResult;
use AppForge\HuCarriers\Data\ParcelRequest;
use AppForge\HuCarriers\Data\ParcelResult;
use AppForge\HuCarriers\Data\PickupPoint;
use AppForge\HuCarriers\Data\TrackingResult;
use AppForge\HuCarriers\Enums\Carrier;
use AppForge\HuCarriers\Enums\LabelFormat;
use AppForge\HuCarriers\Exceptions\HuCarriersException;

/**
 * The one interface every carrier implements.
 */
interface CarrierDriver
{
    public function carrier(): Carrier;

    /**
     * Registers a parcel with the carrier. The label is included when the
     * carrier returns it in the same call (GLS, MPL) or when the request asks
     * for it with withLabel().
     *
     * @throws HuCarriersException
     */
    public function createParcel(ParcelRequest $request): ParcelResult;

    /**
     * Downloads the label of a parcel created earlier. Pass
     * ParcelResult::reference() (the parcel id for GLS, the tracking number
     * for the others).
     *
     * @throws HuCarriersException
     */
    public function getLabel(string $parcelIdOrTracking, ?LabelFormat $format = null): LabelResult;

    /**
     * Withdraws a parcel the carrier has not picked up yet.
     *
     * @throws HuCarriersException
     */
    public function deleteParcel(string $parcelIdOrTracking): bool;

    /**
     * The parcel's history with a normalised status.
     *
     * @throws HuCarriersException
     */
    public function track(string $trackingNumber): TrackingResult;

    /**
     * Parcel lockers, shops and post offices the carrier delivers to.
     *
     * Filters (all optional): `country` (default HU), `city`, `postcode`
     * (prefix match), `type` (a PickupPointType or its value), `search`
     * (matches name, city and street), `active_only` (default true),
     * `limit`.
     *
     * @param  array<string, mixed>  $filters
     * @return list<PickupPoint>
     *
     * @throws HuCarriersException
     */
    public function pickupPoints(array $filters = []): array;
}
