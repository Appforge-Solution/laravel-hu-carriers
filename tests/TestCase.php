<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Tests;

use AppForge\HuCarriers\Data\Address;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase as BaseTestCase;
use Psr\Http\Message\RequestInterface;
use Throwable;

abstract class TestCase extends BaseTestCase
{
    use ReadsPayloads;

    /** @var list<RequestInterface> every request sent, failed ones included */
    protected array $requests = [];

    protected MockHandler $mock;

    /**
     * A Guzzle client that answers from the queue and records every request.
     */
    protected function http(Response|Throwable ...$queue): Client
    {
        $this->requests = [];
        $this->mock = new MockHandler(array_values($queue));
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::tap(function (RequestInterface $request): void {
            $this->requests[] = $request;
        }));

        return new Client(['handler' => $stack]);
    }

    /**
     * @param  array<array-key, mixed>|string  $body
     * @param  array<string, string>  $headers
     */
    protected static function json(array|string $body, int $status = 200, array $headers = []): Response
    {
        return new Response($status, ['Content-Type' => 'application/json', ...$headers], is_string($body) ? $body : (string) json_encode($body));
    }

    protected static function xml(string $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'text/xml'], $body);
    }

    protected static function pdf(string $body = "%PDF-1.4\n%%EOF"): Response
    {
        return new Response(200, ['Content-Type' => 'application/pdf'], $body);
    }

    protected static function connectionFailure(): ConnectException
    {
        return new ConnectException('Connection refused', new Request('GET', 'https://example.com'));
    }

    protected function request(int $index): RequestInterface
    {
        $this->assertArrayHasKey($index, $this->requests, sprintf('No request #%d was sent.', $index));

        return $this->requests[$index];
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function requestJson(int $index): array
    {
        $decoded = json_decode((string) $this->request($index)->getBody(), true);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    protected function requestCount(): int
    {
        return count($this->requests);
    }

    protected static function fixture(string $name): string
    {
        $contents = file_get_contents(__DIR__.'/Fixtures/'.$name);
        self::assertIsString($contents);

        return $contents;
    }

    protected static function sender(): Address
    {
        return Address::make('Example Kft.', '1054', 'Budapest', 'Szabadság tér 7.', 'HU', '+36 1 234 5678', 'shop@example.com');
    }

    protected static function recipient(): Address
    {
        return Address::make('Kovács Péter', '1117', 'Budapest', 'Infopark sétány 1.', 'HU', '06 30 123 4567', 'peter@example.com');
    }
}
