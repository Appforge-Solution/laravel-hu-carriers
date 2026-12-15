<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Support;

/**
 * Splits a Hungarian street line into street, primary house number, and optional floor/door info.
 *
 * MyGLS expects the house number in `HouseNumber` and any floor, building or door
 * detail separately in `HouseNumberInfo`, and refuses a parcel whose house number
 * holds no digit (ErrorCode 23). Checkout forms and browser autofill usually put
 * the whole "Váci utca 12. 3/14." into the street field.
 *
 * A street that merely contains a number ("56-osok tere", "Október 6. tér") is
 * left alone. Nothing is dropped, so the label still prints every detail.
 */
final class GlsStreetSplitter
{
    /** A longer tail than this stays in the street. */
    public const MAX_HOUSE_NUMBER_LENGTH = 32;

    /** Floor, door and building words that may follow a house number, with their accent-free spellings. */
    private const UNIT_WORDS = [
        'sz', 'szám', 'szam', 'fsz', 'fszt', 'földszint', 'foldszint', 'mfsz', 'mfszt',
        'magasföldszint', 'magasfoldszint', 'félemelet', 'felemelet', 'em', 'emelet',
        'ajtó', 'ajto', 'lph', 'lh', 'lépcsőház', 'lepcsohaz', 'ép', 'ep', 'épület',
        'epulet', 'tt', 'tetőtér', 'tetoter',
    ];

    /**
     * The street, primary house number, and optional floor/door info it ends in, or null when it ends in none.
     *
     * @return array{street: string, house_number: string, house_number_info: string}|null
     */
    public static function split(string $street): ?array
    {
        if (! mb_check_encoding($street, 'UTF-8')) {
            return null;
        }

        $tokens = preg_split('/\s+/u', trim($street), -1, PREG_SPLIT_NO_EMPTY);

        if (! is_array($tokens) || count($tokens) < 2) {
            return null;
        }

        $end = count($tokens);
        $start = $end;

        while ($start > 0 && self::numberLike($tokens[$start - 1])) {
            $start--;
        }

        while ($start < $end && preg_match('/^\d/u', $tokens[$start]) !== 1) {
            $start++;
        }

        if ($start === 0 || $start === $end) {
            return null;
        }

        $name = rtrim(implode(' ', array_slice($tokens, 0, $start)), ' ,;');
        $tail = implode(' ', array_slice($tokens, $start));

        if ($name === '' || preg_match('/\p{L}/u', $name) !== 1 || mb_strlen($tail) > self::MAX_HOUSE_NUMBER_LENGTH) {
            return null;
        }

        [$houseNumber, $houseNumberInfo] = self::separateInfo($tail);

        return [
            'street' => $name,
            'house_number' => $houseNumber,
            'house_number_info' => $houseNumberInfo,
        ];
    }

    /**
     * The street, house number and floor/door info GLS should get for what was typed:
     *
     * - a house number holding a digit is kept (and any trailing floor/door detail is split into house_number_info);
     * - an empty house number is split out of the street;
     * - a house number without a digit next to a street that has one (the
     *   two fields swapped, "Mártírok útja" / "14.") is swapped back.
     *
     * @return array{street: string, house_number: string, house_number_info: string}
     */
    public static function resolve(string $street, ?string $houseNumber = null): array
    {
        $street = trim($street);
        $houseNumber = trim($houseNumber ?? '');

        if (self::holdsDigit($houseNumber)) {
            [$number, $info] = self::separateInfo($houseNumber);

            return ['street' => $street, 'house_number' => $number, 'house_number_info' => $info];
        }

        if ($houseNumber === '') {
            return self::split($street) ?? ['street' => $street, 'house_number' => '', 'house_number_info' => ''];
        }

        if (self::holdsDigit($street)) {
            [$number, $info] = self::separateInfo($street);

            return ['street' => $houseNumber, 'house_number' => $number, 'house_number_info' => $info];
        }

        return ['street' => $street, 'house_number' => $houseNumber, 'house_number_info' => ''];
    }

    public static function holdsDigit(string $value): bool
    {
        return preg_match('/\d/', $value) === 1;
    }

    /**
     * Separates the primary house number ("5", "1/A", "1-3") from trailing floor/door info ("2/7", "2. em. 7.").
     *
     * @return array{0: string, 1: string}
     */
    private static function separateInfo(string $tail): array
    {
        $tail = trim($tail);

        if (preg_match('/^(\d+(?:[-–]\d+)?(?:\/[A-Za-z0-9]+)?[A-Za-z]?)\.?(?:\s+(.+))?$/u', $tail, $matches) === 1) {
            return [$matches[1], trim($matches[2] ?? '')];
        }

        return [$tail, ''];
    }

    private static function numberLike(string $token): bool
    {
        if (preg_match('/\d/u', $token) === 1 || preg_match('#^[/.,\-]+$#u', $token) === 1) {
            return true;
        }

        if (preg_match('/^[IVXL]{1,5}\.,?$/ui', $token) === 1) {
            return true;
        }

        $word = mb_strtolower(rtrim($token, '.,'));

        return preg_match('/^\p{L}$/u', $word) === 1 || in_array($word, self::UNIT_WORDS, true);
    }
}
