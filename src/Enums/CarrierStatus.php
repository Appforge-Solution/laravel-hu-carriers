<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Enums;

/**
 * The carrier-independent state of a parcel.
 *
 * Every driver maps its own status codes onto these cases; the original code
 * is always kept next to it (TrackingEvent::$rawStatus).
 */
enum CarrierStatus: string
{
    /** Nothing has been scanned yet. */
    case Pending = 'pending';

    /** The carrier has the parcel data and printed a label, but does not have the parcel yet. */
    case LabelCreated = 'label_created';

    /** The carrier has the parcel and it is moving through the network. */
    case InTransit = 'in_transit';

    /** The parcel is with the courier on its last leg. */
    case OutForDelivery = 'out_for_delivery';

    /** The parcel waits in a parcel locker, shop or post office for the recipient. */
    case ReadyForPickup = 'ready_for_pickup';

    /** The recipient has the parcel. */
    case Delivered = 'delivered';

    /** The parcel is on its way back to, or is back with, the sender. */
    case Returned = 'returned';

    /** The parcel was withdrawn before the carrier handled it. */
    case Cancelled = 'cancelled';

    /** A failed delivery attempt, damage, loss or any other problem that needs attention. */
    case Exception = 'exception';

    /** The carrier sent a status this package does not recognise. */
    case Unknown = 'unknown';

    /**
     * Whether the parcel has reached a state it normally does not leave.
     */
    public function isFinal(): bool
    {
        return in_array($this, [self::Delivered, self::Returned, self::Cancelled], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::LabelCreated => 'Label created',
            self::InTransit => 'In transit',
            self::OutForDelivery => 'Out for delivery',
            self::ReadyForPickup => 'Ready for pickup',
            self::Delivered => 'Delivered',
            self::Returned => 'Returned',
            self::Cancelled => 'Cancelled',
            self::Exception => 'Exception',
            self::Unknown => 'Unknown',
        };
    }
}
