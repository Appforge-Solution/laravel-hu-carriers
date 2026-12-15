<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Facades;

use AppForge\HuCarriers\CarrierManager;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \AppForge\HuCarriers\Gls\GlsDriver gls(?string $account = null)
 * @method static \AppForge\HuCarriers\Mpl\MplDriver mpl(?string $account = null)
 * @method static \AppForge\HuCarriers\Foxpost\FoxpostDriver foxpost(?string $account = null)
 * @method static \AppForge\HuCarriers\Packeta\PacketaDriver packeta(?string $account = null)
 * @method static \AppForge\HuCarriers\Contracts\CarrierDriver driver(\AppForge\HuCarriers\Enums\Carrier|string|null $carrier = null, ?string $account = null)
 * @method static CarrierManager extend(string $carrier, \Closure $factory)
 * @method static CarrierManager setHttpClient(?\GuzzleHttp\ClientInterface $http)
 * @method static array<string, mixed> carrierConfig(string $carrier, ?string $account = null)
 * @method static list<string> accounts(string $carrier)
 * @method static string defaultCarrier()
 *
 * @see CarrierManager
 */
final class HuCarriers extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return CarrierManager::class;
    }
}
