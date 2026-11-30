<?php

declare(strict_types=1);

use App\Models\Currency;
use App\Models\Shipping;
use Carbon\CarbonImmutable;
use Core45\Apaczka\Handlers\ApaczkaServiceHandler;
use Core45\Apaczka\Models\ApaczkaPoint;
use Core45\Apaczka\Models\ApaczkaShippingRow;
use Core45\Apaczka\Pricing\ApaczkaPriceQuoter;
use Core45\Apaczka\Services\ApaczkaServiceData;
use Core45\Apaczka\Tests\Support\ApaczkaTesting;
use Core45\Shipping\Contracts\Capabilities\QuotesShippingPrices;
use Core45\Shipping\Pricing\Parcel;
use Core45\Shipping\Pricing\ShippingPriceQuote;
use Core45\Shipping\Pricing\ShippingPriceRequest;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function (): void {
    ApaczkaTesting::configure();
    Carbon::setTestNow('2026-12-01 12:00:00');
    Cache::forget(ApaczkaPriceQuoter::BREAKER_KEY);
    config([
        'apaczka.timeouts.quote' => 3,
        'apaczka.quote.breaker_seconds' => 120,
        'apaczka.quote.request_budget_ms' => 4000,
    ]);
    Currency::query()->updateOrCreate(['code' => 'PLN'], ['symbol' => 'zł', 'main_currency' => true, 'active' => true, 'exchange_rate' => 1.0, 'iso4217_code' => 985]);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function quoteTestHandler(string $serviceId = '21', bool $point = false): ApaczkaServiceHandler
{
    return new ApaczkaServiceHandler(new ApaczkaServiceData(
        serviceId: $serviceId,
        name: "Service {$serviceId}",
        supplier: $point ? 'INPOST' : 'DHL',
        domestic: true,
        pickupCourier: false,
        doorToDoor: !$point,
        doorToPoint: $point,
        pointToPoint: false,
        pointToDoor: false,
        codCapable: false,
        pointsType: $point ? 'INPOST' : null,
    ));
}

function quoteTestRow(ApaczkaServiceHandler $handler): Shipping
{
    return Shipping::factory()->withHandler($handler->key())->create();
}

/**
 * @param  list<Parcel>|null  $parcels
 */
function quoteTestRequest(Shipping $row, ?string $pointCode = null, ?array $parcels = null): ShippingPriceRequest
{
    return new ShippingPriceRequest(
        shippingId: $row->id,
        countryCode: 'PL',
        postcode: '30-415',
        city: 'Krakow',
        pointCode: $pointCode,
        parcels: $parcels ?? [new Parcel(2000, 400, 300, 200)],
        goodsValue: 10000,
        currency: 'PLN',
    );
}

function quoteTestPrice(string $serviceId, int $gross): PromiseInterface
{
    return Http::response(['status' => 200, 'message' => '', 'response' => ['price_table' => [
        $serviceId => ['price' => intdiv($gross * 100, 123), 'price_gross' => $gross, 'options' => [], 'shipments' => []],
    ]]]);
}

/**
 * @return array<string, mixed>
 */
function quoteTestOrder(Request $request): array
{
    return json_decode((string) $request['request'], true, 512, JSON_THROW_ON_ERROR)['order'];
}

function quoteTestSettings(array $values): void
{
    $current = config('system-settings');
    config(['system-settings' => [...(is_array($current) ? $current : []), ...$values]]);
}

it('returns the Apaczka gross price unchanged with no markup row', function (): void {
    $handler = quoteTestHandler();
    $row = quoteTestRow($handler);
    Http::fake([ApaczkaTesting::url('order_valuation/') => quoteTestPrice('21', 1230)]);

    $quote = $handler->quoteShipping(quoteTestRequest($row));

    expect($handler)->toBeInstanceOf(QuotesShippingPrices::class)
        ->and($quote)->toBeInstanceOf(ShippingPriceQuote::class)
        ->and($quote->grossAmount)->toBe(1230)
        ->and($quote->currency)->toBe('PLN')
        ->and($quote->quotedAt)->toBeInstanceOf(CarbonImmutable::class)
        ->and($quote->quotedAt->toDateTimeString())->toBe('2026-12-01 12:00:00');
    Http::assertSent(fn (Request $request): bool => quoteTestOrder($request)['service_id'] === 21);
});

it('adds the row markup once per shipment, percent first, rounded up', function (): void {
    $handler = quoteTestHandler();
    $row = quoteTestRow($handler);
    ApaczkaShippingRow::query()->create(['shipping_id' => $row->id, 'markup_percent' => '12.34', 'markup_fixed' => 250]);
    Http::fake([ApaczkaTesting::url('order_valuation/') => quoteTestPrice('21', 999)]);

    $quote = $handler->quoteShipping(quoteTestRequest($row, parcels: [new Parcel(1000, 100, 100, 100), new Parcel(1000, 100, 100, 100)]));

    expect($quote->grossAmount)->toBe(1123 + 250);
});

it('converts PLN to the main currency before the fixed markup', function (): void {
    Currency::query()->where('code', 'PLN')->update(['main_currency' => false, 'exchange_rate' => 0.25]);
    Currency::query()->create(['code' => 'EUR', 'symbol' => '€', 'main_currency' => true, 'active' => true, 'exchange_rate' => 1.0, 'iso4217_code' => 978]);
    $handler = quoteTestHandler();
    $row = quoteTestRow($handler);
    ApaczkaShippingRow::query()->create(['shipping_id' => $row->id, 'markup_percent' => '10', 'markup_fixed' => 100]);
    Http::fake([ApaczkaTesting::url('order_valuation/') => quoteTestPrice('21', 1000)]);

    $quote = $handler->quoteShipping(quoteTestRequest($row));

    // 1000 grosze x 0.25 = 250 cents; + 10 % = 275; + 100 fixed cents = 375 EUR cents.
    expect($quote->grossAmount)->toBe(375)
        ->and($quote->currency)->toBe('EUR');
});

it('returns null when PLN has no exchange rate', function (): void {
    Currency::query()->where('code', 'PLN')->update(['main_currency' => false, 'exchange_rate' => 0]);
    Currency::query()->create(['code' => 'EUR', 'symbol' => '€', 'main_currency' => true, 'active' => true, 'exchange_rate' => 1.0, 'iso4217_code' => 978]);
    $handler = quoteTestHandler();
    $row = quoteTestRow($handler);
    Http::fake([ApaczkaTesting::url('order_valuation/') => quoteTestPrice('21', 1000)]);

    $withZeroRate = $handler->quoteShipping(quoteTestRequest($row));
    Currency::query()->where('code', 'PLN')->delete();
    $withoutPlnRow = $handler->quoteShipping(quoteTestRequest($row));

    expect($withZeroRate)->toBeNull()
        ->and($withoutPlnRow)->toBeNull();
});

it('returns null and opens the breaker when Apaczka times out', function (): void {
    $handler = quoteTestHandler();
    $row = quoteTestRow($handler);
    Http::fake([ApaczkaTesting::url('order_valuation/') => Http::failedConnection('cURL error 28: Operation timed out')]);

    $first = $handler->quoteShipping(quoteTestRequest($row));
    $second = $handler->quoteShipping(quoteTestRequest($row));

    expect($first)->toBeNull()
        ->and($second)->toBeNull()
        ->and(Cache::get(ApaczkaPriceQuoter::BREAKER_KEY))->toBe(now()->addSeconds(120)->getTimestamp());
    Http::assertSentCount(1);
});

it('bounds the total quote time when Apaczka hangs', function (): void {
    config(['apaczka.quote.breaker_seconds' => 0]);
    $timeouts = [];
    Http::fake(function (Request $request, array $options) use (&$timeouts): never {
        $timeouts[] = $options['timeout'];
        Carbon::setTestNow(now()->addMilliseconds(1500));

        throw new ConnectionException('cURL error 28: Operation timed out');
    });

    $quotes = [];

    foreach (['21', '22', '23', '24', '25', '26'] as $serviceId) {
        $handler = quoteTestHandler($serviceId);
        $quotes[] = $handler->quoteShipping(quoteTestRequest(quoteTestRow($handler)));
    }

    // 4 s budget: 3 s, then 2.5 s left (2 whole seconds), then 1 s left, then spent.
    expect($timeouts)->toBe([3, 2, 1])
        ->and($quotes)->each->toBeNull()
        ->and(Cache::has(ApaczkaPriceQuoter::BREAKER_KEY))->toBeFalse();
});

it('honours a breaker timestamp the cache store returns as a string', function (): void {
    // Redis stores numeric values unserialized and returns them as strings.
    Cache::put(ApaczkaPriceQuoter::BREAKER_KEY, (string) now()->addSeconds(60)->getTimestamp(), 60);
    $handler = quoteTestHandler();
    $row = quoteTestRow($handler);
    Http::fake([ApaczkaTesting::url('order_valuation/') => quoteTestPrice('21', 1230)]);

    expect($handler->quoteShipping(quoteTestRequest($row)))->toBeNull();
    Http::assertNothingSent();
});

it('prices in money.defaultCurrency only when it is PLN while no currency is main', function (): void {
    Currency::query()->where('code', 'PLN')->update(['main_currency' => false, 'exchange_rate' => 1.0]);
    $handler = quoteTestHandler();
    $row = quoteTestRow($handler);
    Http::fake([ApaczkaTesting::url('order_valuation/') => quoteTestPrice('21', 1230)]);

    config(['money.defaultCurrency' => 'EUR']);
    $inEuro = $handler->quoteShipping(quoteTestRequest($row));
    config(['money.defaultCurrency' => 'PLN']);
    $inPln = $handler->quoteShipping(quoteTestRequest($row));

    expect($inEuro)->toBeNull()
        ->and($inPln?->grossAmount)->toBe(1230)
        ->and($inPln?->currency)->toBe('PLN');
});

it('falls back instead of throwing when the request cannot be encoded', function (): void {
    Log::spy();
    $handler = quoteTestHandler();
    $row = quoteTestRow($handler);
    Http::fake([ApaczkaTesting::url('order_valuation/') => quoteTestPrice('21', 1230)]);
    $request = new ShippingPriceRequest($row->id, 'PL', '30-415', "Krak\xC3\x28w", null, [new Parcel(1000, 100, 100, 100)], 10000, 'PLN');

    expect($handler->quoteShipping($request))->toBeNull();
    Http::assertNothingSent();
    Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context): bool => $context === ['service_id' => '21', 'reason' => 'error', 'exception' => JsonException::class]);
});

