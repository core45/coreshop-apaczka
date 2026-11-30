<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\Country;
use App\Models\Currency;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Shipping;
use Core45\Apaczka\Handlers\ApaczkaServiceHandler;
use Core45\Apaczka\Services\ApaczkaServiceData;
use Core45\Apaczka\Settings\ApaczkaSettings;
use Core45\Apaczka\Shipments\ApaczkaSendOutcomeUnknown;
use Core45\Apaczka\Shipments\ApaczkaSendSuperseded;
use Core45\Apaczka\Shipments\SendingMethodKey;
use Core45\Apaczka\Shipments\SendRecovery;
use Core45\Apaczka\Tests\Support\ApaczkaTesting;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Events\ShipmentCreated;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\Data\OrderShipmentLine;
use Core45\Shipping\Shipments\Data\ShipmentOptions;
use Core45\Shipping\Shipments\Data\ShipmentRequest;
use Core45\Shipping\Shipments\ShipmentService;
use Core45\Shipping\ShippingHandlerRegistry;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    ApaczkaTesting::configure();
    // A Tuesday: the courier windows of the next working days follow.
    Carbon::setTestNow('2026-12-01 10:00:00');

    app()->forgetInstance(ShippingHandlerRegistry::class);
    app()->singleton(ShippingHandlerRegistry::class);
    app(ShippingHandlerRegistry::class)->extend(shipmentsTestHandler('21', point: false));
    app(ShippingHandlerRegistry::class)->extend(shipmentsTestHandler('41', point: true));

    shipmentsTestSettings([
        ApaczkaSettings::SENDER_PREFIX.'name' => 'Shop Sp. z o.o.',
        ApaczkaSettings::SENDER_PREFIX.'street' => 'Magazynowa 1',
        ApaczkaSettings::SENDER_PREFIX.'postal_code' => '30-001',
        ApaczkaSettings::SENDER_PREFIX.'city' => 'Kraków',
        ApaczkaSettings::SENDER_PREFIX.'phone' => '600700800',
        ApaczkaSettings::SENDER_PREFIX.'email' => 'shop@example.com',
    ]);

    Currency::query()->updateOrCreate(['code' => 'PLN'], ['symbol' => 'zł', 'main_currency' => true, 'active' => true, 'exchange_rate' => 1.0, 'iso4217_code' => 985]);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function shipmentsTestHandler(string $serviceId, bool $point): ApaczkaServiceHandler
{
    return new ApaczkaServiceHandler(new ApaczkaServiceData(
        serviceId: $serviceId,
        name: "Service {$serviceId}",
        supplier: $point ? 'INPOST' : 'DHL',
        domestic: true,
        pickupCourier: !$point,
        doorToDoor: !$point,
        doorToPoint: $point,
        pointToPoint: false,
        pointToDoor: false,
        codCapable: true,
        pointsType: $point ? 'INPOST' : null,
    ));
}

function shipmentsTestCartKey(): string
{
    return 'aaaabbbbccccddddeeeeffff00001111';
}

/**
 * @param  array<string, string>  $values
 */
function shipmentsTestSettings(array $values): void
{
    $current = config('system-settings');
    config(['system-settings' => [...(is_array($current) ? $current : []), ...$values]]);
}

function shipmentsTestCountry(): Country
{
    return Country::query()->where('short_code', 'PL')->first() ?? Country::factory()->create(['short_code' => 'PL']);
}

/**
 * @param  array<string, mixed>  $attributes
 * @param  array<string, mixed>  $data
 */
function shipmentsTestOrder(string $handler = 'apaczka_21', array $attributes = [], array $data = []): Order
{
    $shipping = Shipping::factory()->withHandler($handler)->create();

    return Order::factory()->create(array_merge([
        'shipping_id' => $shipping->id,
        'country_id' => shipmentsTestCountry()->id,
        'status_id' => OrderStatus::PROCESSING,
        'paid' => true,
        'currency_code' => 'PLN',
        'total' => 50000,
        'first_name' => 'Anna',
        'family_name' => 'Nowak',
        'contact_email' => 'anna@example.com',
        'phone' => '600100200',
        'is_company' => false,
        'company_name' => null,
        'street' => 'Klientów 7',
        'postal_code' => '30-415',
        'city' => 'Kraków',
        'shipping_street' => null,
        'shipping_postal_code' => null,
        'shipping_city' => null,
        'data' => $data,
    ], $attributes));
}

function shipmentsTestItem(Order $order, string $lineKey, int $weightGrams, int $depthMm, int $widthMm, int $heightMm, int $quantity = 1, int $weightCoefficient = 0): void
{
    $product = Product::factory()->create(['unit_weight_g' => $weightGrams, 'depth_mm' => $depthMm, 'width_mm' => $widthMm, 'height_mm' => $heightMm, 'weight_coefficient' => $weightCoefficient]);

    // As the host's OrderCreator writes it.
    OrderItem::query()->forceCreate([
        'order_id' => $order->id,
        'itemable_type' => Product::class,
        'itemable_id' => $product->id,
        'item_name' => 'Product',
        'is_reward' => false,
        'is_virtual' => false,
        'currency' => 'PLN',
        'quantity' => $quantity,
        'unit_price' => 1000,
        'shipment_line_key' => $lineKey,
    ]);
}

/**
 * @param  array<string, mixed>|null  $payload
 */
function shipmentsTestAnswer(?array $payload, int $status = 200, string $message = ''): PromiseInterface
{
    return Http::response(['status' => $status, 'message' => $message, 'response' => $payload]);
}

/**
 * @return array<string, mixed>
 */
