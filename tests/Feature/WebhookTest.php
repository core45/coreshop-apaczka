<?php

declare(strict_types=1);

use Core45\Apaczka\Handlers\ApaczkaServiceHandler;
use Core45\Apaczka\Services\ApaczkaServiceData;
use Core45\Apaczka\Settings\ApaczkaSettings;
use Core45\Apaczka\Shipments\OrderPayload;
use Core45\Apaczka\Support\WebhookSecret;
use Core45\Apaczka\Tests\Support\ApaczkaTesting;
use Core45\Apaczka\Tracking\WarsawTime;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Models\ShipmentEvent;
use Core45\Shipping\Pricing\Parcel;
use Core45\Shipping\ShippingHandlerRegistry;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    ApaczkaTesting::configure();
    Http::fake();

    app()->forgetInstance(ShippingHandlerRegistry::class);
    app()->singleton(ShippingHandlerRegistry::class);
    app(ShippingHandlerRegistry::class)->extend(apaczkaWebhookHandler());
});

function apaczkaWebhookHandler(): ApaczkaServiceHandler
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
function apaczkaWebhookShipment(array $attributes = []): Shipment
{
    return Shipment::factory()->create([
        'order_id' => null,
        'handler' => 'apaczka_21',
        'external_id' => '9001',
        'tracking_number' => 'WB9001',
        'status' => ShipmentStatus::Created,
        'carrier_status' => 'NEW',
        ...$attributes,
    ]);
}

/**
 * @param  list<array{0: string, 1: string}>  $statuses  [status, updatedAt] pairs
 */
