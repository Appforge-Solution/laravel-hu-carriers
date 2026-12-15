<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Foxpost;

use AppForge\HuCarriers\Enums\CarrierStatus;

/**
 * Foxpost webapi trace statuses (parcel locker and home delivery).
 */
final class FoxpostStatusMapper
{
    /** @var array<string, CarrierStatus> */
    private const MAP = [
        'CREATE' => CarrierStatus::LabelCreated,
        'PREPAREDFORPD' => CarrierStatus::LabelCreated,
        'OPERIN' => CarrierStatus::ReadyForPickup,
        'RECEIVE' => CarrierStatus::Delivered,
        'HDRECEIVE' => CarrierStatus::Delivered,
        'SORTIN' => CarrierStatus::InTransit,
        'SORTOUT' => CarrierStatus::InTransit,
        'HDDEPO' => CarrierStatus::InTransit,
        'HDSENT' => CarrierStatus::InTransit,
        'HDINTRANSIT' => CarrierStatus::InTransit,
        'HDHUBIN' => CarrierStatus::InTransit,
        'HDHUBOUT' => CarrierStatus::InTransit,
        'C2CIN' => CarrierStatus::InTransit,
        'MPSIN' => CarrierStatus::InTransit,
        'INWAREHOUSE' => CarrierStatus::InTransit,
        'COLLECTED' => CarrierStatus::InTransit,
        'REDIRECT' => CarrierStatus::InTransit,
        'PREREDIRECT' => CarrierStatus::InTransit,
        'WBXREDIRECT' => CarrierStatus::InTransit,
        'RESENT' => CarrierStatus::InTransit,
        'HDCOURIER' => CarrierStatus::OutForDelivery,
        'OVERTIMEOUT' => CarrierStatus::Returned,
        'RETURN' => CarrierStatus::Returned,
        'HDRETURN' => CarrierStatus::Returned,
        'BACKTOSENDER' => CarrierStatus::Returned,
        'HDUNDELIVERABLE' => CarrierStatus::Exception,
        'BACKLOGINFULL' => CarrierStatus::Exception,
        'BACKLOGINFAIL' => CarrierStatus::Exception,
        'MISSORT' => CarrierStatus::Exception,
        'DESTROYED' => CarrierStatus::Exception,
        'LOST' => CarrierStatus::Exception,
        'DELETED' => CarrierStatus::Cancelled,
    ];

    public static function map(string $status): CarrierStatus
    {
        return self::MAP[strtoupper(trim($status))] ?? CarrierStatus::Unknown;
    }
}