function shipmentsTestPickupHours(): array
{
    return ['postal_code' => '30-001', 'hours' => [
        '2026-11-30' => ['date' => '2026-11-30', 'services' => ['21' => ['timefrom' => '09:00', 'timeto' => '15:00']]],
        // 10:00 UTC is 11:00 in Poland: the first window of today has ended.
        '2026-12-01' => ['date' => '2026-12-01', 'services' => ['21' => [['timefrom' => '08:00', 'timeto' => '11:00'], ['timefrom' => '12:00', 'timeto' => '16:00']]]],
        '2026-12-02' => ['date' => '2026-12-02', 'services' => ['21' => ['timefrom' => '09:00', 'timeto' => '15:00']]],
        '2026-12-03' => ['date' => '2026-12-03', 'services' => ['21' => ['timefrom' => '10:00', 'timeto' => '14:00']]],
        '2026-12-04' => ['date' => '2026-12-04', 'services' => ['21' => ['timefrom' => '08:00', 'timeto' => '12:00']]],
        '2026-12-07' => ['date' => '2026-12-07', 'services' => ['21' => ['timefrom' => '09:00', 'timeto' => '15:00']]],
    ]];
}

/**
 * Fakes the Apaczka calls of a shipment: pickup hours, a valuation of the requested service and
 * order_send answering orders 9001, 9002, ... with waybills WB9001, WB9002, ... $overrides
 * win over these defaults.
 *
 * @param  array<string, mixed>  $overrides
 */
function shipmentsTestFake(array $overrides = []): void
{
    $sent = 0;

    Http::fake($overrides + [
        ApaczkaTesting::url('pickup_hours/') => shipmentsTestAnswer(shipmentsTestPickupHours()),
        ApaczkaTesting::url('order_valuation/') => static function (Request $request): PromiseInterface {
            $serviceId = (string) shipmentsTestDecode($request)['service_id'];

            return shipmentsTestAnswer(['price_table' => [$serviceId => ['price' => 1000, 'price_gross' => 1230, 'options' => [], 'shipments' => []]]]);
        },
        ApaczkaTesting::url('order_send/') => static function (Request $request) use (&$sent): PromiseInterface {
            $sent++;
            $id = 9000 + $sent;

            return shipmentsTestAnswer(['order' => [
                'id' => $id,
                'service_id' => shipmentsTestDecode($request)['service_id'],
                'waybill_number' => 'WB'.$id,
                'status' => 'NEW',
                'comment' => shipmentsTestDecode($request)['comment'] ?? null,
                'receiver' => shipmentsTestDecode($request)['address']['receiver'],
            ]]);
        },
    ]);
}

/**
 * @return array<string, mixed>
 */
function shipmentsTestDecode(Request $request): array
{
    $decoded = json_decode((string) $request['request'], true, 512, JSON_THROW_ON_ERROR);

    return $decoded['order'] ?? $decoded;
}

/**
 * The orders sent to order_send/, oldest first.
 *
 * @return list<array<string, mixed>>
 */
function shipmentsTestSentOrders(): array
{
    return Http::recorded(static fn (Request $request): bool => str_ends_with($request->url(), '/order_send/'))
        ->map(static fn (array $pair): array => shipmentsTestDecode($pair[0]))
        ->values()
        ->all();
}

function shipmentsTestCalls(string $route): int
{
    return Http::recorded(static fn (Request $request): bool => str_ends_with($request->url(), '/'.$route))->count();
}

function shipmentsTestRequest(Shipment $shipment, Order $order, ?int $codAmount = null, ?int $insuranceAmount = null, string $currency = 'PLN'): ShipmentRequest
{
    return new ShipmentRequest(
        shipment: $shipment,
        order: $order,
        line: new OrderShipmentLine(OrderShipmentLine::BULK, 'apaczka_21'),
        targetPointCode: null,
        parcelTemplate: null,
        sendingMethod: null,
        codAmount: $codAmount,
        insuranceAmount: $insuranceAmount,
        currency: $currency,
        reference: (string) $shipment->reference,
    );
}

/**
 * A bulk shipment whose order_send timed out: Created, active, outcome unknown. $attempts counts
 * every order_send call from now on (a call that throws is not recorded by Http).
 */
function shipmentsTestUnknownOutcome(Order $order, int &$attempts = 0): Shipment
{
    shipmentsTestFake([ApaczkaTesting::url('order_send/') => static function () use (&$attempts): never {
        $attempts++;

        throw new ConnectionException('cURL error 28: Operation timed out');
    }]);

    return app(ShipmentService::class)->create($order, OrderShipmentLine::BULK);
}

it('sends one Apaczka order per shipment line and links each to the same Coreshop order', function (): void {
    shipmentsTestFake();
    $order = shipmentsTestOrder(data: ['delivery_points' => [shipmentsTestCartKey() => ['handler' => 'apaczka_41', 'code' => 'KRA01M', 'name' => 'KRA01M']]]);
    shipmentsTestItem($order, OrderShipmentLine::BULK, 500, 300, 200, 100, quantity: 2);
    shipmentsTestItem($order, OrderShipmentLine::BULK, 250, 100, 250, 50);
    shipmentsTestItem($order, shipmentsTestCartKey(), 2000, 400, 300, 200);
    $service = app(ShipmentService::class);

    $bulk = $service->create($order, OrderShipmentLine::BULK);
    $separate = $service->create($order, shipmentsTestCartKey());
    $sent = shipmentsTestSentOrders();

    expect($sent)->toHaveCount(2)
        ->and($sent[0]['service_id'])->toBe(21)
        ->and($sent[0]['comment'])->toBe($bulk->reference)
        ->and($sent[0]['shipment'])->toBe([['shipment_type_code' => 'PACZKA', 'is_nstd' => 0, 'weight' => 1.25, 'dimension1' => 30, 'dimension2' => 25, 'dimension3' => 10]])
        ->and($sent[1]['service_id'])->toBe(41)
        ->and($sent[1]['comment'])->toBe($separate->reference)
        ->and($sent[1]['address']['receiver']['foreign_address_id'])->toBe('KRA01M')
        ->and($sent[1]['shipment'][0]['weight'])->toEqual(2.0)
        ->and($bulk->external_id)->toBe('9001')
        ->and($bulk->tracking_number)->toBe('WB9001')
        ->and($separate->external_id)->toBe('9002')
        ->and($bulk->status)->toBe(ShipmentStatus::Created)
        ->and($bulk->error)->toBeNull()
        ->and(Shipment::query()->where('order_id', $order->id)->pluck('external_id')->sort()->values()->all())->toBe(['9001', '9002'])
        ->and($bulk->meta['apaczka'] ?? null)->toBeNull()
        ->and($bulk->meta['carrier_response'])->not->toHaveKey('receiver');
    expect(shipmentsTestCalls('order_valuation/'))->toBe(2);
});

