<?php

declare(strict_types=1);

use Core45\Apaczka\Handlers\ApaczkaServiceHandler;
use Core45\Apaczka\Livewire\ApaczkaPointPicker;
use Core45\Apaczka\Models\ApaczkaPoint;
use Core45\Apaczka\Services\ApaczkaServiceData;
use Core45\Apaczka\Tests\Support\ApaczkaTesting;
use Core45\Apaczka\Tests\Support\PickerParent;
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

/**
 * @param  array<string, mixed>  $attributes
 */
function pickerStorePoint(string $code, array $attributes = []): ApaczkaPoint
{
    return ApaczkaPoint::query()->create([
        'points_type' => 'INPOST', 'code' => $code, 'supplier' => 'INPOST', 'name' => 'Paczkomat '.$code,
        'street' => 'Dluga 5', 'postcode' => '30-415', 'city' => 'Krakow', 'country_code' => 'PL',
        'cod' => true, 'operating' => true, 'synced_at' => now(),
        ...$attributes,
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

    $longCode = str_repeat('X', 200);
    Livewire::test(ApaczkaPointPicker::class, ['handler' => $handler->key()])->call('selectPoint', $longCode);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $context['code'] === str_repeat('X', 64) && $context['handler'] === $handler->key())->once();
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
        ->assertSeeHtml('data-cod-only="0"');

    Livewire::test(ApaczkaPointPicker::class, ['handler' => $handler->key(), 'cashOnDelivery' => true])
        ->assertSeeHtml('data-cod-only="1"');
});

it('builds the widget criteria as field/operator/value objects and rebuilds them from the live payment value', function (): void {
    $handler = pickerRegisterHandler();

    Livewire::test(ApaczkaPointPicker::class, ['handler' => $handler->key()])
        ->assertSeeHtml("{ field: 'services_receiver', operator: 'eq', value: true }")
        ->assertSeeHtml("{ field: 'services_cod', operator: 'eq', value: true }")
        ->assertSeeHtml('$wire.cashOnDelivery')
        ->assertSeeHtml('this.builtForCod !== cod');
});

/*
| Livewire's test helper cannot drive the client round trip that refreshes a reactive child: after a
| parent update the parent response holds only a placeholder with the child's wire:id, and the new
| prop reaches the child through a separate browser-initiated request. So this pins the two server
| facts the reactive path relies on: the parent passes its current value on mount, and a parent
| change keeps the same static-keyed child instance (no remount), plus the #[Reactive] declaration.
*/
it('passes the parent payment value to a statically keyed picker and keeps the instance on change', function (): void {
    ApaczkaTesting::configure();
    $handler = pickerRegisterHandler();
    Livewire::component('picker-parent', PickerParent::class);

    $parent = Livewire::test('picker-parent', ['handlerKey' => $handler->key(), 'cod' => true]);
    preg_match('/wire:id="(\w+)" wire:name="apaczka-point-picker"/', $parent->html(), $before);

    $parent->set('cod', false);
    preg_match('/wire:id="(\w+)" wire:name="apaczka-point-picker"/', $parent->html(), $after);

    $parent->assertSeeHtml('wire:key="static-picker"');

    expect($before[1])->toBe($after[1])
        ->and(new ReflectionProperty(ApaczkaPointPicker::class, 'cashOnDelivery')->getAttributes(Reactive::class))->toHaveCount(1);
});

it('drops a chosen point that refuses cash on delivery when on-delivery payment is selected', function (): void {
    $handler = pickerRegisterHandler();
    pickerStorePoint('NOCOD', ['cod' => false]);
    pickerStorePoint('KRA01');

    Livewire::test(ApaczkaPointPicker::class, ['handler' => $handler->key(), 'cashOnDelivery' => true, 'selectedCode' => 'NOCOD', 'selectedLabel' => 'Paczkomat NOCOD'])
        ->assertSet('selectedCode', null)
        ->assertSee(__('apaczka::messages.picker.cod_unavailable'))
        ->assertDispatched(ApaczkaPointPicker::CLEARED_EVENT);

    Livewire::test(ApaczkaPointPicker::class, ['handler' => $handler->key(), 'cashOnDelivery' => true, 'selectedCode' => 'KRA01', 'selectedLabel' => 'Paczkomat KRA01'])
        ->assertSet('selectedCode', 'KRA01')
        ->assertDontSee(__('apaczka::messages.picker.cod_unavailable'));
});

it('refuses a valid code of another points type', function (): void {
    $handler = pickerRegisterHandler();
    pickerStorePoint('DPD1', ['points_type' => 'DPD', 'supplier' => 'DPD']);

    Livewire::test(ApaczkaPointPicker::class, ['handler' => $handler->key()])
        ->call('selectPoint', 'DPD1')
        ->assertNotDispatched(ShippingHandler::DELIVERY_POINT_SELECTED_EVENT)
        ->assertSee(__('apaczka::messages.picker.point_unavailable'));
});

it('is null-safe for an empty or unknown handler key', function (string $key): void {
    pickerRegisterHandler();

    Livewire::test(ApaczkaPointPicker::class, ['handler' => $key])
        ->call('selectPoint', 'KRA01')
        ->assertNotDispatched(ShippingHandler::DELIVERY_POINT_SELECTED_EVENT)
        ->assertSet('notice', null);
})->with(['empty' => [''], 'unknown' => ['apaczka_nope']]);

it('defaults the map script to https on apaczka.pl and refuses any other host or scheme', function (string $url, bool $rendered): void {
    expect(config('apaczka.map.script_url'))->toStartWith('https://mapa.apaczka.pl/');
    $handler = pickerRegisterHandler();
    config(['apaczka.map.script_url' => $url]);
    SupportScriptsAndAssets::$renderedAssets = [];
    SupportScriptsAndAssets::$alreadyRunAssetKeys = [];

    Blade::render('<livewire:apaczka-point-picker :handler="$handler" />', ['handler' => $handler->key()]);
    $assets = implode('', SupportScriptsAndAssets::getAssets());

    $rendered ? expect($assets)->toContain($url) : expect($assets)->not->toContain('<script');
})->with([
    'official' => ['https://mapa.apaczka.pl/client/apaczka.map.js', true],
    'http' => ['http://mapa.apaczka.pl/client/apaczka.map.js', false],
    'other host' => ['https://evil.example/apaczka.map.js', false],
    'lookalike host' => ['https://apaczka.pl.evil.example/x.js', false],
    'suffix trick' => ['https://notapaczka.pl/x.js', false],
]);

it('shows a notice in the page markup when the map script is not available', function (): void {
    $handler = pickerRegisterHandler();
    config(['apaczka.map.script_url' => 'https://evil.example/x.js']);

    Livewire::test(ApaczkaPointPicker::class, ['handler' => $handler->key()])
        ->assertSeeHtml('missing: true')
        ->assertSee(__('apaczka::messages.picker.map_unavailable'));
});

it('clears the selection', function (): void {
    $handler = pickerRegisterHandler();

    Livewire::test(ApaczkaPointPicker::class, ['handler' => $handler->key()])
        ->call('clearSelection')
        ->assertDispatched(ApaczkaPointPicker::CLEARED_EVENT);
});
