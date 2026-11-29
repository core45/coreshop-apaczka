<?php

declare(strict_types=1);

use Core45\Apaczka\Handlers\ApaczkaServiceHandler;
use Core45\Apaczka\Livewire\ApaczkaPointPicker;
use Core45\Apaczka\Models\ApaczkaPoint;
use Core45\Apaczka\Services\ApaczkaServiceData;
use Core45\Apaczka\Tests\Support\ApaczkaTesting;
use Core45\Shipping\Contracts\ShippingHandler;
use Core45\Shipping\ShippingHandlerRegistry;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Reactive;
use Livewire\Features\SupportScriptsAndAssets\SupportScriptsAndAssets;
use Livewire\Livewire;

function pickerRegisterHandler(string $serviceId = '930'): ApaczkaServiceHandler
{
    $handler = new ApaczkaServiceHandler(new ApaczkaServiceData($serviceId, 'InPost Paczkomat', 'INPOST', true, false, false, true, true, false, true, 'INPOST'));
    app(ShippingHandlerRegistry::class)->extend($handler);

    return $handler;
}

function pickerStorePoint(string $code): ApaczkaPoint
{
    return ApaczkaPoint::query()->create([
        'points_type' => 'INPOST', 'code' => $code, 'supplier' => 'INPOST', 'name' => 'Paczkomat '.$code,
        'street' => 'Dluga 5', 'postcode' => '30-415', 'city' => 'Krakow', 'country_code' => 'PL',
        'cod' => true, 'operating' => true, 'synced_at' => now(),
    ]);
}

it('dispatches the selected point when the code resolves for its handler', function (): void {
    $handler = pickerRegisterHandler();
    pickerStorePoint('KRA01');

    Livewire::test(ApaczkaPointPicker::class, ['handler' => $handler->key()])
        ->call('selectPoint', ' KRA01 ')
        ->assertDispatched(ShippingHandler::DELIVERY_POINT_SELECTED_EVENT, handler: $handler->key(), code: 'KRA01')
        ->assertSee('Paczkomat KRA01');
});

it('shows a notice for a code that does not resolve', function (): void {
    $handler = pickerRegisterHandler();
    Log::spy();

    Livewire::test(ApaczkaPointPicker::class, ['handler' => $handler->key()])
        ->call('selectPoint', 'NEWPOINT')
        ->assertNotDispatched(ShippingHandler::DELIVERY_POINT_SELECTED_EVENT)
        ->assertSee(__('apaczka::messages.picker.point_unavailable'));

    Log::shouldHaveReceived('warning')->once();
});

it('ignores a non-string code', function (): void {
    $handler = pickerRegisterHandler();

    Livewire::test(ApaczkaPointPicker::class, ['handler' => $handler->key()])
        ->call('selectPoint', ['KRA01'])
        ->assertNotDispatched(ShippingHandler::DELIVERY_POINT_SELECTED_EVENT);
});

it('ignores a handler key of another carrier', function (): void {
    $other = Mockery::mock(ShippingHandler::class);
    $other->shouldReceive('key')->andReturn('other_carrier');
    $other->shouldNotReceive('resolvePoint');
    app(ShippingHandlerRegistry::class)->extend($other);

    Livewire::test(ApaczkaPointPicker::class, ['handler' => 'other_carrier'])
        ->call('selectPoint', 'KRA01')
        ->assertNotDispatched(ShippingHandler::DELIVERY_POINT_SELECTED_EVENT);
});

it('renders the map script with the app id and the service supplier but never the secret', function (): void {
    ApaczkaTesting::configure();
    config(['apaczka.map.supplier_aliases' => ['INPOST' => 'INPOST_WIDGET']]);
    $handler = pickerRegisterHandler();

    Livewire::test(ApaczkaPointPicker::class, ['handler' => $handler->key()])
        ->assertSeeHtml(ApaczkaTesting::APP_ID)
        ->assertSeeHtml('INPOST_WIDGET')
        ->assertDontSeeHtml(ApaczkaTesting::APP_SECRET);

    Blade::render('<livewire:apaczka-point-picker :handler="$handler" />', ['handler' => $handler->key()]);

    expect(implode('', SupportScriptsAndAssets::getAssets()))->toContain(config('apaczka.map.script_url'))
        ->not->toContain(ApaczkaTesting::APP_SECRET);
});

it('filters the map to cash-on-delivery points while on-delivery payment is selected', function (): void {
    ApaczkaTesting::configure();
    $handler = pickerRegisterHandler();

    Livewire::test(ApaczkaPointPicker::class, ['handler' => $handler->key(), 'cashOnDelivery' => false])
        ->assertSeeHtml('data-cod-only="0"')
        ->assertDontSeeHtml('services_cod');

    Livewire::test(ApaczkaPointPicker::class, ['handler' => $handler->key(), 'cashOnDelivery' => true])
        ->assertSeeHtml('data-cod-only="1"')
        ->assertSeeHtml('services_cod');
});

it('declares cashOnDelivery reactive so the parent value refreshes it', function (): void {
    $attributes = new ReflectionProperty(ApaczkaPointPicker::class, 'cashOnDelivery')->getAttributes(Reactive::class);

    expect($attributes)->toHaveCount(1);
});

it('clears the selection', function (): void {
    $handler = pickerRegisterHandler();

    Livewire::test(ApaczkaPointPicker::class, ['handler' => $handler->key()])
        ->call('clearSelection')
        ->assertDispatched(ApaczkaPointPicker::CLEARED_EVENT);
});
