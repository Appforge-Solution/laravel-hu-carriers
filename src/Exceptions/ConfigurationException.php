<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Exceptions;

final class ConfigurationException extends HuCarriersException
{
    public static function missing(string $carrier, string $key): self
    {
        return new self(sprintf('The %s carrier needs the "%s" setting. Add it to config/hu-carriers.php or your .env file.', $carrier, $key));
    }

    public static function unknownCarrier(string $carrier): self
    {
        return new self(sprintf('Unknown carrier "%s". Available carriers: gls, mpl, foxpost, packeta.', $carrier));
    }

    public static function unknownAccount(string $carrier, string $account): self
    {
        return new self(sprintf('The %s carrier has no account named "%s" under accounts in config/hu-carriers.php.', $carrier, $account));
    }
}
