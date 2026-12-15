<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Support;

/**
 * Small typed readers for decoded carrier payloads.
 *
 * @internal
 */
final class Arr
{
    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function string(array $data, string|int $key, string $default = ''): string
    {
        $value = $data[$key] ?? null;

        return is_scalar($value) && ! is_bool($value) ? trim((string) $value) : $default;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function nullableString(array $data, string|int $key): ?string
    {
        $value = self::string($data, $key);

        return $value === '' ? null : $value;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function array(array $data, string|int $key): array
    {
        $value = $data[$key] ?? null;

        return is_array($value) ? $value : [];
    }

    /**
     * The string-keyed entries of an array, e.g. a decoded JSON object or a
     * settings array; integer keys are dropped.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>
     */
    public static function stringKeyed(array $data): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * Array values that are themselves arrays.
     *
     * @param  array<array-key, mixed>  $data
     * @return list<array<array-key, mixed>>
     */
    public static function rows(array $data): array
    {
        return array_values(array_filter($data, 'is_array'));
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function float(array $data, string|int $key): ?float
    {
        $value = $data[$key] ?? null;

        if (is_string($value)) {
            $value = str_replace(',', '.', trim($value));
        }

        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function bool(array $data, string|int $key): ?bool
    {
        $value = $data[$key] ?? null;

        return match (true) {
            is_bool($value) => $value,
            $value === 1, $value === '1', $value === 'true' => true,
            $value === 0, $value === '0', $value === 'false' => false,
            default => null,
        };
    }

    /**
     * A v4 UUID for request correlation headers.
     */
    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
