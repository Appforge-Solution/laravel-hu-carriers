<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Exceptions;

use Throwable;

/**
 * The carrier answered, but refused the request or answered with something
 * that could not be used.
 */
class CarrierException extends HuCarriersException
{
    /**
     * Final so the named constructors below can safely build `new static`
     * for subclasses such as ParcelNotFoundException.
     *
     * @param  array<string, mixed>  $context
     */
    final public function __construct(
        public readonly string $carrier,
        string $message,
        public readonly ?string $errorCode = null,
        public readonly ?int $httpStatus = null,
        public readonly ?string $responseBody = null,
        public readonly array $context = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct(sprintf('[%s] %s', $carrier, $message), 0, $previous);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public static function withCode(string $carrier, string $errorCode, string $message, array $context = []): static
    {
        return new static($carrier, $message, $errorCode, null, null, $context);
    }

    public static function http(string $carrier, string $operation, int $status, string $body): static
    {
        return new static($carrier, sprintf('%s answered HTTP %d', $operation, $status), (string) $status, $status, $body);
    }

    public static function invalidResponse(string $carrier, string $operation, ?string $body = null): static
    {
        return new static($carrier, sprintf('%s returned an unexpected response', $operation), 'invalid_response', null, $body);
    }
}
