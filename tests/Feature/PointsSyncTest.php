<?php

declare(strict_types=1);

use App\Models\Shipping;
use App\Models\SystemSetting;
use Core45\Apaczka\Api\ApaczkaException;
use Core45\Apaczka\Models\ApaczkaPoint;
use Core45\Apaczka\Models\ApaczkaService;
use Core45\Apaczka\Points\PointsSynchronizer;
use Core45\Apaczka\Tests\Support\ApaczkaTesting;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    ApaczkaTesting::configure();
});

function apaczkaFakePoints(string $type, array $points, int $status = 200): void
{
    // A fresh factory: the first matching fake of a factory always wins.
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake([ApaczkaTesting::url("points/{$type}/") => Http::response([
        'status' => 200,
        'message' => 'Success',
        'response' => ['points' => $points],
    ], $status)]);
}

function apaczkaApiPoint(string|int $id, array $overrides = []): array
{
    return [
        'type' => 'INPOST',
        'name' => "Paczkomat {$id}",
        'foreign_address_id' => $id,
        'address' => ['street' => 'Dluga', 'house_number' => '5', 'line1' => 'Dluga 5', 'postal_code' => '30-415', 'city' => 'Krakow', 'country_code' => 'PL'],
        'option_cod' => true,
        ...$overrides,
    ];
}

function apaczkaPointsOf(array $ids, array $overrides = []): array
{
    $ids = array_map(strval(...), $ids);
    // The API returns a 1-indexed object map.
    $points = [];
    foreach (array_values($ids) as $index => $id) {
        $points[$index + 1] = apaczkaApiPoint($id, $overrides);
    }

    return $points;
}

function apaczkaBoundService(string $id, ?string $pointsType): ApaczkaService
{
    $service = ApaczkaService::query()->create(['service_id' => $id, 'name' => "Service {$id}", 'supplier' => 'X', 'door_to_point' => $pointsType !== null, 'points_type' => $pointsType]);
    Shipping::factory()->withName("Row {$id}")->create(['handler' => "apaczka_{$id}"]);

    return $service;
}

it('upserts the points of a bound service type', function (): void {
    apaczkaFakePoints('INPOST', apaczkaPointsOf(['P1', 'P2']));

    expect(app(PointsSynchronizer::class)->sync('INPOST'))->toBe(2);

    apaczkaFakePoints('INPOST', [1 => apaczkaApiPoint('P1', ['name' => 'Renamed', 'option_cod' => false]), 2 => apaczkaApiPoint('P2')]);
    app(PointsSynchronizer::class)->sync('INPOST');

    $first = ApaczkaPoint::query()->where('code', 'P1')->sole();
    expect(ApaczkaPoint::query()->count())->toBe(2)
        ->and($first->name)->toBe('Renamed')
        ->and($first->cod)->toBeFalse()
        ->and($first->operating)->toBeTrue()
        ->and($first->postcode)->toBe('30-415')
        ->and($first->country_code)->toBe('PL')
        ->and($first->synced_at)->not->toBeNull();
});

it('marks points missing from the latest list as not operating', function (): void {
    apaczkaFakePoints('INPOST', apaczkaPointsOf(['P1', 'P2', 'P3']));
    app(PointsSynchronizer::class)->sync('INPOST');

    apaczkaFakePoints('INPOST', apaczkaPointsOf(['P1', 'P2']));
    app(PointsSynchronizer::class)->sync('INPOST');

    $gone = ApaczkaPoint::query()->where('code', 'P3')->sole();
    expect($gone->operating)->toBeFalse()
        ->and($gone->missing_since)->not->toBeNull()
        ->and(ApaczkaPoint::query()->where('code', 'P1')->sole()->operating)->toBeTrue();

    apaczkaFakePoints('INPOST', apaczkaPointsOf(['P1', 'P2', 'P3']));
    app(PointsSynchronizer::class)->sync('INPOST');

    $back = $gone->refresh();
    expect($back->operating)->toBeTrue()->and($back->missing_since)->toBeNull();
});

it('keeps points operating when the list is empty or under half the previous count', function (): void {
    apaczkaFakePoints('INPOST', apaczkaPointsOf(range(1, 10)));
    app(PointsSynchronizer::class)->sync('INPOST');

    apaczkaFakePoints('INPOST', []);
    app(PointsSynchronizer::class)->sync('INPOST');
    expect(ApaczkaPoint::query()->where('operating', true)->count())->toBe(10);

    apaczkaFakePoints('INPOST', apaczkaPointsOf(range(1, 4)));
    app(PointsSynchronizer::class)->sync('INPOST');
    expect(ApaczkaPoint::query()->where('operating', true)->count())->toBe(10);

    $recorded = json_decode((string) SystemSetting::query()->where('key', 'apaczka.points_sync')->value('value'), true);
    expect($recorded)->toMatchArray(['count' => 4, 'previous_count' => 10, 'points_type' => 'INPOST', 'shrunk' => true])
        ->and($recorded['synced_at'])->not->toBeEmpty();

    apaczkaFakePoints('INPOST', apaczkaPointsOf(range(1, 6)));
    app(PointsSynchronizer::class)->sync('INPOST');
    expect(ApaczkaPoint::query()->where('operating', true)->count())->toBe(6);
});

it('syncs only the points types of services bound to shipping rows', function (): void {
    apaczkaBoundService('30', 'INPOST');
    ApaczkaService::query()->create(['service_id' => '31', 'name' => 'Unbound', 'supplier' => 'X', 'door_to_point' => true, 'points_type' => 'DPD']);
    apaczkaBoundService('21', null);
    apaczkaFakePoints('INPOST', apaczkaPointsOf(['P1']));

    $this->artisan('apaczka:sync-points')->assertSuccessful();

    Http::assertSentCount(1);
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'points/INPOST/'));
    expect(ApaczkaPoint::query()->count())->toBe(1);
});

it('keeps existing points when the API call fails', function (): void {
    apaczkaFakePoints('INPOST', apaczkaPointsOf(['P1', 'P2']));
    app(PointsSynchronizer::class)->sync('INPOST');

    apaczkaFakePoints('INPOST', [], 500);

    expect(fn () => app(PointsSynchronizer::class)->sync('INPOST'))->toThrow(ApaczkaException::class)
        ->and(ApaczkaPoint::query()->where('operating', true)->count())->toBe(2);

    apaczkaBoundService('30', 'INPOST');
    $this->artisan('apaczka:sync-points')->assertFailed();
    expect(ApaczkaPoint::query()->where('operating', true)->count())->toBe(2);
});

it('keeps a shrink of one type visible after a healthy sync of another', function (): void {
    apaczkaFakePoints('INPOST', apaczkaPointsOf(range(1, 10)));
    app(PointsSynchronizer::class)->sync('INPOST');
    apaczkaFakePoints('INPOST', apaczkaPointsOf(range(1, 3)));
    app(PointsSynchronizer::class)->sync('INPOST');
    apaczkaFakePoints('DPD', apaczkaPointsOf(['D1', 'D2'], ['type' => 'DPD']));
    app(PointsSynchronizer::class)->sync('DPD');

    $recorded = json_decode((string) SystemSetting::query()->where('key', 'apaczka.points_sync')->value('value'), true);
    expect($recorded['points_type'])->toBe('DPD')
        ->and($recorded['shrunk'])->toBeFalse()
        ->and($recorded['types']['INPOST'])->toMatchArray(['count' => 3, 'previous_count' => 10, 'shrunk' => true])
        ->and($recorded['types']['DPD'])->toMatchArray(['count' => 2, 'shrunk' => false]);
});
