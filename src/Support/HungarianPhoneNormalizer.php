<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Support;

use AppForge\HuCarriers\Exceptions\InvalidPhoneNumberException;

/**
 * Turns the ways people type a Hungarian phone number ("06 30 123 4567",
 * "0036-30/123-45-67", "+36 (30) 1234567", "301234567") into E.164
 * (`+36301234567`).
 *
 * Carriers differ in what they accept: Foxpost only takes mobile numbers in
 * `+36` form and refuses `06…`, GLS refuses separators in a ParcelShop
 * recipient's number because it sends an SMS to it.
 */
final class HungarianPhoneNormalizer
{
    /** Mobile network prefixes (20 Yettel, 30 Magyar Telekom, 31 and 50 MVM/Digi, 51, 70 One). */
    public const MOBILE_PREFIXES = ['20', '30', '31', '50', '51', '70'];

    /**
     * Any Hungarian number (mobile or landline) in `+36…` form.
     *
     * @throws InvalidPhoneNumberException
     */
    public static function normalize(string $phone): string
    {
        $digits = self::toInternational($phone);

        if (preg_match('/^\+36(1\d{7}|\d{8,9})$/', $digits) !== 1) {
            throw new InvalidPhoneNumberException($phone);
        }

        if (preg_match('/^\+36(20|30|31|50|51|70)/', $digits) === 1 && strlen($digits) !== 12) {
            throw new InvalidPhoneNumberException($phone);
        }

        return $digits;
    }

    /**
     * A Hungarian mobile number in `+36…` form, the only kind Foxpost accepts.
     *
     * @throws InvalidPhoneNumberException
     */
    public static function normalizeMobile(string $phone): string
    {
        $digits = self::toInternational($phone);

        if (preg_match('/^\+36(20|30|31|50|51|70)\d{7}$/', $digits) !== 1) {
            throw InvalidPhoneNumberException::notMobile($phone);
        }

        return $digits;
    }

    public static function isValid(string $phone): bool
    {
        try {
            self::normalize($phone);

            return true;
        } catch (InvalidPhoneNumberException) {
            return false;
        }
    }

    public static function isMobile(string $phone): bool
    {
        try {
            self::normalizeMobile($phone);

            return true;
        } catch (InvalidPhoneNumberException) {
            return false;
        }
    }

    /**
     * The normalised number when it is Hungarian, otherwise the input with
     * every separator stripped and a leading `+` kept. Never throws, so it is
     * safe for foreign recipients.
     */
    public static function clean(string $phone): string
    {
        $phone = trim($phone);

        if ($phone === '') {
            return '';
        }

        try {
            return self::normalize($phone);
        } catch (InvalidPhoneNumberException) {
            $digits = preg_replace('/\D+/', '', $phone) ?? '';

            return (str_starts_with($phone, '+') || str_starts_with($phone, '00')) && $digits !== ''
                ? '+'.ltrim(str_starts_with($phone, '00') ? substr($digits, 2) : $digits, '+')
                : $digits;
        }
    }

    private static function toInternational(string $phone): string
    {
        $digits = preg_replace('/[^\d+]/', '', trim($phone)) ?? '';
        $digits = ($digits !== '' && $digits[0] === '+') ? '+'.str_replace('+', '', substr($digits, 1)) : str_replace('+', '', $digits);

        return match (true) {
            str_starts_with($digits, '+') => $digits,
            str_starts_with($digits, '0036') => '+36'.substr($digits, 4),
            str_starts_with($digits, '06') => '+36'.substr($digits, 2),
            str_starts_with($digits, '36') && strlen($digits) >= 10 => '+'.$digits,
            strlen($digits) === 9 || strlen($digits) === 8 => '+36'.$digits,
            default => $digits,
        };
    }
}
