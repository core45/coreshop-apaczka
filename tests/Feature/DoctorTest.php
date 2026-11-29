<?php

declare(strict_types=1);

use App\Models\Country;
use App\Models\Order;
use App\Models\Shipping;
use App\Models\SystemSetting;
use Carbon\CarbonInterface;
use Core45\Apaczka\Doctor\ApaczkaDoctor;
use Core45\Apaczka\Handlers\HandlerRegistrar;
use Core45\Apaczka\Models\ApaczkaPoint;
use Core45\Apaczka\Models\ApaczkaService;
use Core45\Apaczka\Settings\ApaczkaSettings;
use Core45\Apaczka\Support\WebhookSecret;
use Core45\Apaczka\Tests\Support\ApaczkaTesting;
use Core45\Shipping\Doctor\DoctorCheck;
use Core45\Shipping\Doctor\DoctorSeverity;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    ApaczkaTesting::configure(credentials: false);
    Cache::forget(HandlerRegistrar::CACHE_KEY);
});

function apaczkaDoctorCheck(string $id): DoctorCheck
{
    $checks = array_values(array_filter(app(ApaczkaDoctor::class)->doctorChecks(), static fn (DoctorCheck $check): bool => $check->id === $id));

    expect($checks)->toHaveCount(1, "{$id} is reported once");

    return $checks[0];
}

/**
 * @param  array<string, mixed>  $attributes
 */
function apaczkaDoctorService(string $id, array $attributes = []): ApaczkaService
{
    return ApaczkaService::query()->create([
        'service_id' => $id,
        'name' => 'Service '.$id,
        'supplier' => 'DHL',
        'door_to_door' => true,
        'active' => true,
        'synced_at' => now(),
        ...$attributes,
    ]);
}

function apaczkaDoctorOrder(bool $alternative, ?string $street, ?CarbonInterface $createdAt = null): Order
{
    $country = Country::query()->where('short_code', 'PL')->first() ?? Country::factory()->create(['short_code' => 'PL']);

    return Order::factory()->create([
        'country_id' => $country->id,
        'shipping_street' => $street,
        'shipping_postal_code' => $street === null ? null : '00-001',
        'shipping_city' => $street === null ? null : 'Warszawa',
        'data' => ['shipping_destination' => ['is_alternative' => $alternative, 'alternative_address' => 'Prosta 1, 00-001 Warszawa']],
        'created_at' => $createdAt ?? now(),
    ]);
}

it('fails on credentials and the structured address with zero services synced and no handler registered', function (): void {
    Schema::table('orders', static function (Blueprint $table): void {
        $table->dropColumn(['shipping_street', 'shipping_postal_code', 'shipping_city']);
    });

    $exitCode = Artisan::call('shipping:doctor', ['--json' => true]);
    $checks = collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['checks'])->keyBy('id');

    expect($exitCode)->not->toBe(0)
        ->and($checks['apaczka.credentials'])->toMatchArray(['passed' => false, 'severity' => 'error', 'install_section' => 'Credentials'])
        ->and($checks['apaczka.host.structured_address'])->toMatchArray([
            'passed' => false,
            'severity' => 'error',
            'file' => 'database/migrations',
            'anchor' => 'shipping_street',
            'install_section' => 'Structured alternative address',
        ])
        ->and($checks['apaczka.services_synced'])->toMatchArray(['passed' => false, 'severity' => 'error', 'install_section' => 'Services sync'])
        ->and($checks['apaczka.handlers_registered']['passed'])->toBeTrue()
        ->and($checks->has('apaczka.api_reachable'))->toBeFalse()
        ->and($checks->has('apaczka.doctor_failed'))->toBeFalse();

    Http::assertNothingSent();
});