it('builds the receiver from the structured alternative address columns', function (): void {
    shipmentsTestFake();
    $other = Country::factory()->create(['short_code' => 'DE']);
    $order = shipmentsTestOrder(attributes: [
        'is_company' => true,
        'company_name' => 'ACME Sp. z o.o.',
        'shipping_street' => 'Alternatywna 5',
        'shipping_postal_code' => '00-001',
        'shipping_city' => 'Warszawa',
        'shipping_country_id' => $other->id,
    ], data: ['shipping_destination' => ['is_alternative' => true, 'alternative_address' => 'Alternatywna 5, 00-001 Warszawa']]);

    app(ShipmentService::class)->create($order, OrderShipmentLine::BULK);

    expect(shipmentsTestSentOrders()[0]['address']['receiver'])->toBe([
        'name' => 'ACME Sp. z o.o.',
        'contact_person' => 'Anna Nowak',
        'line1' => 'Alternatywna 5',
        'postal_code' => '00-001',
        'city' => 'Warszawa',
        'country_code' => 'DE',
        'phone' => '600100200',
        'email' => 'anna@example.com',
    ]);
});

it('falls back to the customer address when the columns are empty', function (): void {
    shipmentsTestFake();
    $order = shipmentsTestOrder(data: ['shipping_destination' => ['is_alternative' => false]]);

    app(ShipmentService::class)->create($order, OrderShipmentLine::BULK);

    expect(shipmentsTestSentOrders()[0]['address']['receiver'])->toBe([
        'name' => 'Anna Nowak',
        'contact_person' => 'Anna Nowak',
        'line1' => 'Klientów 7',
        'postal_code' => '30-415',
        'city' => 'Kraków',
        'country_code' => 'PL',
        'phone' => '600100200',
        'email' => 'anna@example.com',
    ]);
});

it('refuses a legacy alternative-address order with only free text as receiver_incomplete', function (): void {
    shipmentsTestFake();
    $order = shipmentsTestOrder(data: ['shipping_destination' => ['is_alternative' => true, 'alternative_address' => 'Alternatywna 5, 00-001 Warszawa']]);

    $shipment = app(ShipmentService::class)->create($order, OrderShipmentLine::BULK);

    expect($shipment->status)->toBe(ShipmentStatus::Failed)
        ->and($shipment->error)->toBe(__('apaczka::shipments.errors.receiver_incomplete'))
        ->and($shipment->active_key)->toBeNull()
        ->and(shipmentsTestCalls('order_valuation/'))->toBe(0)
        ->and(shipmentsTestSentOrders())->toBe([]);
});

it('sends the delivery point as foreign_address_id', function (): void {
    shipmentsTestFake();
    // A point delivery needs no street of the customer.
    $order = shipmentsTestOrder('apaczka_41', ['street' => null], [
        'delivery_point' => ['handler' => 'apaczka_41', 'code' => 'KRA01M', 'label' => 'KRA01M', 'addressLines' => [], 'city' => 'Kraków', 'postcode' => '30-001', 'country' => 'PL'],
    ]);

    $shipment = app(ShipmentService::class)->create($order, OrderShipmentLine::BULK);
    $receiver = shipmentsTestSentOrders()[0]['address']['receiver'];

    expect($shipment->external_id)->toBe('9001')
        ->and(shipmentsTestSentOrders()[0]['service_id'])->toBe(41)
        ->and($receiver['foreign_address_id'])->toBe('KRA01M')
        ->and($receiver)->not->toHaveKey('line1')
        ->and($receiver['email'])->toBe('anna@example.com');
});

it('sends drop-off as SELF and a chosen courier window as COURIER with date and hours', function (): void {
    shipmentsTestFake();
    $handler = app(ShippingHandlerRegistry::class)->get('apaczka_21');
    $window = SendingMethodKey::courier('2026-12-02', '09:00', '15:00');
    $dropOff = shipmentsTestOrder();
    $courier = shipmentsTestOrder();

    $options = $handler->shipmentOptions($dropOff);

    expect($window)->toBe('courier:2026-12-02:09:00-15:00')
        ->and(SendingMethodKey::parse($window)['date'])->toBe('2026-12-02')
        ->and(array_keys($options->sendingMethods))->toBe([
            SendingMethodKey::SELF,
            SendingMethodKey::courier('2026-12-01', '12:00', '16:00'),
            $window,
            SendingMethodKey::courier('2026-12-03', '10:00', '14:00'),
        ])
        ->and($options->defaultSendingMethod)->toBe(SendingMethodKey::SELF)
        ->and(array_keys($options->parcelTemplates))->toBe(['products', 'default'])
        ->and($options->defaultParcelTemplate)->toBe('products')
        ->and($options->supportsInsurance)->toBeTrue();

    app(ShipmentService::class)->create($dropOff, OrderShipmentLine::BULK);
    app(ShipmentService::class)->create($courier, OrderShipmentLine::BULK, new ShipmentOptions(sendingMethod: $window));
    $sent = shipmentsTestSentOrders();

    expect($sent[0]['pickup'])->toBe(['type' => 'SELF'])
        ->and($sent[1]['pickup'])->toBe(['type' => 'COURIER', 'date' => '2026-12-02', 'hours_from' => '09:00', 'hours_to' => '15:00']);
    Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/pickup_hours/')
        && json_decode((string) $request['request'], true) === ['postal_code' => '30-001', 'service_id' => 21]);

    // A courier pickup type in the settings preselects the first window.
    shipmentsTestSettings([ApaczkaSettings::PICKUP_TYPE => 'COURIER']);
    expect($handler->shipmentOptions($dropOff)->defaultSendingMethod)->toBe(SendingMethodKey::courier('2026-12-01', '12:00', '16:00'))
        // The form, both creates (each reading the options twice) and this call share one answer.
        ->and(shipmentsTestCalls('pickup_hours/'))->toBe(1);
});

