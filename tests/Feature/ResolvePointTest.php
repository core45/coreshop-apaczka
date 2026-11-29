<?php

declare(strict_types=1);

use Core45\Apaczka\Handlers\ApaczkaServiceHandler;
use Core45\Apaczka\Models\ApaczkaPoint;
use Core45\Apaczka\Services\ApaczkaServiceData;
use Core45\Shipping\DeliveryPoint;

function apaczkaLockerHandler(string $pointsType = 'INPOST'): ApaczkaServiceHandler
{
    return new ApaczkaServiceHandler(new ApaczkaServiceData('30', 'InPost Paczkomat', 'INPOST', true, false, false, true, true, false, true, $pointsType));
}

function apaczkaStorePoint(string $code, array $attributes = []): ApaczkaPoint
{
    return ApaczkaPoint::query()->create([
        'points_type' => 'INPOST',
        'code' => $code,
        'supplier' => 'INPOST',
        'name' => 'Paczkomat KRA01',
        'street' => 'Dluga 5',
        'postcode' => '30-415',
        'city' => 'Krakow',
        'country_code' => 'PL',
        'cod' => true,
        'operating' => true,
        'synced_at' => now(),
        ...$attributes,
    ]);
}

it('resolves an operating point with its cash on delivery flag', function (): void {
    apaczkaStorePoint('KRA01');
    apaczkaStorePoint('KRA02', ['cod' => false]);

    $point = apaczkaLockerHandler()->resolvePoint('KRA01');
    $noCod = apaczkaLockerHandler()->resolvePoint('KRA02');

    expect($point)->toBeInstanceOf(DeliveryPoint::class)
        ->and($point->handler)->toBe('apaczka_30')
        ->and($point->code)->toBe('KRA01')
        ->and($point->label)->toBe('Paczkomat KRA01')
        ->and($point->addressLines)->toBe(['Dluga 5', '30-415 Krakow'])
        ->and($point->city)->toBe('Krakow')
        ->and($point->postcode)->toBe('30-415')
        ->and($point->country)->toBe('PL')
        ->and($point->meta)->toBe([DeliveryPoint::META_CASH_ON_DELIVERY => true, 'supplier' => 'INPOST'])
        ->and($point->allowsCashOnDelivery())->toBeTrue()
        ->and($noCod->meta[DeliveryPoint::META_CASH_ON_DELIVERY])->toBeFalse()
        ->and($noCod->allowsCashOnDelivery())->toBeFalse();
});

it('returns null for an unknown, other-type or not operating point', function (): void {
    apaczkaStorePoint('GONE', ['operating' => false]);
    apaczkaStorePoint('DPD1', ['points_type' => 'DPD']);

    expect(apaczkaLockerHandler()->resolvePoint('NOPE'))->toBeNull()
        ->and(apaczkaLockerHandler()->resolvePoint('GONE'))->toBeNull()
        ->and(apaczkaLockerHandler()->resolvePoint('DPD1'))->toBeNull()
        ->and(apaczkaLockerHandler()->resolvePoint('  '))->toBeNull()
        ->and(apaczkaLockerHandler('')->resolvePoint('DPD1'))->toBeNull();
});
