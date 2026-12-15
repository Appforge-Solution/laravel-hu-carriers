<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Exceptions;

final class UnsupportedOperationException extends HuCarriersException
{
    public static function make(string $carrier, string $operation): self
    {
        return new self(sprintf('%s does not support %s.', $carrier, $operation));
    }
}