it('offers only self drop-off when pickup_hours fails', function (): void {
    shipmentsTestFake([ApaczkaTesting::url('pickup_hours/') => Http::response('Bad gateway', 502)]);
    shipmentsTestSettings([ApaczkaSettings::PICKUP_TYPE => 'COURIER']);
    $order = shipmentsTestOrder();

    $options = app(ShippingHandlerRegistry::class)->get('apaczka_21')->shipmentOptions($order);
    $shipment = app(ShipmentService::class)->create($order, OrderShipmentLine::BULK);

    expect(array_keys($options->sendingMethods))->toBe([SendingMethodKey::SELF])
        ->and($options->defaultSendingMethod)->toBe(SendingMethodKey::SELF)
        ->and($shipment->external_id)->toBe('9001')
        ->and(shipmentsTestSentOrders()[0]['pickup'])->toBe(['type' => 'SELF']);
});

it('adds cod in grosze and PLN with the bank account id', function (): void {
    shipmentsTestFake();
    config(['coreshop-shipping.payment_rules.on_delivery_by_handler' => ['apaczka_21' => 5]]);
    shipmentsTestSettings([ApaczkaSettings::COD_BANKACCOUNT_ID => '77']);
    $order = shipmentsTestOrder(attributes: ['paid' => false, 'payment_method_id' => 5]);

    $shipment = app(ShipmentService::class)->create($order, OrderShipmentLine::BULK, new ShipmentOptions(codAmount: 12345));
    $sent = shipmentsTestSentOrders()[0];

    expect($shipment->external_id)->toBe('9001')
        ->and($sent['cod'])->toBe(['amount' => 12345, 'currency' => 'PLN', 'bankaccount_id' => '77'])
        ->and($sent['shipment_value'])->toBe(12345);
});

it('refuses cash on delivery without a bank account', function (): void {
    shipmentsTestFake();
    $order = shipmentsTestOrder(attributes: ['paid' => false]);
    $shipment = Shipment::factory()->for($order)->create(['handler' => 'apaczka_21', 'external_id' => null, 'reference' => $order->uuid]);

    expect(fn () => app(ShippingHandlerRegistry::class)->get('apaczka_21')->createShipment(shipmentsTestRequest($shipment, $order, codAmount: 1000)))
        ->toThrow(ShipmentOperationFailed::class, __('apaczka::shipments.errors.cod_bank_account'));
    expect(shipmentsTestSentOrders())->toBe([])
        ->and($shipment->fresh()->meta)->toBe([]);
});

it('refuses cash on delivery in another currency', function (): void {
    shipmentsTestFake();
    shipmentsTestSettings([ApaczkaSettings::COD_BANKACCOUNT_ID => '77']);
    $order = shipmentsTestOrder(attributes: ['paid' => false, 'currency_code' => 'EUR']);
    $shipment = Shipment::factory()->for($order)->create(['handler' => 'apaczka_21', 'external_id' => null, 'currency' => 'EUR', 'reference' => $order->uuid]);

    expect(fn () => app(ShippingHandlerRegistry::class)->get('apaczka_21')->createShipment(shipmentsTestRequest($shipment, $order, codAmount: 1000, currency: 'EUR')))
        ->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.cod_currency_mismatch', ['currency' => 'EUR']));
    expect(shipmentsTestSentOrders())->toBe([])
        ->and(shipmentsTestCalls('order_valuation/'))->toBe(0);
});

it('refuses insurance in another currency than PLN', function (): void {
    shipmentsTestFake();
    $order = shipmentsTestOrder(attributes: ['currency_code' => 'EUR']);
    $shipment = Shipment::factory()->for($order)->create(['handler' => 'apaczka_21', 'external_id' => null, 'currency' => 'EUR', 'reference' => $order->uuid]);

    expect(fn () => app(ShippingHandlerRegistry::class)->get('apaczka_21')->createShipment(shipmentsTestRequest($shipment, $order, insuranceAmount: 5000, currency: 'EUR')))
        ->toThrow(ShipmentOperationFailed::class, __('apaczka::shipments.errors.insurance_currency'));
    expect(shipmentsTestSentOrders())->toBe([]);
});

it('keeps the row Created and active after a send with unknown outcome', function (): void {
    $attempts = 0;
    $shipment = shipmentsTestUnknownOutcome(shipmentsTestOrder(), $attempts);
    $stored = $shipment->fresh();

    expect($stored->status)->toBe(ShipmentStatus::Created)
        ->and($stored->active_key)->not->toBeNull()
        ->and($stored->external_id)->toBeNull()
        ->and($stored->error)->toBe(__('apaczka::shipments.errors.outcome_unknown', ['shipment' => $stored->id]))
        ->and($stored->meta['apaczka'][SendRecovery::SEND_ATTEMPTED_AT] ?? null)->toBe('2026-12-01T10:00:00+00:00')
        ->and($stored->meta['apaczka'][SendRecovery::OUTCOME_UNKNOWN] ?? null)->toBeTrue()
        ->and(SendRecovery::hasUnknownOutcome($stored))->toBeTrue()
        ->and($attempts)->toBe(1);
});