it('reports a bound row whose service left apaczka_services as an error pointing at re-binding', function (Closure $arrange): void {
    $arrange();
    $row = Shipping::factory()->withHandler('apaczka_21')->create();

    $check = apaczkaDoctorCheck('apaczka.bound_service_missing');

    expect($check->passed)->toBeFalse()
        ->and($check->severity)->toBe(DoctorSeverity::Error)
        ->and($check->message)->toContain("shippings row {$row->id} ('apaczka_21')")
        ->and($check->fix)->toContain('php artisan apaczka:install --dry-run')
        ->and($check->fix)->toContain("--shipping-id={$row->id} --service=ID")
        ->and($check->installSection)->toBe('Bind the row');

    // Re-bound to an active service: the check passes.
    DB::table('shippings')->where('id', $row->id)->update(['handler' => 'apaczka_41']);
    apaczkaDoctorService('41');

    expect(apaczkaDoctorCheck('apaczka.bound_service_missing')->passed)->toBeTrue();
})->with([
    'removed from the account' => [static fn () => apaczkaDoctorService('21', ['active' => false])],
    'Allegro-only, never stored' => [static fn () => apaczkaDoctorService('30')],
    'sandbox and production switch' => [static function (): void {
        apaczkaDoctorService('21', ['active' => false]);
        apaczkaDoctorService('4021');
    }],
]);

it('checks the pickup points and the cash on delivery setup of the bound services only', function (): void {
    config([
        'coreshop-shipping.payment_rules.on_delivery_payment_ids' => [2],
        'coreshop-shipping.payment_rules.on_delivery_by_handler' => ['apaczka_*' => 2],
    ]);
    apaczkaDoctorService('30', ['door_to_door' => false, 'door_to_point' => true, 'points_type' => 'INPOST']);
    apaczkaDoctorService('41', ['cod_capable' => true]);
    apaczkaDoctorService('50', ['door_to_point' => true, 'points_type' => 'DPD', 'cod_capable' => true]);
    Shipping::factory()->withHandler('apaczka_30')->create();
    Shipping::factory()->withHandler('apaczka_41')->create();
    SystemSetting::query()->create([
        'key' => 'apaczka.points_sync',
        'name' => 'Apaczka last points sync',
        'value' => json_encode(['types' => [
            'INPOST' => ['count' => 10, 'previous_count' => 900, 'synced_at' => now()->toIso8601String(), 'shrunk' => true],
            'DPD' => ['count' => 0, 'previous_count' => 0, 'synced_at' => now()->toIso8601String(), 'shrunk' => true],
        ]], JSON_THROW_ON_ERROR),
    ]);

    $points = apaczkaDoctorCheck('apaczka.points_synced');
    $shrunk = apaczkaDoctorCheck('apaczka.points_shrunk');
    $bankAccount = apaczkaDoctorCheck('apaczka.cod_bank_account');
    $codLimit = apaczkaDoctorCheck('apaczka.cod_limit_default');

    // Service 50 is not bound: its DPD type and its COD are not checked.
    expect($points->passed)->toBeFalse()
        ->and($points->severity)->toBe(DoctorSeverity::Error)
        ->and($points->message)->toContain("'apaczka_30' (no operating INPOST point)")->not->toContain('apaczka_50')
        ->and($shrunk->passed)->toBeFalse()
        ->and($shrunk->severity)->toBe(DoctorSeverity::Warning)
        ->and($shrunk->message)->toContain('INPOST')->not->toContain('DPD')
        ->and($bankAccount->passed)->toBeFalse()
        ->and($bankAccount->severity)->toBe(DoctorSeverity::Error)
        ->and($bankAccount->message)->toContain('apaczka_41')->not->toContain('apaczka_50')
        ->and($codLimit->passed)->toBeFalse()
        ->and($codLimit->message)->toContain('5 000,00 PLN: apaczka_41.');

    ApaczkaPoint::query()->create(['points_type' => 'INPOST', 'code' => 'KRA01M', 'supplier' => 'INPOST', 'name' => 'Paczkomat', 'street' => 'Prosta 1', 'postcode' => '30-001', 'city' => 'Kraków', 'country_code' => 'PL', 'operating' => true]);
    app(ApaczkaSettings::class)->save([ApaczkaSettings::COD_BANKACCOUNT_ID => '777', ApaczkaSettings::COD_MAX_PREFIX.'41' => '300000']);

    expect(apaczkaDoctorCheck('apaczka.points_synced')->passed)->toBeTrue()
        ->and(apaczkaDoctorCheck('apaczka.cod_bank_account')->passed)->toBeTrue()
        ->and(apaczkaDoctorCheck('apaczka.cod_limit_default')->passed)->toBeTrue();

    // Without an on-delivery mapping no bound service takes cash on delivery.
    app(ApaczkaSettings::class)->save([ApaczkaSettings::COD_BANKACCOUNT_ID => '']);
    config(['coreshop-shipping.payment_rules.on_delivery_by_handler' => []]);

    expect(apaczkaDoctorCheck('apaczka.cod_bank_account')->passed)->toBeTrue();
});

