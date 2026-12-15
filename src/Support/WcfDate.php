<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Support;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;

/**
 * WCF JSON dates as MyGLS sends and expects them: `/Date(1598911199000)/`,
 * optionally with a `+0100` offset suffix and JSON-escaped slashes
 * (`\/Date(...)\/`). The number is always milliseconds since the Unix
 * epoch in UTC; the suffix only says which zone the sender was in.
 */
final class WcfDate
{
    private const PATTERN = '#^\\\\?/Date\((-?\d+)([+-]\d{4})?\)\\\\?/$#';

    public static function encode(DateTimeInterface $date): string
    {
        return sprintf('/Date(%d)/', (int) $date->format('U') * 1000 + intdiv((int) $date->format('u'), 1000));
    }

    /**
     * The date in $timezone (default Europe/Budapest), or null when the value
     * is empty or not a date. Plain ISO-8601 strings are accepted too.
     */
    public static function decode(mixed $value, DateTimeZone|string $timezone = 'Europe/Budapest'): ?DateTimeImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $zone = $timezone instanceof DateTimeZone ? $timezone : new DateTimeZone($timezone);
        $value = trim($value);

        if (preg_match(self::PATTERN, $value, $matches) === 1) {
            $milliseconds = (int) $matches[1];
            $seconds = intdiv($milliseconds, 1000);
            $remainder = $milliseconds % 1000;

            if ($remainder < 0) {
                $seconds--;
                $remainder += 1000;
            }

            $date = DateTimeImmutable::createFromFormat('U.u', sprintf('%d.%06d', $seconds, $remainder * 1000), new DateTimeZone('UTC'));

            return $date === false ? null : $date->setTimezone($zone);
        }

        if (str_contains($value, 'Date(')) {
            return null;
        }

        try {
            return (new DateTimeImmutable($value, $zone))->setTimezone($zone);
        } catch (Exception) {
            return null;
        }
    }

    public static function isWcfDate(mixed $value): bool
    {
        return is_string($value) && preg_match(self::PATTERN, trim($value)) === 1;
    }
}
