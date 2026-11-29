<?php

declare(strict_types=1);

use App\Models\Shipping;
use Core45\Apaczka\Models\ApaczkaShippingRow;
use Core45\Apaczka\Tests\Support\ApaczkaTesting;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    ApaczkaTesting::configure();
});

it('unbinds a row and keeps its shipments', function (): void {
    $row = Shipping::factory()->withHandler('apaczka_41')->create();
    $other = Shipping::factory()->withHandler('apaczka_42')->create();
    $inpost = Shipping::factory()->withHandler('inpost_locker')->create();
    ApaczkaShippingRow::query()->create(['shipping_id' => $row->id]);
    ApaczkaShippingRow::query()->create(['shipping_id' => $other->id]);

    $this->artisan('apaczka:uninstall', ['--shipping-id' => [$row->id]])->assertSuccessful();

    expect(Shipping::query()->findOrFail($row->id)->handler)->toBeNull()
        ->and(Shipping::query()->findOrFail($other->id)->handler)->toBe('apaczka_42')
        ->and(Shipping::query()->findOrFail($inpost->id)->handler)->toBe('inpost_locker')
        ->and(ApaczkaShippingRow::query()->pluck('shipping_id')->all())->toBe([$other->id])
        ->and(DB::getSchemaBuilder()->hasTable('shipments'))->toBeTrue();
});

it('warns per unbound row that it stays active', function (): void {
    $row = Shipping::factory()->withHandler('apaczka_41')->create();

    $this->artisan('apaczka:uninstall')
        ->expectsOutputToContain("shippings row {$row->id} stays active")
        ->assertSuccessful();
});

it('unbinds every Apaczka row without --shipping-id', function (): void {
    $a = Shipping::factory()->withHandler('apaczka_41')->create();
    $b = Shipping::factory()->withHandler('apaczka_42')->create();
    $lookalike = Shipping::factory()->withHandler('apaczkaX41')->create();

    $this->artisan('apaczka:uninstall')->assertSuccessful();

    expect(Shipping::query()->whereIn('id', [$a->id, $b->id])->whereNotNull('handler')->count())->toBe(0)
        ->and(Shipping::query()->findOrFail($lookalike->id)->handler)->toBe('apaczkaX41');
});

it('changes nothing on --dry-run and refuses a row that is not bound to Apaczka', function (): void {
    $row = Shipping::factory()->withHandler('apaczka_41')->create();
    $zone = Shipping::factory()->create();
    ApaczkaShippingRow::query()->create(['shipping_id' => $row->id]);

    $this->artisan('apaczka:uninstall', ['--dry-run' => true])->assertSuccessful();
    expect(Shipping::query()->findOrFail($row->id)->handler)->toBe('apaczka_41')
        ->and(ApaczkaShippingRow::query()->count())->toBe(1);

    $this->artisan('apaczka:uninstall', ['--shipping-id' => [$zone->id]])->assertFailed();
});
