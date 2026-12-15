<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Support;

use AppForge\HuCarriers\Contracts\CarrierDriver;
use AppForge\HuCarriers\Data\Address;
use AppForge\HuCarriers\Data\ParcelRequest;
use AppForge\HuCarriers\Data\ParcelResult;
use AppForge\HuCarriers\Exceptions\InvalidRequestException;
use AppForge\HuCarriers\Http\Transport;
use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\ClientInterface;
use JsonSerializable;
use Psr\SimpleCache\CacheInterface;

/**
 * Shared plumbing of the four drivers. Every driver can be built directly
 * from a plain settings array:
 *
 *     $gls = new GlsDriver(['username' => '...', 'password' => '...', 'client_number' => 12345]);
 */
abstract class AbstractDriver implements CarrierDriver, JsonSerializable
{
    use GuardsSecrets;

    protected readonly Config $config;

    protected readonly Transport $transport;

    protected readonly CacheInterface $cache;

    /**
     * @param  array<string, mixed>|Config  $config  the carrier's settings (see config/hu-carriers.php)
     * @param  ClientInterface|null  $http  a Guzzle client, e.g. one with a MockHandler in tests
     * @param  CacheInterface|null  $cache  any PSR-16 cache (Laravel's cache store works); in-memory by default
     */
    public function __construct(array|Config $config = [], ?ClientInterface $http = null, ?CacheInterface $cache = null)
    {
        $this->config = $config instanceof Config ? $config : new Config($this->carrier()->value, $config);
        $this->cache = $cache ?? new ArrayCache;
        $this->transport = new Transport(
            $this->carrier()->value,
            $http,
            $this->config->float('timeout', 15.0),
            $this->config->float('connect_timeout', 5.0),
            $this->config->int('retries', 1),
        );
    }

    public function config(): Config
    {
        return $this->config;
    }

    /**
     * Drivers never show their credentials in dumps: the settings appear redacted.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['carrier' => $this->name(), 'config' => $this->config->redacted()];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    protected function name(): string
    {
        return $this->carrier()->value;
    }

    protected function timezone(): DateTimeZone
    {
        return new DateTimeZone($this->config->string('timezone', 'Europe/Budapest'));
    }

    protected function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', $this->timezone());
    }

    /**
     * The request's sender, or the default `sender` from the settings.
     */
    protected function sender(ParcelRequest $request): Address
    {
        $default = Arr::stringKeyed($this->config->array('sender'));
        $fallback = Arr::string($default, 'name') === '' ? null : Address::fromArray($default);

        return $request->senderOr($fallback)
            ?? throw InvalidRequestException::because($this->name(), 'the parcel needs a sender: call ->sender() or set a default sender in config/hu-carriers.php.');
    }

    /**
     * Downloads the label when the request asked for it and the carrier did
     * not return one with the parcel.
     */
    protected function attachLabel(ParcelRequest $request, ParcelResult $result): ParcelResult
    {
        if (! $request->wantsLabel() || $result->hasLabel()) {
            return $result;
        }

        return new ParcelResult(
            carrier: $result->carrier,
            trackingNumber: $result->trackingNumber,
            parcelId: $result->parcelId,
            trackingNumbers: $result->trackingNumbers,
            parcelIds: $result->parcelIds,
            label: $this->getLabel($result->reference(), $request->getLabelFormat()),
            raw: $result->raw,
        );
    }

    /**
     * Shortens a single-line note to $max characters.
     */
    protected static function truncate(?string $text, int $max): ?string
    {
        if ($text === null) {
            return null;
        }

        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        if ($text === '') {
            return null;
        }

        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)).'…' : $text;
    }
}
