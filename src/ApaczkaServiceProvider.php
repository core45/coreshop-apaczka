<?php

declare(strict_types=1);

namespace Core45\Apaczka;

use Core45\Apaczka\Api\ApaczkaClient;
use Core45\Apaczka\Console\RefreshShipmentsCommand;
use Core45\Apaczka\Console\ResolveSendCommand;
use Core45\Apaczka\Console\SyncPointsCommand;
use Core45\Apaczka\Console\SyncServicesCommand;
use Core45\Apaczka\Filament\ApaczkaPlugin;
use Core45\Apaczka\Handlers\HandlerRegistrar;
use Core45\Apaczka\Livewire\ApaczkaPointPicker;
use Core45\Apaczka\Pricing\ApaczkaPriceQuoter;
use Core45\Shipping\ShippingHandlerRegistry;
use Cron\CronExpression;
use Filament\Panel;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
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
        $this->loadRoutesFrom(__DIR__.'/../routes/webhook.php');

        // Apaczka pushes once per status change; 120 a minute per source IP is far above that.
        RateLimiter::for('apaczka-webhook', static fn (Request $request): Limit => Limit::perMinute(120)->by((string) $request->ip()));
        Livewire::component(ApaczkaPointPicker::NAME, ApaczkaPointPicker::class);

        if ($this->app->runningInConsole()) {
            $this->commands([SyncServicesCommand::class, SyncPointsCommand::class, ResolveSendCommand::class, RefreshShipmentsCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $this->scheduleCommands($schedule);
        });

        // Handlers are registered in boot(), never register(): see ShippingHandlerRegistry.
        (new HandlerRegistrar)->register($this->app->make(ShippingHandlerRegistry::class));
    }

    /**
     * Service sync, points sync and tracking refresh, at config('apaczka.schedule.*') (an invalid
     * expression falls back to the package default). Each runs on one server, never twice at
     * once, and only while the credentials are set. The overlap lock expires well before the next
     * run (180 minutes for the daily syncs, 60 for the refresh), so one crashed run never blocks
     * the following ones.
     */
    public function scheduleCommands(Schedule $schedule): void
    {
        $commands = [
            SyncServicesCommand::NAME => ['services', '20 3 * * *', 180],
            SyncPointsCommand::NAME => ['points', '40 3 * * *', 180],
            RefreshShipmentsCommand::NAME => ['refresh', '25 */2 * * *', 60],
        ];

        foreach ($commands as $command => [$key, $default, $lockMinutes]) {
            $cron = config('apaczka.schedule.'.$key);

            $schedule->command($command)
                ->cron(is_string($cron) && CronExpression::isValidExpression(trim($cron)) ? trim($cron) : $default)
                ->when(ApaczkaClient::isConfigured(...))
                ->withoutOverlapping($lockMinutes)
                ->onOneServer();
        }
    }
}
