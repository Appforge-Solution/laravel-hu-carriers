<?php

declare(strict_types=1);

namespace AppForge\HuCarriers;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Psr\SimpleCache\CacheInterface;

final class HuCarriersServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/hu-carriers.php', 'hu-carriers');

        $this->app->singleton(CarrierManager::class, static function (Application $app): CarrierManager {
            /** @var array<string, mixed> $config */
            $config = (array) $app->make('config')->get('hu-carriers', []);
            $store = $config['cache_store'] ?? null;
            $cache = $app->make('cache')->store(is_string($store) && $store !== '' ? $store : null);

            return new CarrierManager($config, null, $cache instanceof CacheInterface ? $cache : null);
        });

        $this->app->alias(CarrierManager::class, 'hu-carriers');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/hu-carriers.php' => $this->app->configPath('hu-carriers.php'),
            ], 'hu-carriers-config');
        }
    }
}
