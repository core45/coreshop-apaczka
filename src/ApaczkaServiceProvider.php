<?php

declare(strict_types=1);

namespace Core45\Apaczka;

use Core45\Apaczka\Console\ResolveSendCommand;
use Core45\Apaczka\Console\SyncPointsCommand;
use Core45\Apaczka\Console\SyncServicesCommand;
use Core45\Apaczka\Filament\ApaczkaPlugin;
use Core45\Apaczka\Handlers\HandlerRegistrar;
use Core45\Apaczka\Livewire\ApaczkaPointPicker;
use Core45\Apaczka\Pricing\ApaczkaPriceQuoter;
use Core45\Shipping\ShippingHandlerRegistry;
use Filament\Panel;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

final class ApaczkaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/apaczka.php', 'apaczka');

        // Scoped: the quote time budget belongs to one request or job (reset under Octane and queues).
        $this->app->scoped(ApaczkaPriceQuoter::class);

        // register(), not boot(): Filament builds its panels during FilamentServiceProvider::boot(),
        // so the callback must exist before any provider boots (same as coreshop-inpost).
        Panel::configureUsing(static function (Panel $panel): void {
            if ($panel->getId() === config('apaczka.filament.panel_id', 'admin')) {
                $panel->plugin(ApaczkaPlugin::make());
            }
        });
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'apaczka');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'apaczka');
        Livewire::component(ApaczkaPointPicker::NAME, ApaczkaPointPicker::class);

        if ($this->app->runningInConsole()) {
            $this->commands([SyncServicesCommand::class, SyncPointsCommand::class, ResolveSendCommand::class]);
        }

        // Handlers are registered in boot(), never register(): see ShippingHandlerRegistry.
        (new HandlerRegistrar)->register($this->app->make(ShippingHandlerRegistry::class));
    }
}
