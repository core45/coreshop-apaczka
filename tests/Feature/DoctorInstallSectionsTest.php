<?php

declare(strict_types=1);

use App\Models\Country;
use App\Models\Order;
use App\Models\Shipping;
use App\Models\SystemSetting;
use Core45\Apaczka\Doctor\ApaczkaDoctor;
use Core45\Apaczka\Handlers\HandlerRegistrar;
use Core45\Apaczka\Models\ApaczkaService;
use Core45\Apaczka\Tests\Support\ApaczkaTesting;
use Core45\Shipping\Doctor\DoctorCheck;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * shipping:doctor points an agent at the INSTALL.md heading that fixes a failing check, so
 * every Apaczka check names one, verbatim.
 */
function apaczkaPackageFile(string $path): string
{
    return (string) file_get_contents(dirname(__DIR__, 2).'/'.$path);
}

/**
 * @return list<string>
 */
function apaczkaInstallHeadings(): array
{
    $lines = explode("\n", apaczkaPackageFile('INSTALL.md'));

    return array_values(array_map(
        static fn (string $line): string => trim(substr($line, 3)),
        array_filter($lines, static fn (string $line): bool => str_starts_with($line, '## ')),
    ));
}

/**
 * @return array<string, string> check id => the section it must name
 */
function apaczkaExpectedInstallSections(): array
{
    return [
        'apaczka.credentials' => 'Credentials',
        'apaczka.api_reachable' => 'Credentials',
        'apaczka.services_synced' => 'Services sync',
        'apaczka.services_fresh' => 'Services sync',
        'apaczka.handlers_registered' => 'Services sync',
        'apaczka.bound_service_missing' => 'Bind the row',
        'apaczka.no_bound_row' => 'Bind the row',
        'apaczka.row_zone_rate' => 'Bind the row',
        'apaczka.points_synced' => 'Points sync',
        'apaczka.points_shrunk' => 'Points sync',
        'apaczka.sender_incomplete' => 'Settings page',
        'apaczka.cod_bank_account' => 'Settings page',
        'apaczka.cod_limit_default' => 'Settings page',
        'apaczka.cod_capable' => 'Services sync',
        'apaczka.webhook' => 'Webhook',
        'apaczka.schedule' => 'Schedule',
        'apaczka.host.structured_address' => 'Structured alternative address',
        'apaczka.privacy' => 'Privacy',
        'apaczka.doctor_failed' => 'Migrations',
    ];
}

it('lists exactly the INSTALL.md sections an installing agent walks through', function (): void {
    expect(apaczkaInstallHeadings())->toBe([
        'Stop conditions',
        'Step 0: Read-only check',
        'Composer',
        'Boost (only if boost.json exists)',
        'Migrations',
        'Credentials',
        'Services sync',
        'Bind the row',
        'Markup',
        'Points sync',
        'Host adoption',
        'Structured alternative address',
        'Settings page',
        'Webhook',
        'Schedule',
        'Privacy',
        'Verify',
        'Recovery',
    ]);
});

it('names an INSTALL.md section in every check the Apaczka doctor can report', function (): void {
    $source = apaczkaPackageFile('src/Doctor/ApaczkaDoctor.php');
    $blocks = preg_split('/new DoctorCheck\(/', $source) ?: [];
    array_shift($blocks);

    expect($blocks)->not->toBeEmpty();

    foreach ($blocks as $block) {
        expect($block)->toContain('installSection: ');
    }

    preg_match_all("/id: '(apaczka\\.[a-z_.]+)'/", $source, $matches);

    expect(array_values(array_unique($matches[1])))->toEqualCanonicalizing(array_keys(apaczkaExpectedInstallSections()));
});

it('points every Apaczka check at its INSTALL.md heading', function (Closure $arrange): void {
    ApaczkaTesting::configure(credentials: false);
    Cache::forget(HandlerRegistrar::CACHE_KEY);
    $arrange();

    $headings = apaczkaInstallHeadings();
    $checks = app(ApaczkaDoctor::class)->doctorChecks();
    $failing = array_filter($checks, static fn (DoctorCheck $check): bool => !$check->passed);

    expect($failing)->not->toBeEmpty();

    foreach ($checks as $check) {
        expect($check->installSection)->not->toBeNull("{$check->id} names no INSTALL.md section")
            ->and($headings)->toContain($check->installSection)
            ->and($check->installSection)->toBe(apaczkaExpectedInstallSections()[$check->id] ?? null, $check->id);
    }
})->with([
    'nothing installed, free-text host' => [static function (): void {
        Schema::table('orders', static function (Blueprint $table): void {
            $table->dropColumn(['shipping_street', 'shipping_postal_code', 'shipping_city']);
        });
    }],
    'credentials refused, broken bindings' => [static function (): void {
        ApaczkaTesting::configure();
        Http::fake([ApaczkaTesting::url('me/') => Http::response(['status' => 401, 'message' => 'Unauthorized', 'response' => null])]);
        config([
            'coreshop-shipping.payment_rules.on_delivery_payment_ids' => [2],
            'coreshop-shipping.payment_rules.on_delivery_by_handler' => ['apaczka_*' => 2],
        ]);

        $base = ['supplier' => 'DHL', 'active' => true, 'synced_at' => now()->subDays(5)];
        ApaczkaService::query()->create([...$base, 'service_id' => '21', 'name' => 'Gone', 'active' => false]);
        ApaczkaService::query()->create([...$base, 'service_id' => '30', 'name' => 'Point', 'door_to_point' => true, 'points_type' => 'INPOST']);
        ApaczkaService::query()->create([...$base, 'service_id' => '41', 'name' => 'Courier COD', 'door_to_door' => true, 'cod_capable' => true]);

        foreach (['apaczka_21', 'apaczka_30', 'apaczka_41'] as $handler) {
            Shipping::factory()->withHandler($handler)->create();
        }

        SystemSetting::query()->create([
            'key' => 'apaczka.points_sync',
            'name' => 'Apaczka last points sync',
            'value' => json_encode(['types' => ['INPOST' => ['count' => 0, 'previous_count' => 900, 'synced_at' => now()->toIso8601String(), 'shrunk' => true]]], JSON_THROW_ON_ERROR),
        ]);

        $country = Country::query()->where('short_code', 'PL')->first() ?? Country::factory()->create(['short_code' => 'PL']);
        Order::factory()->create(['country_id' => $country->id, 'shipping_street' => null, 'data' => ['shipping_destination' => ['is_alternative' => true]]]);
    }],
    'package tables missing' => [static function (): void {
        Schema::drop('apaczka_services');
    }],
]);

it('names the Structured alternative address section in the guideline and the install skill', function (): void {
    $sentence = 'This package needs the host change in INSTALL.md section **Structured alternative address**. Doctor id `apaczka.host.structured_address` fails until it is done.';

    foreach (['resources/boost/guidelines/core.blade.php', 'resources/boost/skills/coreshop-apaczka-install/SKILL.md'] as $path) {
        expect(apaczkaPackageFile($path))->toContain($sentence);
    }

    $install = apaczkaPackageFile('INSTALL.md');
    $section = substr($install, (int) strpos($install, "\n## Structured alternative address\n"));
    $section = substr($section, 0, (int) strpos($section, "\n## ", 5));

    expect($section)->toContain('### Detect')
        ->toContain('### Convert')
        ->toContain('vendor/core45/coreshop-shipping-core/INSTALL.md')
        ->toContain('`apaczka.host.structured_address` is `[PASS]`');
});