function apaczkaWebhookResponse(array $statuses, string $orderNumber = '9001'): string
{
    return json_encode([
        'orderNumber' => $orderNumber,
        'statuses' => array_map(static fn (array $status): array => [
            'status' => $status[0],
            'updatedAt' => $status[1],
            'trackingOperatorStatuses' => [['status' => 'IT', 'description' => 'In transit', 'place' => 'Warszawa', 'updatedAt' => $status[1]]],
        ], $statuses),
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * The documented push signature over the exact response text.
 */
function apaczkaWebhookSign(string $responseJson): string
{
    return hash_hmac('sha256', ApaczkaTesting::APP_ID.'::'.$responseJson.':', ApaczkaTesting::APP_SECRET);
}

/**
 * Posts a raw JSON body {"signature": ..., "response": <responseJson>} to the webhook.
 */
function apaczkaWebhookPost(mixed $test, string $responseJson, ?string $signature = null, ?string $path = null): TestResponse
{
    $body = '{"signature":'.json_encode($signature ?? apaczkaWebhookSign($responseJson)).',"response":'.$responseJson.'}';

    return apaczkaWebhookPostBody($test, $body, $path);
}

function apaczkaWebhookPostBody(mixed $test, string $body, ?string $path = null): TestResponse
{
    return $test->call('POST', '/webhooks/apaczka/'.($path ?? WebhookSecret::path()), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body);
}

it('sets push_tracking_url to the signed webhook route', function (): void {
    $service = apaczkaWebhookHandler()->service();
    $build = static fn (): array => OrderPayload::forShipment(
        service: $service,
        settings: app(ApaczkaSettings::class),
        receiver: ['name' => 'Anna Nowak', 'postal_code' => '30-415', 'city' => 'Kraków', 'country_code' => 'PL'],
        parcels: [new Parcel(null, null, null, null)],
        pickup: ['type' => 'SELF'],
        reference: 'REF-1',
    );
    $token = substr(hash_hmac('sha256', 'coreshop-apaczka-webhook', ApaczkaTesting::APP_SECRET), 0, 40);

    expect(WebhookSecret::path())->toBe($token)
        ->and($build()['push_tracking_url'])->toBe(route('apaczka.webhook', $token))
        ->and($build()['push_tracking_url'])->toEndWith('/webhooks/apaczka/'.$token);

    ApaczkaTesting::configure(credentials: false);

    expect(WebhookSecret::path())->toBe('')
        ->and($build())->not->toHaveKey('push_tracking_url');
});

it('applies a signed push and answers 200', function (): void {
    $shipment = apaczkaWebhookShipment();
    $response = apaczkaWebhookResponse([['READY_TO_SEND', '2026-12-01T10:00:00'], ['ON_THE_WAY', '2026-12-01T12:15:00']]);

    apaczkaWebhookPost($this, $response)->assertOk();

    $shipment->refresh();

    expect($shipment->status)->toBe(ShipmentStatus::InTransit)
        ->and($shipment->carrier_status)->toBe('ON_THE_WAY')
        ->and($shipment->confirmed_at?->utc()->toDateTimeString())->toBe('2026-12-01 09:00:00')
        ->and(ShipmentEvent::query()->where('shipment_id', $shipment->id)->pluck('carrier_status')->sort()->values()->all())->toBe(['ON_THE_WAY', 'READY_TO_SEND']);
    Http::assertNothingSent();
});

it('records a repeated push once', function (): void {
    $shipment = apaczkaWebhookShipment();
    $response = apaczkaWebhookResponse([['ON_THE_WAY', '2026-12-01T12:15:00']]);

    apaczkaWebhookPost($this, $response)->assertOk();
    apaczkaWebhookPost($this, $response)->assertOk();

    expect(ShipmentEvent::query()->where('shipment_id', $shipment->id)->count())->toBe(1)
        ->and($shipment->fresh()->status)->toBe(ShipmentStatus::InTransit);
});

it('answers 400 to a bad signature and changes nothing', function (): void {
    $shipment = apaczkaWebhookShipment();
    $signed = apaczkaWebhookResponse([['ON_THE_WAY', '2026-12-01T12:15:00']]);
    $forged = apaczkaWebhookResponse([['DELIVERED', '2026-12-01T13:00:00']]);

    apaczkaWebhookPost($this, $signed, signature: str_repeat('0', 64))->assertStatus(400);
    apaczkaWebhookPost($this, $forged, signature: apaczkaWebhookSign($signed))->assertStatus(400);
    apaczkaWebhookPostBody($this, '{"response":'.$signed.'}')->assertStatus(400);
    apaczkaWebhookPostBody($this, 'not json')->assertStatus(400);
    // A signed push with a second, forged response appended: json_decode would keep the last one.
    apaczkaWebhookPostBody($this, '{"signature":"'.apaczkaWebhookSign($signed).'","response":'.$signed.',"response":'.$forged.'}')->assertStatus(400);

    expect($shipment->fresh()->status)->toBe(ShipmentStatus::Created)
        ->and(ShipmentEvent::query()->count())->toBe(0);
});

it('answers 413 to a body over 64 KiB before reading it', function (): void {
    $shipment = apaczkaWebhookShipment();
    $response = apaczkaWebhookResponse([['ON_THE_WAY', '2026-12-01T12:15:00']]);
    $padded = substr_replace($response, str_repeat(' ', 70000), -1, 0);

    apaczkaWebhookPost($this, $padded)->assertStatus(413);

    expect($shipment->fresh()->status)->toBe(ShipmentStatus::Created)
        ->and(ShipmentEvent::query()->count())->toBe(0);
});

it('answers 200 to a signed push for an unknown shipment and changes nothing', function (): void {
    $shipment = apaczkaWebhookShipment();

    apaczkaWebhookPost($this, apaczkaWebhookResponse([['DELIVERED', '2026-12-01T12:15:00']], '777777'))->assertOk();

    expect($shipment->fresh()->status)->toBe(ShipmentStatus::Created)
        ->and(ShipmentEvent::query()->count())->toBe(0);
});

it('keeps the status of a newer push when an older one arrives later', function (): void {
    $shipment = apaczkaWebhookShipment();

    apaczkaWebhookPost($this, apaczkaWebhookResponse([['READY_TO_PICKUP', '2026-12-02T10:00:00']]))->assertOk();
    apaczkaWebhookPost($this, apaczkaWebhookResponse([['ON_THE_WAY', '2026-12-01T12:15:00']]))->assertOk();

    $shipment->refresh();

    expect($shipment->status)->toBe(ShipmentStatus::ReadyForPickup)
        ->and($shipment->carrier_status)->toBe('READY_TO_PICKUP')
        ->and(ShipmentEvent::query()->where('shipment_id', $shipment->id)->count())->toBe(2);
});

it('answers 404 to a wrong path secret', function (): void {
    $shipment = apaczkaWebhookShipment();
    $response = apaczkaWebhookResponse([['ON_THE_WAY', '2026-12-01T12:15:00']]);

    apaczkaWebhookPost($this, $response, path: str_repeat('a', 40))->assertNotFound();
    apaczkaWebhookPost($this, $response, path: 'not-a-token')->assertNotFound();

    $token = WebhookSecret::path();
    ApaczkaTesting::configure(credentials: false);
    apaczkaWebhookPost($this, $response, path: $token)->assertNotFound();

    expect($shipment->fresh()->status)->toBe(ShipmentStatus::Created)
        ->and(ShipmentEvent::query()->count())->toBe(0);
});

it('verifies the signature over the raw response text, whitespace and unicode escapes included', function (): void {
    $shipment = apaczkaWebhookShipment();
    $raw = "{ \"orderNumber\" : \"9001\",\n  \"statuses\" : [ { \"status\" : \"ON_THE_WAY\", \"updatedAt\" : \"2026-12-01T12:15:00\",\n    \"trackingOperatorStatuses\" : [ { \"status\" : \"IT\", \"description\" : \"W drodze \\u0141\\u00f3d\\u017a \\/ sortownia\", \"place\" : \"\\u0141\\u00f3d\\u017a\", \"updatedAt\" : \"2026-12-01T12:15:00\" } ] } ] }";

    apaczkaWebhookPost($this, $raw)->assertOk();

    expect($shipment->fresh()->carrier_status)->toBe('ON_THE_WAY');

    // The official SDK signs the decoded response re-encoded with unescaped unicode and slashes;
    // a push signed that way over an escaped body is accepted too.
    $second = apaczkaWebhookShipment(['external_id' => '9002', 'tracking_number' => 'WB9002']);
    $sent = str_replace('Warszawa', 'Gda\u0144sk \/ PL', apaczkaWebhookResponse([['DELIVERED', '2026-12-02T09:00:00']], '9002'));
    $sdkJson = json_encode(json_decode($sent, false), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS);

    expect($sdkJson)->not->toBe($sent);

    apaczkaWebhookPost($this, $sent, signature: apaczkaWebhookSign($sdkJson))->assertOk();

    expect($second->fresh()->status)->toBe(ShipmentStatus::Delivered);

    // A form body carries the response text verbatim.
    $third = apaczkaWebhookShipment(['external_id' => '9003', 'tracking_number' => 'WB9003']);
    $form = apaczkaWebhookResponse([['READY_TO_PICKUP', '2026-12-02T10:00:00']], '9003');

    $this->post('/webhooks/apaczka/'.WebhookSecret::path(), ['signature' => apaczkaWebhookSign($form), 'response' => $form])->assertOk();

    expect($third->fresh()->status)->toBe(ShipmentStatus::ReadyForPickup);
});

it('reads push times as Europe/Warsaw across the DST change', function (): void {
    expect(WarsawTime::parse('2026-03-29 01:30:00')->utc()->toDateTimeString())->toBe('2026-03-29 00:30:00')
        ->and(WarsawTime::parse('2026-10-25 03:30:00')->utc()->toDateTimeString())->toBe('2026-10-25 02:30:00')
        ->and(WarsawTime::parse('2026-10-25 02:30:00')->utc()->toDateTimeString())->toBe('2026-10-25 00:30:00')
        ->and(WarsawTime::parse('2026-10-25T02:30:00')->utc()->toDateTimeString())->toBe('2026-10-25 00:30:00')
        ->and(WarsawTime::parse('2026-07-01T12:00:00')->utc()->toDateTimeString())->toBe('2026-07-01 10:00:00');

    $shipment = apaczkaWebhookShipment();

    apaczkaWebhookPost($this, apaczkaWebhookResponse([
        ['POSTED', '2026-03-29T01:30:00'],
        ['ON_THE_WAY', '2026-10-25T02:30:00'],
        ['OUT_FOR_DELIVERY', '2026-10-25T03:30:00'],
    ]))->assertOk();

    $times = ShipmentEvent::query()->where('shipment_id', $shipment->id)->orderBy('occurred_at')->get()
        ->mapWithKeys(static fn (ShipmentEvent $event): array => [$event->carrier_status => $event->occurred_at->utc()->toDateTimeString()])
        ->all();

    expect($times)->toBe([
        'POSTED' => '2026-03-29 00:30:00',
        'ON_THE_WAY' => '2026-10-25 00:30:00',
        'OUT_FOR_DELIVERY' => '2026-10-25 02:30:00',
    ]);
});

it('leaves the status unchanged and logs an unknown Apaczka status', function (): void {
    Log::spy();
    $shipment = apaczkaWebhookShipment(['status' => ShipmentStatus::InTransit, 'carrier_status' => 'ON_THE_WAY']);

    apaczkaWebhookPost($this, apaczkaWebhookResponse([['TELEPORTED_IN_WEBHOOK_TEST', '2026-12-01T12:15:00']]))->assertOk();
    apaczkaWebhookPost($this, apaczkaWebhookResponse([['TELEPORTED_IN_WEBHOOK_TEST', '2026-12-01T13:15:00'], ['AVIZO', '2026-12-01T14:15:00']]))->assertOk();

    $shipment->refresh();

    expect($shipment->status)->toBe(ShipmentStatus::InTransit)
        ->and($shipment->carrier_status)->toBe('AVIZO')
        ->and(ShipmentEvent::query()->where('shipment_id', $shipment->id)->count())->toBe(3);
    Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context = []): bool => ($context['status'] ?? null) === 'TELEPORTED_IN_WEBHOOK_TEST')->once();
    Log::shouldNotHaveReceived('warning', [Mockery::any(), Mockery::on(static fn (mixed $context): bool => is_array($context) && ($context['status'] ?? null) === 'AVIZO')]);
});
