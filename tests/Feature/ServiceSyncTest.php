<?php

declare(strict_types=1);

use Core45\Apaczka\Api\ApaczkaException;
use Core45\Apaczka\Console\SyncServicesCommand;
use Core45\Apaczka\Handlers\HandlerRegistrar;
use Core45\Apaczka\Models\ApaczkaService;
use Core45\Apaczka\Services\ServiceSynchronizer;
use Core45\Apaczka\Tests\Support\ApaczkaTesting;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    ApaczkaTesting::configure();
});

function fakeServiceStructure(array $services): void
{
    // A fresh factory: the first matching fake of a factory always wins.
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake([ApaczkaTesting::url('service_structure/') => Http::response([
        'status' => 200,
        'message' => 'Success',
        'response' => ['services' => $services],
    ])]);
}

it('stores the account services and skips Allegro-only ones', function (): void {
    fakeServiceStructure([
        ['service_id' => '21', 'name' => 'DHL Krajowy', 'supplier' => 'DHL', 'domestic' => 1, 'pickup_courier' => 1, 'door_to_door' => 1, 'door_to_point' => 0, 'point_to_point' => 0, 'point_to_door' => 0],
        ['service_id' => '30', 'name' => 'InPost Paczkomat', 'supplier' => 'INPOST', 'domestic' => 1, 'door_to_point' => 1, 'point_to_point' => 1, 'options' => ['COD' => []], 'points_type' => 'INPOST'],
        ['service_id' => '99', 'name' => 'Allegro One Kurier', 'supplier' => 'ALLEGRO', 'door_to_door' => 1],
    ]);

    $result = app(ServiceSynchronizer::class)->sync();

    expect($result)->toBe(['created' => 2, 'updated' => 0, 'deactivated' => 0, 'skipped_allegro' => 1])
        ->and(ApaczkaService::query()->pluck('service_id')->all())->toEqualCanonicalizing(['21', '30']);

    $locker = ApaczkaService::query()->where('service_id', '30')->firstOrFail();
    expect($locker->door_to_point)->toBeTrue()
        ->and($locker->cod_capable)->toBeTrue()
        ->and($locker->points_type)->toBe('INPOST')
        ->and($locker->active)->toBeTrue()
        ->and($locker->synced_at)->not->toBeNull();
});

it('reads the service code from id when service_id is absent', function (): void {
    fakeServiceStructure([['id' => 77, 'name' => 'UPS Standard', 'supplier' => 'UPS', 'door_to_door' => 1]]);

    $result = app(ServiceSynchronizer::class)->sync();

    expect($result['created'])->toBe(1)
        ->and(ApaczkaService::query()->where('service_id', '77')->exists())->toBeTrue();
});

it('deactivates a service the account no longer offers', function (): void {
    fakeServiceStructure([['service_id' => '21', 'name' => 'DHL Krajowy', 'supplier' => 'DHL', 'domestic' => 1, 'pickup_courier' => 1, 'door_to_door' => 1, 'door_to_point' => 0, 'point_to_point' => 0, 'point_to_door' => 0], ['service_id' => '22', 'name' => 'DHL Express', 'supplier' => 'DHL', 'domestic' => 1, 'pickup_courier' => 1, 'door_to_door' => 1, 'door_to_point' => 0, 'point_to_point' => 0, 'point_to_door' => 0]]);
    app(ServiceSynchronizer::class)->sync();

    fakeServiceStructure([['service_id' => '21', 'name' => 'DHL Krajowy', 'supplier' => 'DHL', 'domestic' => 1, 'pickup_courier' => 1, 'door_to_door' => 1, 'door_to_point' => 0, 'point_to_point' => 0, 'point_to_door' => 0]]);
    $result = app(ServiceSynchronizer::class)->sync();

    expect($result)->toMatchArray(['created' => 0, 'updated' => 1, 'deactivated' => 1])
        ->and(ApaczkaService::query()->where('service_id', '22')->firstOrFail()->active)->toBeFalse()
        ->and(ApaczkaService::query()->where('service_id', '21')->firstOrFail()->active)->toBeTrue();
});

it('forgets the registration cache after a sync', function (): void {
    Cache::put(HandlerRegistrar::CACHE_KEY, [['stale' => true]], 3600);
    fakeServiceStructure([['service_id' => '21', 'name' => 'DHL Krajowy', 'supplier' => 'DHL', 'domestic' => 1, 'pickup_courier' => 1, 'door_to_door' => 1, 'door_to_point' => 0, 'point_to_point' => 0, 'point_to_door' => 0]]);

    app(ServiceSynchronizer::class)->sync();

    expect(Cache::has(HandlerRegistrar::CACHE_KEY))->toBeFalse();
});

it('refuses a response without a services list and changes nothing', function (): void {
    fakeServiceStructure([['service_id' => '21', 'name' => 'DHL Krajowy', 'supplier' => 'DHL']]);
    app(ServiceSynchronizer::class)->sync();
    Cache::put(HandlerRegistrar::CACHE_KEY, [['kept' => true]], 3600);

    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake([ApaczkaTesting::url('service_structure/') => Http::response(['status' => 200, 'message' => '', 'response' => ['options' => []]])]);

    expect(fn () => app(ServiceSynchronizer::class)->sync())->toThrow(ApaczkaException::class)
        ->and(ApaczkaService::query()->where('active', true)->count())->toBe(1)
        ->and(Cache::has(HandlerRegistrar::CACHE_KEY))->toBeTrue();
});

it('deactivates nothing and keeps the cache when Apaczka returns zero services', function (): void {
    fakeServiceStructure([['service_id' => '21', 'name' => 'DHL Krajowy', 'supplier' => 'DHL']]);
    app(ServiceSynchronizer::class)->sync();
    Cache::put(HandlerRegistrar::CACHE_KEY, [['kept' => true]], 3600);

    fakeServiceStructure([]);

    expect(fn () => app(ServiceSynchronizer::class)->sync())->toThrow(ApaczkaException::class, 'no services')
        ->and(ApaczkaService::query()->where('active', true)->count())->toBe(1)
        ->and(Cache::has(HandlerRegistrar::CACHE_KEY))->toBeTrue();
});

it('exits non-zero with a clear message when Apaczka returns zero services', function (): void {
    fakeServiceStructure([]);

    $this->artisan(SyncServicesCommand::NAME)
        ->expectsOutputToContain('no services')
        ->assertExitCode(1);
});
