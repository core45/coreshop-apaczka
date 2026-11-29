<?php

declare(strict_types=1);

use Core45\Apaczka\Handlers\ApaczkaServiceHandler;
use Core45\Apaczka\Services\ApaczkaServiceData;
use Core45\Apaczka\Support\WebhookSecret;
use Core45\Apaczka\Tests\Support\ApaczkaTesting;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Models\ShipmentEvent;
use Core45\Shipping\ShippingHandlerRegistry;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-01 10:00:00');

    app()->forgetInstance(ShippingHandlerRegistry::class);
    app()->singleton(ShippingHandlerRegistry::class);
    app(ShippingHandlerRegistry::class)->extend(apaczkaTrackingHandler());
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function apaczkaTrackingHandler(): ApaczkaServiceHandler
{
    return new ApaczkaServiceHandler(new ApaczkaServiceData(
        serviceId: '21',
        name: 'Service 21',
        supplier: 'DHL',
        domestic: true,
        pickupCourier: true,
        doorToDoor: true,
        doorToPoint: false,
        pointToPoint: false,
        pointToDoor: false,
        codCapable: true,
        pointsType: null,
    ));
}

/**
 * @param  array<string, mixed>  $attributes
 */
function apaczkaTrackingShipment(string $id, array $attributes = []): Shipment
{
    return Shipment::factory()->create([
        'order_id' => null,
        'handler' => 'apaczka_21',
        'external_id' => $id,
        'tracking_number' => 'WB'.$id,
        'status' => ShipmentStatus::Created,
        'carrier_status' => 'NEW',
        ...$attributes,
    ]);
}

/**
 * @param  array<string, mixed>  $response
 */
function apaczkaTrackingAnswer(array $response): PromiseInterface
{
    return Http::response(['status' => 200, 'message' => '', 'response' => $response]);
}

/**
 * @return list<string>
 */
function apaczkaTrackingRoutes(): array
{
    return Http::recorded()
        ->map(static fn (array $pair): string => str_replace(ApaczkaTesting::url(''), '', $pair[0]->url()))
        ->values()
        ->all();
}

it('polls tracking for open Apaczka shipments only', function (): void {
    ApaczkaTesting::configure(sandbox: false);
    config(['apaczka.tracking_url' => 'https://track.example.com/?waybill={waybill}']);
    Http::fake([
        ApaczkaTesting::url('tracking/WB9001/') => apaczkaTrackingAnswer(['service' => 'DHL', 'data' => [
            ['status' => 'IN_TRANSIT', 'status_original' => 'W drodze', 'description' => 'In transit', 'place' => 'Kraków', 'updated_at' => '2026-12-01T08:15:00+00:00'],
            ['status' => 'PICKUP', 'status_original' => 'Odebrana', 'description' => 'Picked up', 'place' => 'Kraków', 'updated_at' => '2026-11-30T15:00:00+00:00'],
        ]]),
    ]);

    $open = apaczkaTrackingShipment('9001');
    $delivered = apaczkaTrackingShipment('9002', ['status' => ShipmentStatus::Delivered]);
    $cancelled = apaczkaTrackingShipment('9003', ['status' => ShipmentStatus::Cancelled]);
    $otherCarrier = apaczkaTrackingShipment('9004', ['handler' => 'inpost_locker']);
    $wildcard = apaczkaTrackingShipment('9005', ['handler' => 'apaczkaX21']);
    $return = apaczkaTrackingShipment('9006', ['is_return' => true]);
    $unsent = apaczkaTrackingShipment('9007', ['external_id' => null]);

    $this->artisan('apaczka:refresh-shipments')->assertSuccessful();

    $open->refresh();

    expect(apaczkaTrackingRoutes())->toBe(['tracking/WB9001/'])
        ->and($open->status)->toBe(ShipmentStatus::InTransit)
        ->and($open->carrier_status)->toBe('IN_TRANSIT')
        ->and($open->confirmed_at?->utc()->toDateTimeString())->toBe('2026-11-30 15:00:00')
        ->and(ShipmentEvent::query()->where('shipment_id', $open->id)->count())->toBe(2)
        ->and(ShipmentEvent::query()->whereIn('shipment_id', [$delivered->id, $cancelled->id, $otherCarrier->id, $wildcard->id, $return->id, $unsent->id])->count())->toBe(0)
        ->and(apaczkaTrackingHandler()->trackingUrl($open))->toBe('https://track.example.com/?waybill=WB9001');

    config(['apaczka.tracking_url' => null]);

    expect(apaczkaTrackingHandler()->trackingUrl($open))->toBeNull();
});