it('logs one info line per fallback without the Apaczka message', function (): void {
    Log::spy();
    config(['apaczka.quote.breaker_seconds' => 0]);
    $handler = quoteTestHandler();
    $row = quoteTestRow($handler);
    $answers = [
        fn () => Http::response(['status' => 400, 'message' => 'Secret route detail', 'response' => null]),
        fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
        fn () => quoteTestPrice('21', 1230),
    ];
    Http::fake(function () use (&$answers) {
        return array_shift($answers)();
    });

    $handler->quoteShipping(quoteTestRequest($row));
    $handler->quoteShipping(quoteTestRequest($row));
    Currency::query()->where('code', 'PLN')->update(['main_currency' => false, 'exchange_rate' => 0]);
    Currency::query()->create(['code' => 'EUR', 'symbol' => '€', 'main_currency' => true, 'active' => true, 'exchange_rate' => 1.0, 'iso4217_code' => 978]);
    app()->forgetScopedInstances();
    $handler->quoteShipping(quoteTestRequest($row));

    $contexts = [];
    Log::shouldHaveReceived('info')->times(3)->withArgs(function (string $message, array $context) use (&$contexts): bool {
        $contexts[] = $context;

        return !str_contains($message, 'Secret route detail');
    });
    expect($contexts)->toBe([
        ['service_id' => '21', 'reason' => 'refused', 'status' => 400],
        ['service_id' => '21', 'reason' => 'unknown_outcome', 'status' => 0],
        ['service_id' => '21', 'reason' => 'conversion_failed'],
    ]);
});

