<?php

declare(strict_types=1);

namespace Core45\Apaczka;

use Core45\Apaczka\Console\SyncPointsCommand;
use Core45\Apaczka\Console\SyncServicesCommand;
use Core45\Apaczka\Handlers\HandlerRegistrar;
use Core45\Shipping\ShippingHandlerRegistry;
use Illuminate\Support\ServiceProvider;

final class ApaczkaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/apaczka.php', 'apaczka');
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'apaczka');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([SyncServicesCommand::class, SyncPointsCommand::class]);
        }

        // Handlers are registered in boot(), never register(): see ShippingHandlerRegistry.
        (new HandlerRegistrar)->register($this->app->make(ShippingHandlerRegistry::class));
    }
}