it('passes the structured address check when the three orders columns exist', function (): void {
    apaczkaDoctorOrder(alternative: true, street: 'Prosta 1');
    apaczkaDoctorOrder(alternative: false, street: null);

    $check = apaczkaDoctorCheck('apaczka.host.structured_address');

    expect($check->passed)->toBeTrue()
        ->and($check->severity)->toBe(DoctorSeverity::Error)
        ->and($check->installSection)->toBe('Structured alternative address')
        // Read-only: the doctor never records the conversion time itself.
        ->and(DB::table('system_settings')->where('key', 'apaczka.structured_columns_seen_at')->exists())->toBeFalse();
});

it('fails the structured address check for an alternative order written after the columns appeared with a null shipping_street', function (): void {
    SystemSetting::query()->create(['key' => 'apaczka.structured_columns_seen_at', 'name' => 'Apaczka: structured columns seen at', 'value' => now()->subDay()->toIso8601String()]);
    apaczkaDoctorOrder(alternative: true, street: null, createdAt: now()->subDays(3));
    apaczkaDoctorOrder(alternative: true, street: 'Prosta 1');
    apaczkaDoctorOrder(alternative: false, street: null);

    expect(apaczkaDoctorCheck('apaczka.host.structured_address')->passed)->toBeTrue();

    $freeText = apaczkaDoctorOrder(alternative: true, street: null);
    $check = apaczkaDoctorCheck('apaczka.host.structured_address');

    expect($check->passed)->toBeFalse()
        ->and($check->severity)->toBe(DoctorSeverity::Error)
        ->and($check->message)->toContain(": {$freeText->id}.")
        ->and($check->file)->toBe('app/Services/Checkout/OrderCreator.php')
        ->and($check->anchor)->toBe('alternative_address')
        ->and($check->installSection)->toBe('Structured alternative address');
});

it('finds a free-text alternative order buried under more than 200 ordinary orders', function (bool $conversionRecorded): void {
    if ($conversionRecorded) {
        SystemSetting::query()->create(['key' => 'apaczka.structured_columns_seen_at', 'name' => 'Apaczka: structured columns seen at', 'value' => now()->subDay()->toIso8601String()]);
    }

    // An empty street counts the same as a null one.
    $freeText = apaczkaDoctorOrder(alternative: true, street: '');
    $country = Country::query()->where('short_code', 'PL')->firstOrFail();
    Order::factory()->count(205)->create(['country_id' => $country->id, 'shipping_street' => null, 'data' => ['customer_name' => 'Own address']]);

    $check = apaczkaDoctorCheck('apaczka.host.structured_address');

    expect($check->passed)->toBeFalse()
        ->and($check->message)->toContain(": {$freeText->id}.");
})->with([
    'conversion time recorded' => [true],
    'no conversion time recorded' => [false],
]);

it('names every orphaned row in the re-bind fix', function (): void {
    $first = Shipping::factory()->withHandler('apaczka_21')->create();
    $second = Shipping::factory()->withHandler('apaczka_22')->create();

    $check = apaczkaDoctorCheck('apaczka.bound_service_missing');

    expect($check->fix)->toContain("--shipping-id={$first->id} --service=ID --force")
        ->toContain("--shipping-id={$second->id} --service=ID --force");
});

