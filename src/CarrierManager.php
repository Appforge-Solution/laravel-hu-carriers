<?php

declare(strict_types=1);

namespace AppForge\HuCarriers;

use AppForge\HuCarriers\Contracts\CarrierDriver;
use AppForge\HuCarriers\Enums\Carrier;
use AppForge\HuCarriers\Exceptions\ConfigurationException;
use AppForge\HuCarriers\Foxpost\FoxpostDriver;
use AppForge\HuCarriers\Gls\GlsDriver;
use AppForge\HuCarriers\Mpl\MplDriver;
use AppForge\HuCarriers\Packeta\PacketaDriver;
use AppForge\HuCarriers\Support\Arr;
use AppForge\HuCarriers\Support\ArrayCache;
use AppForge\HuCarriers\Support\Config;
use AppForge\HuCarriers\Support\GuardsSecrets;
use AppForge\HuCarriers\Support\SecretVault;
use Closure;
use GuzzleHttp\ClientInterface;
use JsonSerializable;
use Psr\SimpleCache\CacheInterface;
use SensitiveParameter;

/**
 * Builds and remembers carrier drivers from one settings array, shaped like
 * the array config/hu-carriers.php returns. Use it through the HuCarriers
 * facade in Laravel, or directly in plain PHP with your own settings array:
 *
 *     $carriers = new CarrierManager($settings);
 *     $carriers->gls()->track('123456789012');
 *     $carriers->gls('secondary')->createParcel($request);
 */
class CarrierManager implements JsonSerializable
{
    use GuardsSecrets;

    /** @var array<string, CarrierDriver> */
    private array $drivers = [];

    /** @var array<string, Closure(array<string, mixed>, ?ClientInterface, CacheInterface): CarrierDriver> */
    private array $extensions = [];

    private CacheInterface $cache;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        #[SensitiveParameter]
        array $config = [],
        private ?ClientInterface $http = null,
        ?CacheInterface $cache = null,
    ) {
        SecretVault::put($this, $config);
        $this->cache = $cache ?? new ArrayCache;
    }

    /**
     * Carriers and account names only: credentials never appear in dumps.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $carriers = [];

        foreach (array_keys($this->carriers()) as $carrier) {
            $carriers[(string) $carrier] = $this->accounts((string) $carrier);
        }

        return ['default' => $this->defaultCarrier(), 'carriers' => $carriers, 'credentials' => '[redacted]'];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    public function gls(?string $account = null): GlsDriver
    {
        /** @var GlsDriver */
        return $this->driver(Carrier::Gls, $account);
    }

    public function mpl(?string $account = null): MplDriver
    {
        /** @var MplDriver */
        return $this->driver(Carrier::Mpl, $account);
    }

    public function foxpost(?string $account = null): FoxpostDriver
    {
        /** @var FoxpostDriver */
        return $this->driver(Carrier::Foxpost, $account);
    }

    public function packeta(?string $account = null): PacketaDriver
    {
        /** @var PacketaDriver */
        return $this->driver(Carrier::Packeta, $account);
    }

    /**
     * A driver by name; the configured `default` carrier when none is given.
     */
    public function driver(Carrier|string|null $carrier = null, ?string $account = null): CarrierDriver
    {
        $name = $carrier instanceof Carrier ? $carrier->value : strtolower(trim($carrier ?? $this->defaultCarrier()));
        $account = $account === null || $account === '' || $account === 'default' ? null : $account;
        $key = $name.'@'.($account ?? 'default');

        return $this->drivers[$key] ??= $this->build($name, $account);
    }

    /**
     * Registers a custom carrier, which then resolves like a built-in one.
     *
     * @param  Closure(array<string, mixed>, ?ClientInterface, CacheInterface): CarrierDriver  $factory
     */
    public function extend(string $carrier, Closure $factory): static
    {
        $this->extensions[strtolower($carrier)] = $factory;
        $this->forgetDrivers();

        return $this;
    }

    /**
     * Use another Guzzle client for every driver built from now on, e.g. one
     * with a MockHandler in tests.
     */
    public function setHttpClient(?ClientInterface $http): static
    {
        $this->http = $http;
        $this->forgetDrivers();

        return $this;
    }

    public function setCache(CacheInterface $cache): static
    {
        $this->cache = $cache;
        $this->forgetDrivers();

        return $this;
    }

    public function forgetDrivers(): void
    {
        $this->drivers = [];
    }

    public function defaultCarrier(): string
    {
        $default = $this->settings()['default'] ?? 'gls';

        return is_string($default) && $default !== '' ? strtolower($default) : 'gls';
    }

    /**
     * The settings a driver is built from: the carrier's own settings, the
     * named account's settings over them, and the shared settings (timezone,
     * timeouts, default sender) underneath.
     *
     * @return array<string, mixed>
     */
    public function carrierConfig(string $carrier, ?string $account = null): array
    {
        $carriers = $this->carriers();
        $settings = is_array($carriers[$carrier] ?? null) ? $carriers[$carrier] : [];
        $accounts = is_array($settings['accounts'] ?? null) ? $settings['accounts'] : [];
        unset($settings['accounts']);

        if ($account !== null) {
            if (! is_array($accounts[$account] ?? null)) {
                throw ConfigurationException::unknownAccount($carrier, $account);
            }

            $settings = array_replace($settings, $accounts[$account]);
        }

        $shared = array_intersect_key($this->settings(), array_flip(['timezone', 'timeout', 'connect_timeout', 'retries', 'sender']));

        return Arr::stringKeyed(array_replace($shared, array_filter($settings, static fn (mixed $value): bool => $value !== null)));
    }

    /**
     * @return list<string>
     */
    public function accounts(string $carrier): array
    {
        $carriers = $this->carriers();
        $settings = is_array($carriers[$carrier] ?? null) ? $carriers[$carrier] : [];
        $accounts = is_array($settings['accounts'] ?? null) ? $settings['accounts'] : [];

        return ['default', ...array_map('strval', array_keys($accounts))];
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(): array
    {
        return SecretVault::get($this);
    }

    /**
     * The per-carrier settings: under `carriers`, or at the top level.
     *
     * @return array<array-key, mixed>
     */
    private function carriers(): array
    {
        $settings = $this->settings();

        if (is_array($settings['carriers'] ?? null)) {
            return $settings['carriers'];
        }

        return array_filter($settings, static fn (mixed $value, int|string $key): bool => is_array($value) && ! Config::isSecretKey((string) $key) && $key !== 'sender', ARRAY_FILTER_USE_BOTH);
    }

    private function build(string $carrier, ?string $account): CarrierDriver
    {
        $config = $this->carrierConfig($carrier, $account);

        if (isset($this->extensions[$carrier])) {
            return ($this->extensions[$carrier])($config, $this->http, $this->cache);
        }

        return match (Carrier::tryFrom($carrier)) {
            Carrier::Gls => new GlsDriver($config, $this->http, $this->cache),
            Carrier::Mpl => new MplDriver($config, $this->http, $this->cache),
            Carrier::Foxpost => new FoxpostDriver($config, $this->http, $this->cache),
            Carrier::Packeta => new PacketaDriver($config, $this->http, $this->cache),
            null => throw ConfigurationException::unknownCarrier($carrier),
        };
    }
}