it('does not offer the line for a new shipment while the outcome is unknown', function (): void {
    $order = shipmentsTestOrder();
    $attempts = 0;
    shipmentsTestUnknownOutcome($order, $attempts);
    $service = app(ShipmentService::class);

    expect($service->creatableLines($order))->toBe([])
        ->and(fn () => $service->create($order, OrderShipmentLine::BULK))->toThrow(ShipmentOperationFailed::class);

    $this->travel(ShipmentService::STUCK_AFTER_MINUTES + 1)->minutes();

    expect($service->creatableLines($order))->toBe([])
        ->and($attempts)->toBe(1);
});

it('refuses to resend while the outcome is unknown', function (): void {
    $attempts = 0;
    $shipment = shipmentsTestUnknownOutcome(shipmentsTestOrder(), $attempts);
    $service = app(ShipmentService::class);
    $this->travel(ShipmentService::STUCK_AFTER_MINUTES + 1)->minutes();

    expect($service->isRetryable($shipment->fresh()))->toBeTrue();

    $retried = $service->retry($shipment->fresh());

    expect($retried->status)->toBe(ShipmentStatus::Created)
        ->and($retried->fresh()->active_key)->not->toBeNull()
        ->and($retried->external_id)->toBeNull()
        ->and(SendRecovery::hasUnknownOutcome($retried->fresh()))->toBeTrue()
        ->and($service->isRetryable($retried->fresh()))->toBeFalse()
        ->and($attempts)->toBe(1);
});

it('clears the attempt meta when Apaczka refuses the order', function (): void {
    shipmentsTestFake([ApaczkaTesting::url('order_send/') => Http::sequence()
        ->push(['status' => 400, 'message' => 'Receiver phone is invalid', 'response' => null])
        ->push(['status' => 200, 'message' => '', 'response' => ['order' => ['id' => 9100, 'waybill_number' => 'WB9100', 'status' => 'NEW']]]),
    ]);
    $service = app(ShipmentService::class);

    $shipment = $service->create(shipmentsTestOrder(), OrderShipmentLine::BULK);

    expect($shipment->status)->toBe(ShipmentStatus::Failed)
        ->and($shipment->error)->toBe('Receiver phone is invalid')
        ->and($shipment->active_key)->toBeNull()
        ->and($shipment->fresh()->meta)->not->toHaveKey('apaczka');

    $retried = $service->retry($shipment);

    expect($retried->external_id)->toBe('9100')
        ->and($retried->status)->toBe(ShipmentStatus::Created)
        ->and(shipmentsTestCalls('order_send/'))->toBe(2);
});

it('adopts the Apaczka order by id when its reference matches', function (): void {
    Event::fake([ShipmentCreated::class]);
    $attempts = 0;
    $shipment = shipmentsTestUnknownOutcome(shipmentsTestOrder(), $attempts);
    Http::fake([
        ApaczkaTesting::url('order/9001/') => shipmentsTestAnswer(['order' => ['id' => 9001, 'comment' => 'ANOTHER-ORDER', 'waybill_number' => 'WB9001', 'status' => 'NEW']]),
        ApaczkaTesting::url('order/9002/') => shipmentsTestAnswer(['order' => ['id' => 9002, 'comment' => $shipment->reference, 'waybill_number' => 'WB9002', 'status' => 'NEW']]),
    ]);

    $this->artisan('apaczka:resolve-send', ['shipment' => $shipment->id, '--order-id' => '9001'])->assertFailed();

    expect($shipment->fresh()->external_id)->toBeNull()
        ->and(SendRecovery::hasUnknownOutcome($shipment->fresh()))->toBeTrue();
    Event::assertNotDispatched(ShipmentCreated::class);

    $this->artisan('apaczka:resolve-send', ['shipment' => $shipment->id, '--order-id' => '9002'])->assertSuccessful();
    $adopted = $shipment->fresh();

    expect($adopted->external_id)->toBe('9002')
        ->and($adopted->tracking_number)->toBe('WB9002')
        ->and($adopted->status)->toBe(ShipmentStatus::Created)
        ->and($adopted->active_key)->not->toBeNull()
        ->and($adopted->error)->toBeNull()
        ->and($adopted->meta)->not->toHaveKey('apaczka')
        ->and($attempts)->toBe(1);
    Event::assertDispatchedTimes(ShipmentCreated::class, 1);
});

it('frees the line when the owner confirms it was not sent', function (): void {
    $order = shipmentsTestOrder();
    $shipment = shipmentsTestUnknownOutcome($order);
    $service = app(ShipmentService::class);
    $this->travel(ShipmentService::STUCK_AFTER_MINUTES)->minutes();

    $this->artisan('apaczka:resolve-send', ['shipment' => $shipment->id])
        ->expectsOutputToContain(__('apaczka::shipments.resolve.missing_option'))
        ->assertFailed();
    $this->artisan('apaczka:resolve-send', ['shipment' => $shipment->id, '--order-id' => '9001', '--not-sent' => true])
        ->expectsOutputToContain(__('apaczka::shipments.resolve.one_option'))
        ->assertFailed();
    $this->artisan('apaczka:resolve-send', ['shipment' => $shipment->id, '--not-sent' => true])->assertSuccessful();
    $failed = $shipment->fresh();

    expect($failed->status)->toBe(ShipmentStatus::Failed)
        ->and($failed->error)->toBe(__('apaczka::shipments.errors.confirmed_not_sent'))
        ->and($failed->active_key)->toBeNull()
        ->and($failed->meta)->not->toHaveKey('apaczka')
        ->and(array_map(static fn (OrderShipmentLine $line): string => $line->key, $service->creatableLines($order)))->toBe([OrderShipmentLine::BULK])
        ->and($service->isRetryable($failed))->toBeTrue();

    // Only a row whose send outcome is unknown can be resolved.
    $this->artisan('apaczka:resolve-send', ['shipment' => $shipment->id, '--not-sent' => true])->assertFailed();
});

