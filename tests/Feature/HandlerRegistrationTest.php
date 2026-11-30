<?php

declare(strict_types=1);

use App\Models\Currency;
use Core45\Apaczka\ApaczkaServiceProvider;
use Core45\Apaczka\Handlers\ApaczkaServiceHandler;
use Core45\Apaczka\Handlers\HandlerRegistrar;
use Core45\Apaczka\Models\ApaczkaService;
use Core45\Apaczka\Settings\ApaczkaSettings;
use Core45\Shipping\ShippingHandlerRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    Cache::forget(HandlerRegistrar::CACHE_KEY);
});

function makeApaczkaServiceRow(string $id, string $name, array $attributes = []): ApaczkaService
{
    return ApaczkaService::query()->create([
        'service_id' => $id,
        'name' => $name,
        'supplier' => 'DHL',
        ...$attributes,
    ]);
}

it('registers one handler per active service as apaczka_{service_id}', function (): void {
    makeApaczkaServiceRow('21', 'DHL Krajowy');
    makeApaczkaServiceRow('30', 'InPost Paczkomat', ['door_to_point' => true, 'cod_capable' => true]);
    makeApaczkaServiceRow('40', 'Retired', ['active' => false]);
    $registry = new ShippingHandlerRegistry;

    $count = (new HandlerRegistrar)->register($registry);

    expect($count)->toBe(2)
        ->and(array_keys($registry->all()))->toBe(['apaczka_21', 'apaczka_30'])
        ->and($registry->has('apaczka_40'))->toBeFalse()
        ->and($registry->get('apaczka_30')->requiresDeliveryPoint())->toBeTrue()
        ->and($registry->get('apaczka_30')->pickerComponent())->toBe(ApaczkaServiceHandler::PICKER)
        ->and($registry->get('apaczka_21')->pickerComponent())->toBeNull()
        ->and($registry->get('apaczka_30')->supportsCashOnDelivery())->toBeTrue()
        ->and($registry->get('apaczka_21')->supportsCashOnDelivery())->toBeFalse();
});

it('labels a handler with the Apaczka service name', function (): void {
    makeApaczkaServiceRow('21', 'DHL Krajowy');
    $registry = new ShippingHandlerRegistry;

    (new HandlerRegistrar)->register($registry);

    expect($registry->get('apaczka_21')->label())->toBe('DHL Krajowy');
});

it('allows cash on delivery in PLN only', function (): void {
    config(['apaczka.cod.max_amount' => 400000]);
    // Cash on delivery also needs the payout bank account (SettingsPageTest).
    config(['system-settings' => [...(array) config('system-settings'), ApaczkaSettings::COD_BANKACCOUNT_ID => '77']]);
    makeApaczkaServiceRow('30', 'InPost Paczkomat', ['cod_capable' => true]);
    $registry = new ShippingHandlerRegistry;
    (new HandlerRegistrar)->register($registry);

    $handler = $registry->get('apaczka_30');

    expect($handler->maxCashOnDeliveryAmount(new Currency(['code' => 'PLN'])))->toBe(400000)
        ->and($handler->maxCashOnDeliveryAmount(new Currency(['code' => 'EUR'])))->toBeNull();
});

it('registers nothing and boots when the apaczka_services table is missing', function (): void {
    Schema::drop('apaczka_services');

    expect((new HandlerRegistrar)->register(new ShippingHandlerRegistry))->toBe(0);
});

it('registers handlers from synced services on boot and survives a missing table', function (): void {
    makeApaczkaServiceRow('21', 'DHL Krajowy');
    $provider = new ApaczkaServiceProvider(app());
    $registry = app(ShippingHandlerRegistry::class);

    $provider->boot();
    expect($registry->has('apaczka_21'))->toBeTrue();

    Schema::drop('apaczka_services');
    Cache::forget(HandlerRegistrar::CACHE_KEY);
    $provider->boot();

    expect($registry->has('apaczka_21'))->toBeTrue();
});

it('skips and logs a service whose key is not a valid handler key', function (): void {
    Log::spy();
    makeApaczkaServiceRow('bad-id!', 'Broken');
    $registry = new ShippingHandlerRegistry;

    expect((new HandlerRegistrar)->register($registry))->toBe(0);
    Log::shouldHaveReceived('warning')->once();
});

it('registers nothing when the database is unreachable', function (): void {
    $default = config('database.default');
    config([
        'database.default' => 'apaczka_broken',
        'database.connections.apaczka_broken' => ['driver' => 'sqlite', 'database' => '/nonexistent-dir/apaczka.sqlite', 'prefix' => ''],
    ]);

    try {
        expect((new HandlerRegistrar)->register(new ShippingHandlerRegistry))->toBe(0);
    } finally {
        config(['database.default' => $default]);
        DB::purge('apaczka_broken');
    }
});
