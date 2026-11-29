<?php

declare(strict_types=1);

use App\Models\Shipping;
use Core45\Apaczka\Filament\Pages\ApaczkaShippingRowsPage;
use Core45\Apaczka\Models\ApaczkaShippingRow;
use Core45\Shipping\Tests\Support\ShipmentTesting;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use PHPUnit\Framework\ExpectationFailedException;

it('lists only rows bound to Apaczka handlers', function (): void {
    $this->actingAs(ShipmentTesting::staff(['Update:SystemSetting']));
    $apaczka = Shipping::factory()->withName('Apaczka DHL')->withHandler('apaczka_41')->create();
    $inpost = Shipping::factory()->withName('Paczkomat')->withHandler('inpost_locker')->create();
    $zone = Shipping::factory()->withName('Zone rate')->create();
    $lookalike = Shipping::factory()->withName('Lookalike')->withHandler('apaczkaX41')->create();

    Livewire::test(ApaczkaShippingRowsPage::class)
        ->assertCanSeeTableRecords([$apaczka])
        ->assertCanNotSeeTableRecords([$inpost, $zone, $lookalike]);
});

it('denies the page without Update:SystemSetting', function (): void {
    $this->actingAs(ShipmentTesting::staff(['ViewAny:SystemSetting']));

    Livewire::test(ApaczkaShippingRowsPage::class)->assertForbidden();
});

it('saves markup fixed in minor units and percent with two decimals', function (): void {
    $this->actingAs(ShipmentTesting::staff(['Update:SystemSetting']));
    $row = Shipping::factory()->withName('Apaczka DHL')->withHandler('apaczka_41')->create();

    Livewire::test(ApaczkaShippingRowsPage::class)
        ->callAction(TestAction::make('edit')->table($row), ['markup_fixed' => '1 234,56', 'markup_percent' => '7.5'])
        ->assertHasNoFormErrors();

    $saved = ApaczkaShippingRow::query()->where('shipping_id', $row->id)->firstOrFail();

    expect($saved->markup_fixed)->toBe(123456)
        ->and((string) $saved->markup_percent)->toBe('7.50');

    Livewire::test(ApaczkaShippingRowsPage::class)
        ->mountAction(TestAction::make('edit')->table($row))
        ->assertSchemaStateSet(['markup_fixed' => '1 234,56', 'markup_percent' => '7.50']);

    expect(ApaczkaShippingRow::query()->count())->toBe(1);
});

it('refuses a negative markup or a percent above 999.99', function (array $input, string $field): void {
    $this->actingAs(ShipmentTesting::staff(['Update:SystemSetting']));
    $row = Shipping::factory()->withName('Apaczka DHL')->withHandler('apaczka_41')->create();

    Livewire::test(ApaczkaShippingRowsPage::class)
        ->callAction(TestAction::make('edit')->table($row), $input)
        ->assertHasFormErrors([$field]);

    expect(ApaczkaShippingRow::query()->exists())->toBeFalse();
})->with([
    'negative fixed' => [['markup_fixed' => '-5', 'markup_percent' => '0'], 'markup_fixed'],
    'negative percent' => [['markup_fixed' => '0', 'markup_percent' => '-1'], 'markup_percent'],
    'percent too high' => [['markup_fixed' => '0', 'markup_percent' => '1000'], 'markup_percent'],
]);

it('authorizes the edit action', function (): void {
    $this->actingAs(ShipmentTesting::staff(['Update:SystemSetting']));
    $row = Shipping::factory()->withName('Apaczka DHL')->withHandler('apaczka_41')->create();
    $page = Livewire::test(ApaczkaShippingRowsPage::class);

    $this->actingAs(ShipmentTesting::staff(['ViewAny:SystemSetting']));

    // An unauthorized action is not offered, so the test helper cannot even mount it.
    expect(fn () => $page->callAction(TestAction::make('edit')->table($row), ['markup_fixed' => '5', 'markup_percent' => '1']))
        ->toThrow(ExpectationFailedException::class);

    expect(ApaczkaShippingRow::query()->exists())->toBeFalse();
});
