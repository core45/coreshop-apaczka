<?php

declare(strict_types=1);

use App\Models\Shipping;
use Core45\Apaczka\Models\ApaczkaService;
use Core45\Apaczka\Models\ApaczkaShippingRow;
use Core45\Apaczka\Tests\Support\ApaczkaTesting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    ApaczkaTesting::configure();
});

function installService(string $id = '41', array $overrides = []): ApaczkaService
{
    return ApaczkaService::query()->create([
        'service_id' => $id,
        'name' => 'DHL Krajowy',
        'supplier' => 'DHL',
        'door_to_door' => true,
        'cod_capable' => true,
        'active' => true,
        ...$overrides,
    ]);
}

function installZoneRate(Shipping $shipping): void
{
    $zoneId = DB::table('shipping_zones')->insertGetId(['name' => 'Domestic', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('shipping_zone_rates')->insert(['shipping_id' => $shipping->id, 'shipping_zone_id' => $zoneId, 'price' => 1000, 'created_at' => now(), 'updated_at' => now()]);
}

it('lists services and rows on --dry-run and writes nothing', function (): void {
    installService('41');
    $row = Shipping::factory()->withName('Courier row')->create();
    installZoneRate($row);

    $this->artisan('apaczka:install', ['--dry-run' => true, '--shipping-id' => $row->id, '--service' => '41'])
        ->expectsOutputToContain('DHL Krajowy')
        ->expectsOutputToContain('Courier row')
        ->assertSuccessful();

    expect(Shipping::query()->findOrFail($row->id)->handler)->toBeNull()
        ->and(ApaczkaShippingRow::query()->count())->toBe(0)
        ->and(DB::table('system_settings')->where('key', 'apaczka.structured_columns_seen_at')->exists())->toBeFalse();
});

it('syncs the services first when the table is empty', function (): void {
    Http::fake([ApaczkaTesting::url('service_structure/') => Http::response([
        'status' => 200,
        'message' => 'Success',
        'response' => ['services' => [['service_id' => '21', 'name' => 'DHL Krajowy', 'supplier' => 'DHL', 'door_to_door' => 1]]],
    ])]);

    $this->artisan('apaczka:install')->assertSuccessful();

    expect(ApaczkaService::query()->where('service_id', '21')->exists())->toBeTrue();
    Http::assertSentCount(1);
});

it('tells the owner to sync first on --dry-run with no services', function (): void {
    $this->artisan('apaczka:install', ['--dry-run' => true])
        ->expectsOutputToContain('run `php artisan apaczka:install` without --dry-run, or `apaczka:sync-services`, first')
        ->assertSuccessful();

    Http::assertNothingSent();
});

it('lists the shipping rows on --dry-run even when the services table is empty', function (): void {
    $row = Shipping::factory()->withName('Courier row')->withHandler('inpost_locker')->create();

    $this->artisan('apaczka:install', ['--dry-run' => true])
        ->expectsOutputToContain('Courier row')
        ->assertSuccessful();

    expect($row->id)->toBeInt();
    Http::assertNothingSent();
});

it('binds a row to apaczka_{service} and creates its zero markup row', function (): void {
    installService('41');
    $row = Shipping::factory()->create();
    installZoneRate($row);

    $this->artisan('apaczka:install', ['--shipping-id' => $row->id, '--service' => '41'])->assertSuccessful();

    $markup = ApaczkaShippingRow::query()->where('shipping_id', $row->id)->firstOrFail();

    expect(Shipping::query()->findOrFail($row->id)->handler)->toBe('apaczka_41')
        ->and($markup->markup_fixed)->toBe(0)
        ->and((string) $markup->markup_percent)->toBe('0.00')
        ->and(DB::table('system_settings')->where('key', 'apaczka.structured_columns_seen_at')->exists())->toBeTrue();

    // Idempotent.
    $this->artisan('apaczka:install', ['--shipping-id' => $row->id, '--service' => '41'])->assertSuccessful();
    expect(ApaczkaShippingRow::query()->count())->toBe(1);
});

it('creates an inactive row named in every translatable locale', function (): void {
    installService('41');

    $this->artisan('apaczka:install', ['--create' => true, '--service' => '41'])->assertSuccessful();

    $shipping = Shipping::query()->where('handler', 'apaczka_41')->firstOrFail();

    expect($shipping->active)->toBeFalse()
        ->and(ApaczkaShippingRow::query()->where('shipping_id', $shipping->id)->exists())->toBeTrue();

    foreach ((array) config('translatable.locales') as $locale) {
        expect($shipping->translate($locale)?->name)->toContain('DHL Krajowy');
    }
});

it('refuses to bind without --service', function (): void {
    installService('41');
    $row = Shipping::factory()->create();

    $this->artisan('apaczka:install', ['--shipping-id' => $row->id])->assertFailed();

    expect(Shipping::query()->findOrFail($row->id)->handler)->toBeNull();
});

it('refuses an unknown, inactive or Allegro-only service', function (string $service): void {
    installService('41', ['active' => false]);
    $row = Shipping::factory()->create();

    $this->artisan('apaczka:install', ['--shipping-id' => $row->id, '--service' => $service])->assertFailed();

    expect(Shipping::query()->findOrFail($row->id)->handler)->toBeNull()
        ->and(ApaczkaShippingRow::query()->count())->toBe(0);
})->with(['inactive' => '41', 'unknown' => '999', 'allegro-only (never stored)' => '99']);

it('refuses a row bound to another handler without --force', function (): void {
    installService('41');
    $row = Shipping::factory()->withHandler('inpost_locker')->create();

    $this->artisan('apaczka:install', ['--shipping-id' => $row->id, '--service' => '41'])->assertFailed();
    expect(Shipping::query()->findOrFail($row->id)->handler)->toBe('inpost_locker');

    $this->artisan('apaczka:install', ['--shipping-id' => $row->id, '--service' => '41', '--force' => true])->assertSuccessful();
    expect(Shipping::query()->findOrFail($row->id)->handler)->toBe('apaczka_41');
});

it('refuses an unknown shippings row', function (): void {
    installService('41');

    $this->artisan('apaczka:install', ['--shipping-id' => 987654, '--service' => '41'])->assertFailed();
});

it('refuses to bind or create when a structured address column is missing', function (): void {
    installService('41');
    $row = Shipping::factory()->create();
    Schema::dropColumns('orders', ['shipping_city']);

    $this->artisan('apaczka:install', ['--shipping-id' => $row->id, '--service' => '41'])
        ->expectsOutputToContain('## Structured alternative address')
        ->assertFailed();
    $this->artisan('apaczka:install', ['--create' => true, '--service' => '41'])->assertFailed();

    // Listing still works and prints the same warning.
    $this->artisan('apaczka:install')->expectsOutputToContain('shipping_city')->assertSuccessful();

    expect(Shipping::query()->findOrFail($row->id)->handler)->toBeNull()
        ->and(Shipping::query()->where('handler', 'apaczka_41')->exists())->toBeFalse()
        ->and(ApaczkaShippingRow::query()->count())->toBe(0)
        ->and(DB::table('system_settings')->where('key', 'apaczka.structured_columns_seen_at')->exists())->toBeFalse();
});

it('does not rewrite the structured columns timestamp on a second run', function (): void {
    installService('41');
    $row = Shipping::factory()->create();

    $this->artisan('apaczka:install', ['--shipping-id' => $row->id, '--service' => '41'])->assertSuccessful();
    $first = DB::table('system_settings')->where('key', 'apaczka.structured_columns_seen_at')->value('value');

    $this->travel(2)->hours();
    $this->artisan('apaczka:install', ['--shipping-id' => $row->id, '--service' => '41'])->assertSuccessful();

    expect(DB::table('system_settings')->where('key', 'apaczka.structured_columns_seen_at')->value('value'))->toBe($first);
});

it('says to use --force when re-binding an Apaczka row to another service', function (): void {
    installService('41');
    installService('42');
    $row = Shipping::factory()->withHandler('apaczka_42')->create();

    $this->artisan('apaczka:install', ['--shipping-id' => $row->id, '--service' => '41'])
        ->expectsOutputToContain("already bound to the Apaczka 'apaczka_42' handler")
        ->assertFailed();
});

it('does not record the timestamp when the bind is refused', function (): void {
    installService('41');
    $row = Shipping::factory()->create();

    $this->artisan('apaczka:install', ['--shipping-id' => $row->id, '--service' => '999'])->assertFailed();

    expect(DB::table('system_settings')->where('key', 'apaczka.structured_columns_seen_at')->exists())->toBeFalse();
});

it('warns when the bound row has no zone rate', function (): void {
    installService('41');
    $row = Shipping::factory()->create();

    $this->artisan('apaczka:install', ['--shipping-id' => $row->id, '--service' => '41'])
        ->expectsOutputToContain('no zone rate')
        ->assertSuccessful();

    expect(Shipping::query()->findOrFail($row->id)->handler)->toBe('apaczka_41');
});
