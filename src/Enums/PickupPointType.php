<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Enums;

enum PickupPointType: string
{
    /** An automated parcel locker (csomagautomata). */
    case Locker = 'locker';

    /** A partner shop (ParcelShop, PostaPont partner, Z-Point). */
    case Shop = 'shop';

    /** A post office. */
    case PostOffice = 'post_office';
}