it('never opens the checkout breaker for a self-test request', function (): void {
    quoteTestSettings(['apaczka.sender_postal_code' => '00-001', 'apaczka.sender_city' => 'Warszawa']);
    $handler = quoteTestHandler();
    $row = quoteTestRow($handler);
    Http::fake([ApaczkaTesting::url('order_valuation/') => Http::failedConnection('cURL error 28: Operation timed out')]);

    $selfTest = $handler->quoteShipping($handler->quoteSelfTestRequest());
    $regular = $handler->quoteShipping(quoteTestRequest($row));

    expect($selfTest)->toBeNull()
        ->and($regular)->toBeNull();
    Http::assertSentCount(2);
});

it('opens the breaker after one timeout', function (): void {
    $calls = 0;
    Http::fake(function () use (&$calls) {
        $calls++;

        if ($calls === 1) {
            throw new ConnectionException('cURL error 28: Operation timed out');
        }

        return quoteTestPrice('22', 1500);
    });
    $first = quoteTestHandler('21');
    $other = quoteTestHandler('22');
    $firstRow = quoteTestRow($first);
    $otherRow = quoteTestRow($other);

    $timedOut = $first->quoteShipping(quoteTestRequest($firstRow));
    app()->forgetScopedInstances();
    $blocked = $other->quoteShipping(quoteTestRequest($otherRow));
    Carbon::setTestNow(now()->addSeconds(121));
    $afterBreaker = $other->quoteShipping(quoteTestRequest($otherRow));

    expect($timedOut)->toBeNull()
        ->and($blocked)->toBeNull()
        ->and($calls)->toBe(2)
        ->and($afterBreaker?->grossAmount)->toBe(1500);
});