it('drops a lagging order/{id}/ status so later pushes still apply', function (): void {
    ApaczkaTesting::configure(sandbox: true);
    Http::fake([ApaczkaTesting::url('order/9001/') => apaczkaTrackingAnswer(['order' => ['id' => 9001, 'status' => 'READY_TO_SEND', 'waybill_number' => 'WB9001']])]);
    $shipment = apaczkaTrackingShipment('9001', ['status' => ShipmentStatus::InTransit, 'carrier_status' => 'ON_THE_WAY']);

    $this->artisan('apaczka:refresh-shipments')->assertSuccessful();

    expect($shipment->fresh()->status)->toBe(ShipmentStatus::InTransit)
        ->and($shipment->fresh()->carrier_status)->toBe('ON_THE_WAY')
        ->and(ShipmentEvent::query()->where('shipment_id', $shipment->id)->count())->toBe(0);

    // A push from before the poll time still moves the shipment on.
    $push = json_encode(['orderNumber' => '9001', 'statuses' => [['status' => 'READY_TO_PICKUP', 'updatedAt' => '2026-12-01T10:30:00']]], JSON_THROW_ON_ERROR);
    $signature = hash_hmac('sha256', ApaczkaTesting::APP_ID.'::'.$push.':', ApaczkaTesting::APP_SECRET);

    $this->call('POST', '/webhooks/apaczka/'.WebhookSecret::path(), [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"signature":"'.$signature.'","response":'.$push.'}')->assertOk();

    expect($shipment->fresh()->status)->toBe(ShipmentStatus::ReadyForPickup);
});

it('skips unfinished shipments with no news for apaczka.refresh.max_age_days', function (): void {
    ApaczkaTesting::configure(sandbox: true);
    config(['apaczka.refresh.max_age_days' => 45]);
    Http::fake([ApaczkaTesting::url('order/*') => apaczkaTrackingAnswer(['order' => ['id' => 1, 'status' => 'NEW']])]);

    $stale = apaczkaTrackingShipment('9001', ['created_at' => now()->subDays(60)]);
    $recentEvent = apaczkaTrackingShipment('9002', ['created_at' => now()->subDays(60)]);
    ShipmentEvent::query()->create(['shipment_id' => $recentEvent->id, 'carrier_status' => 'NEW', 'occurred_at' => now()->subDays(3), 'status' => ShipmentStatus::Created, 'payload' => [], 'is_local' => false]);
    apaczkaTrackingShipment('9003', ['created_at' => now()->subDays(10)]);

    $this->artisan('apaczka:refresh-shipments')
        ->expectsOutputToContain('1 skipped')
        ->assertSuccessful();

    expect(apaczkaTrackingRoutes())->toBe(['order/9002/', 'order/9003/'])
        ->and(ShipmentEvent::query()->where('shipment_id', $stale->id)->count())->toBe(0);
});

it('uses order/{id}/ in the sandbox', function (): void {
    ApaczkaTesting::configure(sandbox: true);
    Http::fake([
        ApaczkaTesting::url('order/9001/') => apaczkaTrackingAnswer(['order' => ['id' => 9001, 'status' => 'READY_TO_SEND', 'waybill_number' => 'WB9001']]),
        ApaczkaTesting::url('order/9008/') => apaczkaTrackingAnswer(['order' => ['id' => 9008, 'status' => 'NEW', 'waybill_number' => 'WB9008']]),
    ]);

    $shipment = apaczkaTrackingShipment('9001');
    // In production too, a shipment without a waybill yet is read by order id.
    $noWaybill = apaczkaTrackingShipment('9008', ['tracking_number' => null]);

    $this->artisan('apaczka:refresh-shipments')->assertSuccessful();
    $this->artisan('apaczka:refresh-shipments')->assertSuccessful();

    $shipment->refresh();

    expect(apaczkaTrackingRoutes())->toBe(['order/9001/', 'order/9008/', 'order/9001/', 'order/9008/'])
        ->and($shipment->status)->toBe(ShipmentStatus::Confirmed)
        ->and($shipment->carrier_status)->toBe('READY_TO_SEND')
        ->and(ShipmentEvent::query()->where('shipment_id', $shipment->id)->count())->toBe(1)
        ->and($noWaybill->fresh()->tracking_number)->toBe('WB9008')
        ->and(ShipmentEvent::query()->where('shipment_id', $noWaybill->id)->count())->toBe(0);

    ApaczkaTesting::configure(sandbox: false);
    Http::fake([ApaczkaTesting::url('order/9010/') => apaczkaTrackingAnswer(['order' => ['id' => 9010, 'status' => 'NEW', 'waybill_number' => '']])]);
    $production = apaczkaTrackingShipment('9010', ['tracking_number' => null]);

    expect(apaczkaTrackingHandler()->track($production)->events)->toBe([]);
    Http::assertSent(static fn (Request $request): bool => $request->url() === ApaczkaTesting::url('order/9010/'));
});

it('lets a real Delivered apply after the order/{id}/ fallback stamped with the poll time', function (): void {
    ApaczkaTesting::configure(sandbox: true);
    Http::fake([ApaczkaTesting::url('order/9001/') => apaczkaTrackingAnswer(['order' => ['id' => 9001, 'status' => 'POSTED', 'waybill_number' => 'WB9001']])]);
    $shipment = apaczkaTrackingShipment('9001');

    $this->artisan('apaczka:refresh-shipments')->assertSuccessful();

    expect($shipment->fresh()->status)->toBe(ShipmentStatus::InTransit);

    // Delivered at 10:30 Warsaw time (09:30Z), before the 10:00Z poll.
    $push = json_encode(['orderNumber' => '9001', 'statuses' => [['status' => 'DELIVERED', 'updatedAt' => '2026-12-01T10:30:00']]], JSON_THROW_ON_ERROR);
    $signature = hash_hmac('sha256', ApaczkaTesting::APP_ID.'::'.$push.':', ApaczkaTesting::APP_SECRET);

    $this->call('POST', '/webhooks/apaczka/'.WebhookSecret::path(), [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"signature":"'.$signature.'","response":'.$push.'}')->assertOk();

    expect($shipment->fresh()->status)->toBe(ShipmentStatus::Delivered);
});
