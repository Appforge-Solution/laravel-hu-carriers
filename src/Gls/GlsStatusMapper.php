<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Gls;

use AppForge\HuCarriers\Enums\CarrierStatus;

/**
 * MyGLS numeric status codes (MyGLS API, Appendix G) plus the parcel locker
 * codes 401-404 and 420.
 *
 * Only a scan saying the consignee (or a neighbour who signed, 58) has the
 * parcel is Delivered. 54 "delivered to the parcel box", 55/56 ParcelShop
 * and 97 "placed to parcel locker" mean the parcel waits for collection.
 *
 * Deliberately left Unknown, so they never move the overall status:
 * 59 "ParcelShop pickup" (does not say who picked it up), 28 and 30 (damage
 * scans GLS Hungary sends for parcels that are delivered afterwards) and 37
 * (customer service changed the delivery, usually a date the consignee
 * asked for; the next scan says what happens).
 */
final class GlsStatusMapper
{
    /** @var array<string, list<int>> */
    private const MAP = [
        'label_created' => [51],
        'in_transit' => [1, 2, 3, 9, 22, 26, 27, 41, 47, 53],
        'out_for_delivery' => [4, 32],
        'ready_for_pickup' => [54, 55, 56, 97],
        'delivered' => [5, 58, 92],
        'exception' => [11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 31, 33, 34, 35, 36, 38, 39, 43, 68, 75, 401, 402, 403, 404, 420],
        'returned' => [23, 40, 57],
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
