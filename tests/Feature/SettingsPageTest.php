<?php

declare(strict_types=1);

use App\Models\SystemSetting;
use Core45\Apaczka\Enums\PickupType;
use Core45\Apaczka\Filament\ApaczkaPlugin;
use Core45\Apaczka\Filament\Pages\ApaczkaSettingsPage;
use Core45\Apaczka\Settings\ApaczkaSettings;
use Core45\Apaczka\Tests\Support\ApaczkaTesting;
use Core45\Shipping\Tests\Support\ShipmentTesting;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    ApaczkaTesting::configure();
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function completeApaczkaForm(array $overrides = []): array
{
    return [
        'sender_name' => 'Stoplast',
        'sender_contact_person' => 'Jan Kowalski',
        'sender_street' => 'Przemyslowa 12',
        'sender_postal_code' => '30-701',
        'sender_city' => 'Krakow',
        'sender_country_code' => 'PL',
        'sender_phone' => '600700800',
        'sender_email' => 'sklep@example.com',
        'pickup_type' => 'SELF',
        'parcel_length_mm' => '300',
        'parcel_width_mm' => '200',
        'parcel_height_mm' => '100',
        'parcel_weight_g' => '1000',
        'cod_bankaccount_id' => '',
        'cod_bankaccount' => '',
        'label_format' => 'pdf',
        ...$overrides,
    ];
}

it('is added to the admin panel by the package plugin', function (): void {
    expect(Filament::getPanel('admin')->hasPlugin('coreshop-apaczka'))->toBeTrue()
        ->and(ApaczkaPlugin::make()->getId())->toBe('coreshop-apaczka');
});

it('denies the page without Update:SystemSetting', function (): void {
    $this->actingAs(ShipmentTesting::staff(['ViewAny:SystemSetting']));

    Livewire::test(ApaczkaSettingsPage::class)->assertForbidden();
});

it('refuses save() without Update:SystemSetting', function (): void {
    $this->actingAs(ShipmentTesting::staff(['Update:SystemSetting']));
    $page = Livewire::test(ApaczkaSettingsPage::class)->assertOk();

    $this->actingAs(ShipmentTesting::staff(['ViewAny:SystemSetting']));
    expect(fn () => $page->instance()->save())->toThrow(HttpException::class);

    expect(SystemSetting::query()->where('key', 'like', 'apaczka.%')->exists())->toBeFalse();
});

it('stores only values that differ from the defaults', function (): void {
    $this->actingAs(ShipmentTesting::staff(['Update:SystemSetting']));

    Livewire::test(ApaczkaSettingsPage::class)
        ->fillForm(completeApaczkaForm(['parcel_length_mm' => '400']))
        ->call('save')
        ->assertHasNoFormErrors();

    $stored = SystemSetting::query()->where('key', 'like', 'apaczka.%')->pluck('value', 'key')->all();

    expect($stored)->toHaveKey(ApaczkaSettings::SENDER_PREFIX.'name', 'Stoplast')
        ->and($stored)->toHaveKey(ApaczkaSettings::PARCEL_LENGTH_MM, '400')
        ->and($stored)->not->toHaveKey(ApaczkaSettings::PARCEL_WIDTH_MM)
        ->and($stored)->not->toHaveKey(ApaczkaSettings::PICKUP_TYPE)
        ->and($stored)->not->toHaveKey(ApaczkaSettings::SENDER_PREFIX.'country_code')
        ->and($stored)->not->toHaveKey(ApaczkaSettings::LABEL_FORMAT);

    $settings = app(ApaczkaSettings::class);

    expect($settings->isSenderComplete())->toBeTrue()
        ->and($settings->pickupType())->toBe(PickupType::Self)
        ->and($settings->parcelDefaults()->lengthMm)->toBe(400)
        ->and($settings->parcelDefaults()->widthMm)->toBe(200)
        ->and($settings->sender()['city'])->toBe('Krakow');
});

it('reports an incomplete sender until every required field is set', function (): void {
    expect(app(ApaczkaSettings::class)->isSenderComplete())->toBeFalse();
});

it('shows whether credentials are set but never their values', function (): void {
    $this->actingAs(ShipmentTesting::staff(['Update:SystemSetting']));

    Livewire::test(ApaczkaSettingsPage::class)
        ->assertSee(__('apaczka::settings.credentials.set'))
        ->assertDontSee(ApaczkaTesting::APP_SECRET)
        ->assertDontSee(ApaczkaTesting::APP_ID);

    ApaczkaTesting::configure(credentials: false);

    Livewire::test(ApaczkaSettingsPage::class)->assertSee(__('apaczka::settings.credentials.not_set'));
});

it('prefers the bankaccount_id over a raw account number', function (): void {
    $this->actingAs(ShipmentTesting::staff(['Update:SystemSetting']));
    $settings = app(ApaczkaSettings::class);

    expect($settings->codBankAccount())->toBeNull();

    Livewire::test(ApaczkaSettingsPage::class)
        ->fillForm(completeApaczkaForm(['cod_bankaccount' => 'PL61109010140000071219812874']))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($settings->codBankAccount())->toBe(['bankaccount' => 'PL61109010140000071219812874']);

    Livewire::test(ApaczkaSettingsPage::class)
        ->fillForm(completeApaczkaForm(['cod_bankaccount_id' => '4455', 'cod_bankaccount' => 'PL61109010140000071219812874']))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($settings->codBankAccount())->toBe(['bankaccount_id' => '4455']);
});

it('answers the cash on delivery ceiling per service from the page, then config', function (): void {
    config(['apaczka.cod.max_amount' => 500000]);
    $settings = app(ApaczkaSettings::class);

    expect($settings->codMaxAmount('41'))->toBe(500000)
        ->and($settings->usesDefaultCodMax('41'))->toBeTrue();

    $settings->save([ApaczkaSettings::COD_MAX_PREFIX.'41' => '120000']);

    expect($settings->codMaxAmount('41'))->toBe(120000)
        ->and($settings->usesDefaultCodMax('41'))->toBeFalse()
        ->and($settings->codMaxAmount('42'))->toBe(500000);
});
