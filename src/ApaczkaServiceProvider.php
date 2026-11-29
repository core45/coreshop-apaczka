<?php

declare(strict_types=1);

namespace Core45\Apaczka;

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
    }
}
