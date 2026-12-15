<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Exceptions;

/**
 * The request was refused before it reached the carrier: a required field is
 * missing or a value is outside what the carrier accepts.
 */
class InvalidRequestException extends HuCarriersException
{
    public static function because(string $carrier, string $reason): static
    {
        /** @phpstan-ignore new.static */
        return new static(sprintf('%s: %s', $carrier, $reason));
    }
}
