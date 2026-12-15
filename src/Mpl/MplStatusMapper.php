<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Mpl;

use AppForge\HuCarriers\Enums\CarrierStatus;

/**
 * MPL tracking: the `c43` category (1-5) decides the coarse state and the
 * `c9` event text disambiguates inside a category: 1 accepting (data
 * received vs handed over), 3 transportation (in transit vs cannot be
 * delivered), 4 delivery (out for delivery vs ready for collection vs failed
 * attempt), 5 delivered (delivered vs returned to sender).
 *
 * COD settlement events ("UTALT - Elszámolási esemény") arrive after the
 * delivery in any category; they are Unknown so they never move the status.
 */
final class MplStatusMapper
{
    public static function map(string|int $category, ?string $description = null): CarrierStatus
    {
        $text = mb_strtolower(trim($description ?? ''));

        if (self::contains($text, ['utalt', 'elszámolási', 'elszamolasi', 'cash on delivery paid'])) {
            return CarrierStatus::Unknown;
        }

        return match (trim((string) $category)) {
            '1' => self::contains($text, ['in transit to post office', 'acceptance completed', 'felvétel', 'átvéve a feladótól', 'felvéve'])
                ? CarrierStatus::InTransit
                : CarrierStatus::LabelCreated,
            '2' => CarrierStatus::InTransit,
            '3' => self::transportation($text),
            '4' => self::delivery($text),
            '5' => self::contains($text, ['returned to sender', 'visszaküld', 'feladónak vissza', 'visszakézbesít'])
                ? CarrierStatus::Returned
                : CarrierStatus::Delivered,
            default => CarrierStatus::Unknown,
        };
    }

    private static function transportation(string $text): CarrierStatus
    {
        if (! self::contains($text, ['cannot be delivered', 'nem kézbesíthető', 'sikertelen'])) {
            return CarrierStatus::InTransit;
        }

        return self::contains($text, ['storage', 'őrz', 'tárol']) ? CarrierStatus::Exception : CarrierStatus::Returned;
    }

    private static function delivery(string $text): CarrierStatus
    {
        if (self::contains($text, ['unsuccessful', 'sikertelen'])) {
            return CarrierStatus::Exception;
        }

        if (self::contains($text, ['collection', 'available', 'ready for pick', 'átvehető', 'érkezett'])) {
            return CarrierStatus::ReadyForPickup;
        }

        return CarrierStatus::OutForDelivery;
    }

    /**
     * @param  list<string>  $needles
     */
    private static function contains(string $text, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($text, $needle)) {
                return true;
            }
        }

        return false;
    }
}
