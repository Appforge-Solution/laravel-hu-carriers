<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Gls;

use AppForge\HuCarriers\Exceptions\CarrierException;
use AppForge\HuCarriers\Exceptions\ParcelNotFoundException;
use AppForge\HuCarriers\Http\Transport;
use AppForge\HuCarriers\Support\Arr;

/**
 * Low-level gateway to the MyGLS ParcelService JSON API
 * (`https://api[.test].mygls.hu/ParcelService.svc/json/{Method}`).
 *
 * Every request carries Username, the SHA-512 password byte array and
 * ClientNumberList.
 */
final class GlsClient
{
    public const PRODUCTION_URL = 'https://api.mygls.hu';

    public const SANDBOX_URL = 'https://api.test.mygls.hu';

    /** The identical request was accepted within the last few minutes. */
    public const ERROR_DUPLICATE_REQUEST = '31';

    /** "Parcel not found with current settings": a fresh label, or a parcel of another account. */
    public const ERROR_PARCEL_NOT_FOUND = '26';

    /** Read-only methods that are safe to repeat after a connection failure. */
    private const IDEMPOTENT = ['GetParcelStatuses', 'GetParcelList', 'GetPrintedLabels', 'GetPrintData'];

    public function __construct(
        private readonly GlsAccount $account,
        private readonly Transport $transport,
        private readonly string $baseUrl = self::SANDBOX_URL,
    ) {}

    public function account(): GlsAccount
    {
        return $this->account;
    }

    public function baseUrl(): string
    {
        return rtrim($this->baseUrl, '/');
    }

    /**
     * Calls a ParcelService method and returns the decoded body. The method's
     * error list (e.g. `PrintLabelsErrorList`) is not checked here; use
     * throwOnErrors() or errors().
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function call(string $method, array $payload): array
    {
        $response = $this->transport->send('POST', $this->baseUrl().'/ParcelService.svc/json/'.$method, [
            'json' => [
                'Username' => $this->account->username,
                'Password' => $this->account->passwordBytes(),
                'ClientNumberList' => [$this->account->clientNumber],
                ...$payload,
            ],
            'headers' => ['Accept' => 'application/json'],
        ], in_array($method, self::IDEMPOTENT, true));

        if (! $response->successful()) {
            throw CarrierException::http('gls', $method, $response->status, $response->body);
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw CarrierException::invalidResponse('gls', $method, $response->body);
        }

        /** @var array<string, mixed> $body */
        return $body;
    }

    /**
     * The entries of a response error list such as `PrintLabelsErrorList`.
     *
     * @param  array<string, mixed>  $body
     * @return list<array{code: string, description: string, parcel_ids: list<int>, client_references: list<string>}>
     */
    public function errors(array $body, string $key): array
    {
        $list = $body[$key] ?? null;

        if (is_array($list) && ! array_is_list($list)) {
            $list = [$list];
        }

        $errors = [];

        foreach (Arr::rows(is_array($list) ? $list : []) as $error) {
            $errors[] = [
                'code' => Arr::string($error, 'ErrorCode'),
                'description' => Arr::string($error, 'ErrorDescription'),
                'parcel_ids' => array_values(array_map('intval', array_filter(Arr::array($error, 'ParcelIdList'), 'is_numeric'))),
                'client_references' => array_values(array_filter(Arr::array($error, 'ClientReferenceList'), 'is_string')),
            ];
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public function throwOnErrors(array $body, string $key, string $method): void
    {
        $errors = $this->errors($body, $key);

        if ($errors === []) {
            return;
        }

        $first = $errors[0];
        $message = sprintf('%s: %s (ErrorCode %s)', $method, $first['description'] !== '' ? $first['description'] : 'refused', $first['code']);

        if ($first['code'] === self::ERROR_PARCEL_NOT_FOUND) {
            throw ParcelNotFoundException::withCode('gls', $first['code'], $message, ['errors' => $errors]);
        }

        throw CarrierException::withCode('gls', $first['code'], $message, ['errors' => $errors]);
    }

    /**
     * Converts a `Labels` byte array (or base64 string) into raw PDF/ZPL bytes.
     *
     * @param  array<string, mixed>  $body
     */
    public function bytes(array $body, string $key = 'Labels'): string
    {
        $bytes = $body[$key] ?? null;

        if (is_string($bytes)) {
            $decoded = base64_decode($bytes, true);

            return $decoded === false ? $bytes : $decoded;
        }

        if (! is_array($bytes)) {
            return '';
        }

        $chunks = '';

        foreach ($bytes as $byte) {
            if (is_int($byte)) {
                $chunks .= chr($byte & 0xFF);
            }
        }

        return $chunks;
    }
}
