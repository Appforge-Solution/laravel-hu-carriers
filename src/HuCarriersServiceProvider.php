<?php

declare(strict_types=1);

namespace AppForge\HuCarriers;

use AppForge\HuCarriers\Support\Arr;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use LogicException;
use Psr\SimpleCache\CacheInterface;

final class HuCarriersServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/hu-carriers.php', 'hu-carriers');

        $this->app->singleton(CarrierManager::class, static function (Application $app): CarrierManager {
            $repository = $app->make('config');
            if (! $repository instanceof Repository) {
                throw new LogicException('The container "config" binding must implement '.Repository::class.'.');
            }

            $settings = $repository->get('hu-carriers', []);
            $config = Arr::stringKeyed(is_array($settings) ? $settings : []);
            $store = $config['cache_store'] ?? null;
            $factory = $app->make('cache');
            $cache = $factory instanceof CacheFactory
                ? $factory->store(is_string($store) && $store !== '' ? $store : null)
                : null;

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
