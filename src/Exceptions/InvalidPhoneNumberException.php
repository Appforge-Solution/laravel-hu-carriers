<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Exceptions;

final class InvalidPhoneNumberException extends InvalidRequestException
{
    public function __construct(public readonly string $phone, string $message = '')
    {
        parent::__construct($message !== '' ? $message : sprintf('"%s" is not a valid Hungarian phone number.', $phone));
    }

    public static function notMobile(string $phone): self
    {
        return new self($phone, sprintf('"%s" is not a Hungarian mobile number (+36 20/30/31/50/51/70).', $phone));
    }
}
