<?php

declare(strict_types=1);

namespace Core45\Apaczka\Filament;

use Core45\Apaczka\Filament\Pages\ApaczkaSettingsPage;
use Core45\Apaczka\Filament\Pages\ApaczkaShipmentsPage;
use Core45\Apaczka\Filament\Pages\ApaczkaShippingRowsPage;
use Filament\Contracts\Plugin;
use Filament\Panel;

/**
 * Adds the Apaczka admin pages to a Filament panel. Self-registered by ApaczkaServiceProvider
 * through Panel::configureUsing(), so the host needs no edit.
 */
final class ApaczkaPlugin implements Plugin
{
    public static function make(): self
    {
        return new self;
    }

    public function getId(): string
    {
        return 'coreshop-apaczka';
    }

    public function register(Panel $panel): void
    {
        $panel->pages([
            ApaczkaSettingsPage::class,
            ApaczkaShippingRowsPage::class,
            ApaczkaShipmentsPage::class,
        ]);
    }

    public function boot(Panel $panel): void
    {
        //
    }
}