it('streams the waybill PDF and stores nothing', function (): void {
    Storage::fake();
    $order = shipmentsTestOrder();
    $shipment = Shipment::factory()->for($order)->create(['handler' => 'apaczka_21', 'external_id' => '9001']);
    Http::fake([ApaczkaTesting::url('waybill/9001/') => shipmentsTestAnswer(['waybill' => base64_encode('%PDF-1.4 apaczka'), 'type' => 'pdf'])]);
    $handler = app(ShippingHandlerRegistry::class)->get('apaczka_21');

    $label = app(ShipmentService::class)->label($shipment);

    expect($label->content)->toBe('%PDF-1.4 apaczka')
        ->and($label->mimeType)->toBe('application/pdf')
        ->and($label->filename)->toBe('apaczka-9001.pdf')
        ->and(Storage::allFiles())->toBe([])
        ->and($handler->hasLabel(Shipment::factory()->for($order)->forLine('line-a')->create(['handler' => 'apaczka_21', 'external_id' => null])))->toBeFalse()
        ->and($handler->hasLabel(Shipment::factory()->for($order)->cancelled()->create(['handler' => 'apaczka_21'])))->toBeFalse()
        ->and($handler->hasLabel(Shipment::factory()->for($order)->failed()->create(['handler' => 'apaczka_21', 'external_id' => '9002'])))->toBeFalse();
});

it('cancels before handover and reports false after', function (): void {
    $order = shipmentsTestOrder();
    $created = Shipment::factory()->for($order)->create(['handler' => 'apaczka_21', 'external_id' => '9001']);
    $handedOver = Shipment::factory()->for($order)->forLine(shipmentsTestCartKey())->confirmed()->create(['handler' => 'apaczka_21', 'external_id' => '9002']);
    Http::fake([
        ApaczkaTesting::url('cancel_order/9001/') => shipmentsTestAnswer([]),
        ApaczkaTesting::url('cancel_order/9002/') => shipmentsTestAnswer(null, 400, 'The parcel was already handed over to the carrier'),
    ]);
    $handler = app(ShippingHandlerRegistry::class)->get('apaczka_21');

    expect(app(ShipmentService::class)->cancel($created)->status)->toBe(ShipmentStatus::Cancelled)
        ->and($handler->canCancel($handedOver))->toBeTrue()
        ->and($handler->cancel($handedOver))->toBeFalse()
        ->and(fn () => app(ShipmentService::class)->cancel($handedOver))->toThrow(ShipmentOperationFailed::class, __('coreshop-shipping::shipments.errors.refused'))
        ->and($handedOver->fresh()->status)->toBe(ShipmentStatus::Confirmed)
        ->and($handler->canCancel(Shipment::factory()->for($order)->forLine('line-a')->delivered()->create(['handler' => 'apaczka_21'])))->toBeFalse()
        ->and($handler->canCancel(Shipment::factory()->for($order)->forLine('line-b')->create(['handler' => 'apaczka_21', 'external_id' => null])))->toBeFalse();
});

it('treats a 200 answer without an order id as an unknown outcome', function (): void {
    shipmentsTestFake([ApaczkaTesting::url('order_send/') => shipmentsTestAnswer(['order' => []])]);

    $shipment = app(ShipmentService::class)->create(shipmentsTestOrder(), OrderShipmentLine::BULK);

    expect($shipment->status)->toBe(ShipmentStatus::Created)
        ->and($shipment->active_key)->not->toBeNull()
        ->and($shipment->external_id)->toBeNull()
        ->and($shipment->error)->toBe(__('apaczka::shipments.errors.outcome_unknown', ['shipment' => $shipment->id]))
        ->and(SendRecovery::hasUnknownOutcome($shipment->fresh()))->toBeTrue();
});

it('refuses a second claim of a send attempt made from a stale copy of the row', function (): void {
    $order = shipmentsTestOrder();
    $shipment = Shipment::factory()->for($order)->create(['handler' => 'apaczka_21', 'external_id' => null]);
    $staleCopy = Shipment::query()->findOrFail($shipment->id);

    SendRecovery::claimAttempt($shipment);

    expect(fn () => SendRecovery::claimAttempt($staleCopy))->toThrow(ApaczkaSendOutcomeUnknown::class)
        ->and(SendRecovery::attemptedAt($shipment->fresh()))->toBe('2026-12-01T10:00:00+00:00');
});

it('frees the line when the shipment cannot be prepared, without sending', function (): void {
    shipmentsTestFake([ApaczkaTesting::url('order_valuation/') => static fn () => throw new RuntimeException('Unexpected client failure')]);

    $shipment = app(ShipmentService::class)->create(shipmentsTestOrder(), OrderShipmentLine::BULK);

    expect($shipment->status)->toBe(ShipmentStatus::Failed)
        ->and($shipment->active_key)->toBeNull()
        ->and($shipment->fresh()->meta)->not->toHaveKey('apaczka')
        ->and(shipmentsTestSentOrders())->toBe([]);
});

it('takes over the order of a send whose id was not stored, without sending again', function (): void {
    shipmentsTestFake();
    Http::fake([ApaczkaTesting::url('order/9001/') => shipmentsTestAnswer(['order' => ['id' => 9001, 'waybill_number' => 'WB9001', 'status' => 'NEW']])]);
    $failOnce = true;
    // The write that stores the external id fails once (a deadlock, a dropped connection).
    Shipment::saving(static function (Shipment $shipment) use (&$failOnce): void {
        if ($failOnce && $shipment->isDirty('external_id') && $shipment->external_id !== null) {
            $failOnce = false;

            throw new RuntimeException('Deadlock found when trying to get lock');
        }
    });
    $service = app(ShipmentService::class);
    $order = shipmentsTestOrder();

    expect(fn () => $service->create($order, OrderShipmentLine::BULK))->toThrow(RuntimeException::class, 'Deadlock');

    $shipment = Shipment::query()->where('order_id', $order->id)->sole();

    expect($shipment->status)->toBe(ShipmentStatus::Created)
        ->and($shipment->external_id)->toBeNull()
        ->and($shipment->active_key)->not->toBeNull()
        ->and(SendRecovery::knownOrderId($shipment))->toBe('9001');

    $this->travel(ShipmentService::STUCK_AFTER_MINUTES + 1)->minutes();
    $retried = $service->retry($shipment);

    expect($retried->external_id)->toBe('9001')
        ->and($retried->tracking_number)->toBe('WB9001')
        ->and($retried->error)->toBeNull()
        ->and($retried->fresh()->meta)->not->toHaveKey('apaczka')
        ->and(shipmentsTestSentOrders())->toHaveCount(1);
});

