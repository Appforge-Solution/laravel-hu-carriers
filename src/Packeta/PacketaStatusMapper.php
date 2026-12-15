<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Packeta;

use AppForge\HuCarriers\Enums\CarrierStatus;

/**
 * Packeta packet status codes. Investigation (26) and similar telemetry are
 * Unknown so they never invent a lost parcel or a delivery milestone.
 */
final class PacketaStatusMapper
{
    /** @var array<string, list<int>> */
    private const MAP = [
        'label_created' => [1],
        'in_transit' => [2, 3, 4, 6, 12],
        'ready_for_pickup' => [5],
        'delivered' => [7],
        'exception' => [16, 17, 18, 19, 23, 24],
        'returned' => [9, 10, 20, 21, 22],
        'cancelled' => [11],
    ];

    public static function map(string|int $code): CarrierStatus
    {
        $code = trim((string) $code);

        if (! ctype_digit($code)) {
            return CarrierStatus::Unknown;
        }

        foreach (self::MAP as $status => $codes) {
            if (in_array((int) $code, $codes, true)) {
                return CarrierStatus::from($status);
            }
        }

        return CarrierStatus::Unknown;
    }
}