it('skips the breaker and the budget for a self-test request', function (): void {
    quoteTestSettings(['apaczka.sender_postal_code' => '00-001', 'apaczka.sender_city' => 'Warszawa']);
    config(['apaczka.quote.request_budget_ms' => 0]);
    Cache::put(ApaczkaPriceQuoter::BREAKER_KEY, now()->addSeconds(60)->getTimestamp(), 60);
    $handler = quoteTestHandler();
    $row = quoteTestRow($handler);
    $timeouts = [];
    Http::fake(function (Request $request, array $options) use (&$timeouts) {
        $timeouts[] = $options['timeout'];

        return quoteTestPrice('21', 1230);
    });

    $regular = $handler->quoteShipping(quoteTestRequest($row));
    $selfTestRequest = $handler->quoteSelfTestRequest();
    $selfTest = $handler->quoteShipping($selfTestRequest);

    expect($regular)->toBeNull()
        ->and($selfTestRequest->selfTest)->toBeTrue()
        ->and($selfTestRequest->shippingId)->toBe($row->id)
        ->and($selfTestRequest->countryCode)->toBe('PL')
        ->and($selfTestRequest->postcode)->toBe('00-001')
        ->and($selfTestRequest->city)->toBe('Warszawa')
        ->and($selfTestRequest->pointCode)->toBeNull()
        ->and($selfTest?->grossAmount)->toBe(1230)
        ->and($timeouts)->toBe([3]);
});

it('builds the self-test request from the first bound row and an operating point', function (): void {
    $point = quoteTestHandler('30', point: true);
    $unbound = quoteTestHandler('31', point: true);
    $firstRow = quoteTestRow($point);
    quoteTestRow($point);
    foreach (['KRA00' => false, 'KRA01' => true] as $code => $operating) {
        ApaczkaPoint::query()->create(['points_type' => 'INPOST', 'code' => $code, 'supplier' => 'INPOST', 'name' => "Paczkomat {$code}", 'street' => 'Dluga 5', 'postcode' => '30-415', 'city' => 'Krakow', 'country_code' => 'PL', 'cod' => true, 'operating' => $operating, 'synced_at' => now()]);
    }

    $request = $point->quoteSelfTestRequest();

    expect($request->selfTest)->toBeTrue()
        ->and($request->shippingId)->toBe($firstRow->id)
        ->and($request->pointCode)->toBe('KRA01')
        ->and($request->postcode)->toBe('30-415')
        ->and($request->city)->toBe('Krakow')
        ->and($unbound->quoteSelfTestRequest())->toBeNull();
});

it('quotes a point service before a point is chosen', function (): void {
    $handler = quoteTestHandler('30', point: true);
    $row = quoteTestRow($handler);
    Http::fake([ApaczkaTesting::url('order_valuation/') => quoteTestPrice('30', 1199)]);

    $quote = $handler->quoteShipping(quoteTestRequest($row));

    expect($quote?->grossAmount)->toBe(1199);
    Http::assertSent(fn (Request $request): bool => quoteTestOrder($request)['address']['receiver'] === ['country_code' => 'PL', 'postal_code' => '30-415', 'city' => 'Krakow']);
});