it('adopts the recorded order of an unstored send and never confirms it as not sent', function (): void {
    shipmentsTestFake();
    Http::fake([ApaczkaTesting::url('order/9001/') => shipmentsTestAnswer(null, 500, 'Internal error')]);
    $order = shipmentsTestOrder();
    $shipment = Shipment::factory()->for($order)->create(['handler' => 'apaczka_21', 'external_id' => null, 'reference' => $order->uuid]);
    $attempt = SendRecovery::claimAttempt($shipment);
    SendRecovery::recordSent($shipment, $attempt, '9001', 'WB9001');
    $this->travel(ShipmentService::STUCK_AFTER_MINUTES + 1)->minutes();

    $this->artisan('apaczka:resolve-send', ['shipment' => $shipment->id, '--not-sent' => true])->assertFailed();
    $this->artisan('apaczka:resolve-send', ['shipment' => $shipment->id, '--order-id' => '9002'])->assertFailed();

    expect($shipment->fresh()->status)->toBe(ShipmentStatus::Created)
        ->and(SendRecovery::knownOrderId($shipment->fresh()))->toBe('9001');

    // Apaczka cannot be read now: the recorded id and waybill stand in.
    $this->artisan('apaczka:resolve-send', ['shipment' => $shipment->id])
        ->expectsOutputToContain(__('apaczka::shipments.resolve.adopted', ['shipment' => $shipment->id, 'order' => '9001']))
        ->assertSuccessful();
    $adopted = $shipment->fresh();

    expect($adopted->external_id)->toBe('9001')
        ->and($adopted->tracking_number)->toBe('WB9001')
        ->and($adopted->meta)->not->toHaveKey('apaczka')
        ->and(shipmentsTestSentOrders())->toBe([]);
});

it('keeps the resolve instruction when the recorded order cannot be read for an unexpected reason', function (): void {
    shipmentsTestFake([ApaczkaTesting::url('order/9001/') => static fn () => throw new RuntimeException('Unexpected client failure')]);
    $order = shipmentsTestOrder();
    $shipment = Shipment::factory()->for($order)->create(['handler' => 'apaczka_21', 'external_id' => null, 'reference' => $order->uuid]);
    $attempt = SendRecovery::claimAttempt($shipment);
    SendRecovery::recordSent($shipment, $attempt, '9001', 'WB9001');
    $this->travel(ShipmentService::STUCK_AFTER_MINUTES + 1)->minutes();

    $retried = app(ShipmentService::class)->retry($shipment->fresh());
    $stored = $retried->fresh();

    expect($stored->status)->toBe(ShipmentStatus::Created)
        ->and($stored->external_id)->toBeNull()
        ->and($stored->active_key)->not->toBeNull()
        ->and($stored->error)->toBe(__('apaczka::shipments.errors.outcome_unknown', ['shipment' => $stored->id]))
        ->and(SendRecovery::knownOrderId($stored))->toBe('9001')
        ->and(shipmentsTestSentOrders())->toBe([]);
});

it('keeps the row Created and active when order_send answers with a body status of 500', function (): void {
    shipmentsTestFake([ApaczkaTesting::url('order_send/') => shipmentsTestAnswer(null, 500, 'Internal error')]);
    $service = app(ShipmentService::class);

    $shipment = $service->create(shipmentsTestOrder(), OrderShipmentLine::BULK);

    expect($shipment->status)->toBe(ShipmentStatus::Created)
        ->and($shipment->fresh()->active_key)->not->toBeNull()
        ->and($shipment->external_id)->toBeNull()
        ->and(SendRecovery::isMarkedUnknown($shipment->fresh()))->toBeTrue();

    $this->travel(ShipmentService::STUCK_AFTER_MINUTES + 1)->minutes();
    $service->retry($shipment->fresh());

    expect(shipmentsTestCalls('order_send/'))->toBe(1)
        ->and($shipment->fresh()->status)->toBe(ShipmentStatus::Created);
});

it('refuses to confirm not sent until the send attempt is old enough to have ended', function (): void {
    $shipment = shipmentsTestUnknownOutcome(shipmentsTestOrder());
    $this->travel(ShipmentService::STUCK_AFTER_MINUTES - 1)->minutes();

    $this->artisan('apaczka:resolve-send', ['shipment' => $shipment->id, '--not-sent' => true])
        ->expectsOutputToContain(__('apaczka::shipments.errors.confirm_too_early', ['time' => Carbon::parse('2026-12-01 10:10:00', 'UTC')->setTimezone((string) config('app.timezone'))->format('d.m.Y H:i')]))
        ->assertFailed();

    expect($shipment->fresh()->status)->toBe(ShipmentStatus::Created)
        ->and(SendRecovery::canConfirmNotSent($shipment->fresh()))->toBeFalse();

    $this->travel(1)->minutes();

    expect(SendRecovery::canConfirmNotSent($shipment->fresh()))->toBeTrue();

    $this->artisan('apaczka:resolve-send', ['shipment' => $shipment->id, '--not-sent' => true])->assertSuccessful();

    expect($shipment->fresh()->status)->toBe(ShipmentStatus::Failed);
});

