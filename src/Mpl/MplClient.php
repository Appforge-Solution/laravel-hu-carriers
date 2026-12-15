<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Mpl;

use AppForge\HuCarriers\Exceptions\CarrierException;
use AppForge\HuCarriers\Http\HttpResponse;
use AppForge\HuCarriers\Http\Transport;
use AppForge\HuCarriers\Support\Arr;
use AppForge\HuCarriers\Support\GuardsSecrets;
use AppForge\HuCarriers\Support\SecretVault;
use JsonSerializable;
use Psr\SimpleCache\CacheInterface;
use SensitiveParameter;

/**
 * Low-level gateway to the MPL API v2 (`/v2/mplapi`) and the tracking
 * product (`/v2/nyomkovetes`).
 *
 * OAuth2 client-credentials tokens are cached for the `expires_in` the
 * server returns, minus a minute. Every business call carries the
 * X-Accounting-Code header (vevőkód) and a fresh X-Request-ID. A 401 drops
 * the cached token and repeats the call once with a new one.
 *
 * @phpstan-import-type GuzzleOptions from Transport
 */
final class MplClient implements JsonSerializable
{
    use GuardsSecrets;

    public const PRODUCTION_HOST = 'https://core.api.posta.hu';

    public const SANDBOX_HOST = 'https://sandbox.api.posta.hu';

    public function __construct(
        private readonly Transport $transport,
        private readonly CacheInterface $cache,
        private readonly string $clientId,
        #[SensitiveParameter]
        string $clientSecret,
        private readonly string $accountingCode,
        private readonly string $host = self::SANDBOX_HOST,
    ) {
        SecretVault::put($this, ['clientSecret' => $clientSecret]);
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return [
            'clientId' => $this->clientId,
            'clientSecret' => '[redacted]',
            'accountingCode' => $this->accountingCode,
            'host' => $this->host(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    public function host(): string
    {
        return rtrim($this->host, '/');
    }

    public function apiUrl(string $path): string
    {
        return $this->host().'/v2/mplapi'.$path;
    }

    /**
     * @param  GuzzleOptions  $options  Guzzle request options
     */
    public function send(string $method, string $url, array $options = [], bool $idempotent = false): HttpResponse
    {
        $token = $this->token();
        $response = $this->transport->send($method, $url, $this->authorised($options, $token), $idempotent);

        if ($response->status === 401) {
            $this->forgetTokenIf($token);
            $response = $this->transport->send($method, $url, $this->authorised($options, $this->token()), $idempotent);
        }

        return $response;
    }

    /**
     * The decoded JSON body, or a CarrierException with MPL's own message.
     *
     * @return array<array-key, mixed>
     */
    public function decode(HttpResponse $response, string $operation): array
    {
        if (! $response->successful()) {
            $body = $response->json();
            $message = is_array($body)
                ? (Arr::nullableString($body, 'message') ?? Arr::nullableString($body, 'error_description') ?? Arr::nullableString($body, 'error') ?? Arr::nullableString($body, 'errors'))
                : null;

            throw new CarrierException(
                'mpl',
                sprintf('%s answered HTTP %d%s', $operation, $response->status, $message === null ? '' : ': '.$message),
                (string) $response->status,
                $response->status,
                $response->body,
                ['request_id' => $response->header('X-Request-ID')],
            );
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw CarrierException::invalidResponse('mpl', $operation, $response->body);
        }

        return $body;
    }

    public function token(): string
    {
        $key = $this->cacheKey();
        $cached = $this->cache->get($key);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $fetch = function () use ($key): string {
            $cached = $this->cache->get($key);

            if (is_string($cached) && $cached !== '') {
                return $cached;
            }

            $response = $this->transport->send('POST', $this->host().'/oauth2/token', [
                'auth' => [$this->clientId, SecretVault::string($this, 'clientSecret')],
                'form_params' => ['grant_type' => 'client_credentials'],
                'headers' => ['Accept' => 'application/json'],
            ]);

            if (! $response->successful()) {
                throw CarrierException::http('mpl', 'OAuth2 token request', $response->status, $response->body);
            }

            $body = $response->json();
            $token = is_array($body) ? Arr::string($body, 'access_token') : '';

            if ($token === '') {
                throw CarrierException::invalidResponse('mpl', 'OAuth2 token request (no access_token)');
            }

            $expiresIn = is_numeric($body['expires_in'] ?? null) ? max(0, (int) $body['expires_in']) : 1800;
            $ttl = self::tokenTtl($expiresIn);

            if ($ttl > 0) {
                $this->cache->set($key, $token, $ttl);
            }

            return $token;
        };

        // Use Laravel's atomic cache lock when available so concurrent workers do not stampede /oauth2/token.
        if (method_exists($this->cache, 'lock')) {
            $lock = $this->cache->lock($key.'.lock', 10);

            if (is_object($lock) && method_exists($lock, 'block')) {
                $lockedToken = $lock->block(10, $fetch);

                if (is_string($lockedToken)) {
                    return $lockedToken;
                }
            }
        }

        return $fetch();
    }

    public function forgetToken(): void
    {
        $this->cache->delete($this->cacheKey());
    }

    public function forgetTokenIf(string $expectedToken): void
    {
        $key = $this->cacheKey();

        if ($this->cache->get($key) === $expectedToken) {
            $this->cache->delete($key);
        }
    }

    /**
     * Token cache lifetime in seconds: subtracts a 60s safety margin without ever exceeding expires_in.
     */
    public static function tokenTtl(int $expiresInSeconds): int
    {
        if ($expiresInSeconds <= 0) {
            return 0;
        }

        return $expiresInSeconds > 60
            ? $expiresInSeconds - 60
            : max(1, intdiv($expiresInSeconds, 2));
    }

    private function cacheKey(): string
    {
        return 'hu-carriers.mpl.token.'.substr(hash('sha256', $this->host().'|'.$this->clientId), 0, 16);
    }

    /**
     * @param  GuzzleOptions  $options
     * @return GuzzleOptions
     */
    private function authorised(array $options, string $token): array
    {
        $headers = $options['headers'] ?? [];

        $options['headers'] = [
            'Accept' => 'application/json',
            ...$headers,
            'Authorization' => 'Bearer '.$token,
            'X-Accounting-Code' => $this->accountingCode,
            'X-Request-ID' => Arr::uuid(),
        ];

        return $options;
    }
}
