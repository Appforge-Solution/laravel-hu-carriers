<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Http;

use AppForge\HuCarriers\Exceptions\ConnectionException;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\RequestOptions;

/**
 * The single place HTTP leaves the package. Every call has a timeout, never
 * throws on an HTTP error status (drivers turn those into CarrierException
 * with the carrier's own message), and retries a connection failure only
 * for calls the caller marks as safe to repeat.
 *
 * @internal
 */
final class Transport
{
    private readonly ClientInterface $client;

    public function __construct(
        private readonly string $carrier,
        ?ClientInterface $client = null,
        private readonly float $timeout = 15.0,
        private readonly float $connectTimeout = 5.0,
        private readonly int $retries = 1,
    ) {
        $this->client = $client ?? new Client;
    }

    /**
     * @param  array<string, mixed>  $options  Guzzle request options
     */
    public function send(string $method, string $url, array $options = [], bool $idempotent = false): HttpResponse
    {
        $options = [
            RequestOptions::TIMEOUT => $this->timeout,
            RequestOptions::CONNECT_TIMEOUT => $this->connectTimeout,
            RequestOptions::HTTP_ERRORS => false,
            ...$options,
        ];

        $attempts = $idempotent ? 1 + max(0, $this->retries) : 1;

        for ($attempt = 1; ; $attempt++) {
            try {
                $response = $this->client->request($method, $url, $options);

                return new HttpResponse(
                    $response->getStatusCode(),
                    (string) $response->getBody(),
                    $response->getHeaders(),
                );
            } catch (RequestException $exception) {
                $response = $exception->getResponse();

                if ($response !== null) {
                    return new HttpResponse($response->getStatusCode(), (string) $response->getBody(), $response->getHeaders());
                }

                if ($attempt >= $attempts) {
                    throw $this->connectionFailed($method, $url, $exception);
                }
            } catch (GuzzleException $exception) {
                if ($attempt >= $attempts) {
                    throw $this->connectionFailed($method, $url, $exception);
                }
            }

            usleep(200_000 * $attempt);
        }
    }

    private function connectionFailed(string $method, string $url, GuzzleException $exception): ConnectionException
    {
        $host = parse_url($url, PHP_URL_HOST);
        $message = self::redactUrls($exception->getMessage());

        return new ConnectionException(
            sprintf('[%s] %s %s could not be completed: %s', $this->carrier, $method, is_string($host) ? $host : 'endpoint', $message),
            0,
            null,
        );
    }

    /**
     * Strips URL paths, credentials and query strings from transport error messages so embedded API keys never leak.
     */
    private static function redactUrls(string $message): string
    {
        return preg_replace_callback(
            '#https?://[^\s"\'<>]+#i',
            static function (array $match): string {
                $parts = parse_url($match[0]);

                if (! is_array($parts) || ! isset($parts['host'])) {
                    return '[redacted-url]';
                }

                $scheme = $parts['scheme'] ?? 'https';
                $port = isset($parts['port']) ? ':'.$parts['port'] : '';

                return sprintf('%s://%s%s/[redacted]', $scheme, $parts['host'], $port);
            },
            $message,
        ) ?? $message;
    }
}
