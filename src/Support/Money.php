<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Support;

use AppForge\HuCarriers\Exceptions\InvalidRequestException;

/**
 * Strict validation of COD and declared amounts. An amount is never rounded:
 * a value with more decimals than the currency has (fractional forints,
 * 19.955 EUR), a negative value, NAN or INF is refused.
 *
 * @internal
 */
final class Money
{
    /**
     * How many decimals the currency allows on a parcel. Forints are whole.
     */
    public static function decimals(string $currency): int
    {
        return strtoupper(trim($currency)) === 'HUF' ? 0 : 2;
    }

    /**
     * @param  int|float|string  $amount  a number or a numeric string such as "19990" or "19.95"
     * @param  int|null  $decimals  the allowed decimals; null uses the currency's own
     */
    public static function amount(int|float|string $amount, string $currency, string $what, ?int $decimals = null): float
    {
        $currency = strtoupper(trim($currency));
        $decimals ??= self::decimals($currency);

        if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw new InvalidRequestException(sprintf('The %s currency must be a three-letter ISO code.', $what));
        }

        if (is_string($amount)) {
            $amount = trim($amount);

            if (preg_match('/^(?:0|[1-9][0-9]*)(?:\.([0-9]+))?$/D', $amount, $match) !== 1) {
                throw new InvalidRequestException(sprintf('The %s must be a non-negative decimal number, "%s" given.', $what, $amount));
            }

            if (strlen(rtrim($match[1] ?? '', '0')) > $decimals) {
                throw self::precision($what, $amount, $currency, $decimals);
            }

            return (float) $amount;
        }

        if (is_int($amount)) {
            if ($amount < 0) {
                throw new InvalidRequestException(sprintf('The %s cannot be negative.', $what));
            }

            return (float) $amount;
        }

        if (! is_finite($amount)) {
            throw new InvalidRequestException(sprintf('The %s must be a finite number.', $what));
        }

        if ($amount < 0) {
            throw new InvalidRequestException(sprintf('The %s cannot be negative.', $what));
        }

        for ($places = 0; $places <= $decimals; $places++) {
            if ((float) sprintf('%.'.$places.'F', $amount) === $amount) {
                return $amount;
            }
        }

        throw self::precision($what, var_export($amount, true), $currency, $decimals);
    }

    /**
     * A validated whole-forint amount for carriers whose API takes integers.
     */
    public static function wholeForints(float $amount, string $carrier, string $what): int
    {
        if (! is_finite($amount) || $amount < 0 || floor($amount) !== $amount || $amount > PHP_INT_MAX) {
            throw InvalidRequestException::because($carrier, sprintf('the %s must be whole forints, %s given.', $what, var_export($amount, true)));
        }

        return (int) $amount;
    }

    private static function precision(string $what, string $amount, string $currency, int $decimals): InvalidRequestException
    {
        return new InvalidRequestException($decimals === 0
            ? sprintf('The %s must be whole %s, %s given (no rounding is applied).', $what, $currency === 'HUF' ? 'forints' : $currency, $amount)
            : sprintf('The %s allows at most %d decimals in %s, %s given (no rounding is applied).', $what, $decimals, $currency, $amount));
    }
}