it('returns null when Apaczka refuses the valuation', function (): void {
    $handler = quoteTestHandler();
    $row = quoteTestRow($handler);
    Http::fake([ApaczkaTesting::url('order_valuation/') => Http::response(['status' => 400, 'message' => 'Service not available for this route', 'response' => null])]);

    $first = $handler->quoteShipping(quoteTestRequest($row));
    $second = $handler->quoteShipping(quoteTestRequest($row));

    expect($first)->toBeNull()
        ->and($second)->toBeNull()
        ->and(Cache::has(ApaczkaPriceQuoter::BREAKER_KEY))->toBeFalse();
    Http::assertSentCount(2);
});

it('sends the point as foreign_address_id for a point service', function (): void {
    quoteTestSettings([
        'apaczka.sender_name' => 'Example Shop Sp. z o.o.',
        'apaczka.sender_street' => 'Fabryczna 1',
        'apaczka.sender_postal_code' => '00-001',
        'apaczka.sender_city' => 'Warszawa',
        'apaczka.sender_phone' => '+48 600 000 000',
        'apaczka.sender_email' => 'shop@example.test',
    ]);
    $handler = quoteTestHandler('30', point: true);
    $row = quoteTestRow($handler);
    Http::fake([ApaczkaTesting::url('order_valuation/') => quoteTestPrice('30', 1199)]);

    $handler->quoteShipping(quoteTestRequest($row, 'KRA01'));

    Http::assertSent(function (Request $request): bool {
        $order = quoteTestOrder($request);

        return $order['service_id'] === 30
            && $order['address']['receiver']['foreign_address_id'] === 'KRA01'
            && $order['address']['sender'] === [
                'name' => 'Example Shop Sp. z o.o.',
                'contact_person' => 'Example Shop Sp. z o.o.',
                'line1' => 'Fabryczna 1',
                'postal_code' => '00-001',
                'city' => 'Warszawa',
                'country_code' => 'PL',
                'phone' => '+48 600 000 000',
                'email' => 'shop@example.test',
            ]
            && $order['pickup'] === ['type' => 'SELF'];
    });
});

it('fills missing parcel dimensions and weight from the settings', function (): void {
    quoteTestSettings([
        'apaczka.parcel_weight_g' => '2500',
        'apaczka.parcel_width_mm' => '250',
        'apaczka.parcel_height_mm' => '115',
    ]);
    $handler = quoteTestHandler();
    $row = quoteTestRow($handler);
    Http::fake([ApaczkaTesting::url('order_valuation/') => quoteTestPrice('21', 1230)]);

    $handler->quoteShipping(quoteTestRequest($row, parcels: [new Parcel(null, 405, null, null)]));

    Http::assertSent(fn (Request $request): bool => quoteTestOrder($request)['shipment'] === [[
        'shipment_type_code' => 'PACZKA',
        'is_nstd' => 0,
        'weight' => 2.5,
        'dimension1' => 41,
        'dimension2' => 25,
        'dimension3' => 12,
    ]]);
});

it('falls back to the zone rate above apaczka.quote.max_parcels without calling Apaczka or opening the breaker', function (): void {
    $handler = quoteTestHandler();
    $row = quoteTestRow($handler);
    Http::fake([ApaczkaTesting::url('order_valuation/') => quoteTestPrice('21', 2460)]);
    $parcel = new Parcel(2000, 400, 300, 200);

    expect($handler->quoteShipping(quoteTestRequest($row, parcels: array_fill(0, 21, $parcel))))->toBeNull()
        ->and(Cache::has(ApaczkaPriceQuoter::BREAKER_KEY))->toBeFalse();
    Http::assertNothingSent();

    expect($handler->quoteShipping(quoteTestRequest($row, parcels: array_fill(0, 20, $parcel)))?->grossAmount)->toBe(2460);

    config(['apaczka.quote.max_parcels' => 5]);

    expect($handler->quoteShipping(quoteTestRequest($row, parcels: array_fill(0, 6, $parcel))))->toBeNull();
    Http::assertSentCount(1);
});