it('never sends from a stale worker once another attempt stored the order', function (): void {
    $order = shipmentsTestOrder();
    $shipment = Shipment::factory()->for($order)->create(['handler' => 'apaczka_21', 'external_id' => null, 'reference' => $order->uuid]);
    $staleCopy = Shipment::query()->findOrFail($shipment->id);
    shipmentsTestFake([ApaczkaTesting::url('order_valuation/') => static function (Request $request) use ($shipment): PromiseInterface {
        // While this worker waits on the valuation, another one sends the parcel and stores it.
        Shipment::query()->whereKey($shipment->id)->update(['external_id' => '9500', 'tracking_number' => 'WB9500']);

        return shipmentsTestAnswer(['price_table' => ['21' => ['price' => 1000, 'price_gross' => 1230]]]);
    }]);

    expect(fn () => app(ShippingHandlerRegistry::class)->get('apaczka_21')->createShipment(shipmentsTestRequest($staleCopy, $order)))
        ->toThrow(ApaczkaSendSuperseded::class);

    $stored = $shipment->fresh();

    expect(shipmentsTestSentOrders())->toBe([])
        ->and($stored->external_id)->toBe('9500')
        ->and($stored->meta)->not->toHaveKey('apaczka');
});

it('keeps the newer attempt when a stale send ends after it', function (string $answer): void {
    Log::spy();
    $order = shipmentsTestOrder();
    $shipment = Shipment::factory()->for($order)->create(['handler' => 'apaczka_21', 'external_id' => null, 'reference' => $order->uuid]);
    $newer = ['send_attempted_at' => '2026-12-01T10:20:00+00:00', 'attempt' => 'newer-attempt'];
    shipmentsTestFake([ApaczkaTesting::url('order_send/') => static function () use ($shipment, $newer, $answer): PromiseInterface {
        // The owner confirmed this attempt as not sent meanwhile, and a Retry claimed a new one.
        $row = Shipment::query()->findOrFail($shipment->id);
        $row->forceFill(['meta' => [...($row->meta ?? []), SendRecovery::META => $newer]])->save();

        return match ($answer) {
            'answered' => shipmentsTestAnswer(['order' => ['id' => 9001, 'waybill_number' => 'WB9001', 'status' => 'NEW']]),
            'timed out' => throw new ConnectionException('cURL error 28: Operation timed out'),
            'refused' => shipmentsTestAnswer(null, 400, 'Receiver phone is invalid'),
        };
    }]);

    expect(fn () => app(ShippingHandlerRegistry::class)->get('apaczka_21')->createShipment(shipmentsTestRequest($shipment, $order)))
        ->toThrow(ApaczkaSendSuperseded::class);

    expect($shipment->fresh()->meta[SendRecovery::META])->toBe($newer)
        ->and($shipment->fresh()->status)->toBe(ShipmentStatus::Created);

    if ($answer === 'answered') {
        Log::shouldHaveReceived('error')->withArgs(static fn (string $message, array $context): bool => ($context['apaczka_order_id'] ?? null) === '9001')->once();
    }
})->with(['answered', 'timed out', 'refused']);

it('books as many parcels for the bulk line as the checkout quoted', function (): void {
    shipmentsTestFake();
    config(['system-settings.calculate-weight-coefficient-in-bulk-shipping' => true]);
    $shipping = Shipping::factory()->withHandler('apaczka_21')->create(['calculate_weight_coefficient' => true, 'bulk_capacity' => 10]);
    $order = shipmentsTestOrder(attributes: ['shipping_id' => $shipping->id]);
    shipmentsTestItem($order, OrderShipmentLine::BULK, 9000, 400, 300, 200, quantity: 3, weightCoefficient: 9);
    $other = shipmentsTestOrder(attributes: ['shipping_id' => $shipping->id]);
    shipmentsTestItem($other, OrderShipmentLine::BULK, 9000, 400, 300, 200, quantity: 3, weightCoefficient: 9);

    app(ShipmentService::class)->create($order, OrderShipmentLine::BULK);
    // The settings parcel template still overrides the products.
    app(ShipmentService::class)->create($other, OrderShipmentLine::BULK, new ShipmentOptions(parcelTemplate: 'default'));
    $sent = shipmentsTestSentOrders();

    expect($sent[0]['shipment'])->toHaveCount(3)
        ->and(array_column($sent[0]['shipment'], 'weight'))->toEqual([9.0, 9.0, 9.0])
        ->and($sent[0]['shipment'][0]['dimension1'])->toBe(40)
        ->and($sent[1]['shipment'])->toHaveCount(1);
});

it('shows Apaczka\'s own reason when it refuses to cancel an order not handed over yet', function (): void {
    $order = shipmentsTestOrder();
    $created = Shipment::factory()->for($order)->create(['handler' => 'apaczka_21', 'external_id' => '9001']);
    Http::fake([ApaczkaTesting::url('cancel_order/9001/') => shipmentsTestAnswer(null, 400, 'Order 9001 is locked by a pending pickup request')]);

    expect(fn () => app(ShipmentService::class)->cancel($created))
        ->toThrow(ShipmentOperationFailed::class, 'Order 9001 is locked by a pending pickup request');
    expect($created->fresh()->status)->toBe(ShipmentStatus::Created);
});

it('keeps an unpaid on-delivery order collecting and refuses its shipment while no bank account is set', function (): void {
    shipmentsTestFake();
    config(['coreshop-shipping.payment_rules.on_delivery_by_handler' => ['apaczka_21' => 5]]);
    $order = shipmentsTestOrder(attributes: ['paid' => false, 'payment_method_id' => 5]);
    $service = app(ShipmentService::class);
    $line = $service->line($order, OrderShipmentLine::BULK);

    expect($service->collectsOnDelivery($order, $line))->toBeTrue()
        ->and($service->suggestedCashOnDelivery($order, $line))->toBe(50000)
        ->and(fn () => $service->create($order, OrderShipmentLine::BULK, new ShipmentOptions(codAmount: 50000)))->toThrow(ShipmentOperationFailed::class);

    expect(shipmentsTestSentOrders())->toBe([])
        ->and(Shipment::query()->where('order_id', $order->id)->exists())->toBeFalse();
});
