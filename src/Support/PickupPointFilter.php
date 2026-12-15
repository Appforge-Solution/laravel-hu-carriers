<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Support;

use AppForge\HuCarriers\Data\PickupPoint;
use AppForge\HuCarriers\Enums\PickupPointType;

/**
 * Applies the common pickupPoints() filters to a carrier's full list.
 *
 * @internal
 */
final class PickupPointFilter
{
    /**
     * @param  array<string, mixed>  $filters
     */
    public static function country(array $filters): string
    {
        $country = $filters['country'] ?? 'HU';

        return is_string($country) && $country !== '' ? strtoupper($country) : 'HU';
    }

    /**
     * @param  iterable<PickupPoint>  $points
     * @param  array<string, mixed>  $filters
     * @return list<PickupPoint>
     */
    public static function apply(iterable $points, array $filters): array
    {
        $country = self::country($filters);
        $city = self::lower($filters['city'] ?? null);
        $postcode = is_scalar($filters['postcode'] ?? null) ? trim((string) $filters['postcode']) : '';
        $search = self::lower($filters['search'] ?? null);
        $activeOnly = ($filters['active_only'] ?? true) !== false;
        $limit = is_numeric($filters['limit'] ?? null) ? max(0, (int) $filters['limit']) : 0;
        $type = $filters['type'] ?? null;
        $type = match (true) {
            $type instanceof PickupPointType => $type,
            is_string($type) => PickupPointType::tryFrom($type),
            default => null,
        };

        $result = [];

        foreach ($points as $point) {
            if (strtoupper($point->country) !== $country) {
                continue;
            }

            if ($activeOnly && ! $point->active) {
                continue;
            }

            if ($type !== null && $point->type !== $type) {
                continue;
            }

            if ($city !== '' && mb_strtolower($point->city) !== $city) {
                continue;
            }

            if ($postcode !== '' && ! str_starts_with($point->postcode, $postcode)) {
                continue;
            }

            if ($search !== '' && ! str_contains(mb_strtolower($point->name.' '.$point->city.' '.$point->street.' '.$point->id), $search)) {
                continue;
            }

            $result[] = $point;

            if ($limit > 0 && count($result) >= $limit) {
                break;
            }
        }

        return $result;
    }

    private static function lower(mixed $value): string
    {
        return is_string($value) ? mb_strtolower(trim($value)) : '';
    }
}