it('reads the latest alternative orders while no conversion time is recorded', function (): void {
    $freeText = apaczkaDoctorOrder(alternative: true, street: null, createdAt: now()->subDays(3));

    $check = apaczkaDoctorCheck('apaczka.host.structured_address');

    expect($check->passed)->toBeFalse()
        ->and($check->message)->toContain(": {$freeText->id}.")
        ->and($check->fix)->toContain('Bind the row');
});

it('warns about the privacy policy until it is confirmed', function (): void {
    config(['apaczka.privacy_confirmed' => false]);
    $check = apaczkaDoctorCheck('apaczka.privacy');

    expect($check->passed)->toBeFalse()
        ->and($check->severity)->toBe(DoctorSeverity::Warning)
        ->and($check->message)->toBe('The privacy policy must name Apaczka (Alsendo) as a processor.')
        ->and($check->installSection)->toBe('Privacy');

    config(['apaczka.privacy_confirmed' => true]);

    expect(apaczkaDoctorCheck('apaczka.privacy')->passed)->toBeTrue();
});

it('never prints the app secret', function (): void {
    ApaczkaTesting::configure();
    Http::fake([ApaczkaTesting::url('me/') => Http::response(['status' => 401, 'message' => 'Bad signature for '.ApaczkaTesting::APP_SECRET, 'response' => null])]);

    Artisan::call('shipping:doctor', ['--json' => true]);
    $json = Artisan::output();
    $checks = collect(json_decode($json, true, flags: JSON_THROW_ON_ERROR)['checks'])->keyBy('id');
    Artisan::call('shipping:doctor');
    $human = Artisan::output();

    expect($checks['apaczka.credentials']['passed'])->toBeTrue()
        ->and($checks['apaczka.api_reachable'])->toMatchArray(['passed' => false, 'severity' => 'error', 'install_section' => 'Credentials'])
        ->and($checks['apaczka.webhook']['passed'])->toBeTrue()
        ->and(WebhookSecret::path())->not->toBe('');

    foreach ([$json, $human] as $output) {
        expect($output)->toContain('apaczka.api_reachable')
            ->not->toContain(ApaczkaTesting::APP_SECRET)
            ->not->toContain(WebhookSecret::path());
    }

    Http::assertSent(static fn ($request): bool => $request->url() === ApaczkaTesting::url('me/'));
});

it('warns about a bound service mapped to on-delivery payment that cannot collect cash on delivery', function (): void {
    config(['coreshop-shipping.payment_rules.on_delivery_by_handler' => ['apaczka_*' => 2]]);
    apaczkaDoctorService('41', ['cod_capable' => false]);
    apaczkaDoctorService('42', ['cod_capable' => true]);
    apaczkaDoctorService('43', ['cod_capable' => false]);
    Shipping::factory()->withHandler('apaczka_41')->create();
    Shipping::factory()->withHandler('apaczka_42')->create();

    $check = apaczkaDoctorCheck('apaczka.cod_capable');

    // Service 43 is not bound.
    expect($check->passed)->toBeFalse()
        ->and($check->severity)->toBe(DoctorSeverity::Warning)
        ->and($check->message)->toContain('apaczka_41')->not->toContain('apaczka_42')->not->toContain('apaczka_43')
        ->and($check->fix)->toContain('apaczka:sync-services')
        ->and($check->installSection)->toBe('Services sync');

    ApaczkaService::query()->where('service_id', '41')->update(['cod_capable' => true]);

    expect(apaczkaDoctorCheck('apaczka.cod_capable')->passed)->toBeTrue();

    ApaczkaService::query()->where('service_id', '41')->update(['cod_capable' => false]);
    config(['coreshop-shipping.payment_rules.on_delivery_by_handler' => []]);

    expect(apaczkaDoctorCheck('apaczka.cod_capable')->passed)->toBeTrue();
});
