<?php

declare(strict_types=1);

namespace Core45\Apaczka\Shipments;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Shipping;
use Carbon\CarbonImmutable;
use Core45\Apaczka\Api\ApaczkaClient;
use Core45\Apaczka\Api\ApaczkaException;
use Core45\Apaczka\Enums\PickupType;
use Core45\Apaczka\Services\ApaczkaServiceData;
use Core45\Apaczka\Settings\ApaczkaSettings;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Pricing\Parcel;
use Core45\Shipping\Shipments\Data\ShipmentCreationOptions;
use Core45\Shipping\Shipments\Data\ShipmentLabel;
use Core45\Shipping\Shipments\Data\ShipmentRequest;
use Core45\Shipping\Shipments\Data\ShipmentResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The Apaczka side of ApaczkaServiceHandler's shipment capabilities: the Create shipment form
 * options, order_send/, labels and cancellation.
 *
 * Error contract with shipping-core: anything refused before order_send/ (incomplete data, a
 * refused valuation) and Apaczka's refusal of order_send/ itself become
 * ShipmentOperationFailed, so the row becomes Failed and its line is free again. An order_send/
 * that ends without a usable answer keeps its attempt in the row meta and rethrows a
 * non-ShipmentOperationFailed exception: shipping-core keeps the row Created and active, and
 * SendRecovery stops every further call for it (D6).
 */
final readonly class ApaczkaShipments
{
    public const string TEMPLATE_PRODUCTS = 'products';

    public const string TEMPLATE_DEFAULT = 'default';

    private const string PLN = 'PLN';

    /** Courier pickup is offered on this many of the next days Apaczka has pickup hours for. */
    private const int COURIER_DAYS = 3;

    /** Seconds; the Create shipment form waits for pickup_hours/ at most this long. */
    private const int PICKUP_HOURS_TIMEOUT = 5;

    /** The pickup_hours/ window keys are not documented (api facts: UNCONFIRMED), so each known spelling is read. */
    private const array WINDOW_FROM_KEYS = ['hours_from', 'timefrom', 'time_from', 'from'];

    private const array WINDOW_TO_KEYS = ['hours_to', 'timeto', 'time_to', 'to'];

    private const string PICKUP_HOURS_CACHE_PREFIX = 'apaczka.pickup_hours.';

    private const int PICKUP_HOURS_CACHE_SECONDS = 60;

    private const string PICKUP_TIMEZONE = 'Europe/Warsaw';

    private const string TIME_PATTERN = '/^(?:[01]\d|2[0-3]):[0-5]\d/';

    private const string DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}\z/';

    public function __construct(
        private ApaczkaClient $client,
        private ApaczkaSettings $settings,
    ) {}

    /**
     * Parcels from the order's products (the default) or the settings parcel; drop-off, or a
     * courier pickup window from pickup_hours/ (none when the call fails); insurance in PLN.
     * The preselected sending method follows the settings pickup type.
     */
    public function shipmentOptions(ApaczkaServiceData $service, Order $order): ShipmentCreationOptions
    {
        $windows = $this->courierWindows($service);
        $firstWindow = array_key_first($windows);

        return new ShipmentCreationOptions(
            parcelTemplates: [
                self::TEMPLATE_PRODUCTS => (string) __('apaczka::shipments.templates.products'),
                self::TEMPLATE_DEFAULT => (string) __('apaczka::shipments.templates.default'),
            ],
            defaultParcelTemplate: self::TEMPLATE_PRODUCTS,
            sendingMethods: [SendingMethodKey::SELF => (string) __('apaczka::shipments.sending_methods.self'), ...$windows],
            defaultSendingMethod: $this->settings->pickupType() === PickupType::Courier && $firstWindow !== null ? $firstWindow : SendingMethodKey::SELF,
            supportsInsurance: true,
        );
    }

    /**
     * Re-valuates the order for the row's service, then calls order_send/ exactly once. The
     * answer's order id is recorded in the row meta before it is returned, and shipping-core drops
     * that meta in the same write that stores the external id (ShipmentResult::$forgetMetaKeys):
     * a call whose id never reached the row is taken over by the next call, never sent again.
     *
     * @throws ShipmentOperationFailed when the data is incomplete or Apaczka refuses (nothing was created)
     * @throws ApaczkaSendOutcomeUnknown when Apaczka may have created the order
     * @throws ApaczkaSendSuperseded when another attempt owns the row by now (nothing is written)
     */
    public function createShipment(ApaczkaServiceData $service, ShipmentRequest $request): ShipmentResult
    {
        $shipment = $request->shipment;
        $known = $this->knownOrderResult($shipment);

        if ($known instanceof ShipmentResult) {
            return $known;
        }

        // An earlier attempt of this row is unresolved (its flag, if any, was set by that attempt).
        if (SendRecovery::attemptedAt($shipment) !== null) {
            throw ApaczkaSendOutcomeUnknown::forShipment($shipment);
        }

        $order = $this->prepare($service, $request);

        $attempt = SendRecovery::claimAttempt($shipment);

        try {
            $response = $this->client->orderSend($order);
        } catch (ApaczkaException $exception) {
            if (!$exception->outcomeUnknown()) {
                SendRecovery::forgetAttempt($shipment, $attempt);

                throw ShipmentOperationFailed::carrier($exception->getMessage());
            }

            throw $this->outcomeUnknown($shipment, $attempt, $exception);
        } catch (Throwable $exception) {
            throw $this->outcomeUnknown($shipment, $attempt, $exception);
        }

        $created = is_array($response['order'] ?? null) ? $response['order'] : [];
        $orderId = self::scalar($created['id'] ?? null);

        if ($orderId === null) {
            throw $this->outcomeUnknown($shipment, $attempt);
        }

        $waybill = self::scalar($created['waybill_number'] ?? null);

        try {
            SendRecovery::recordSent($shipment, $attempt, $orderId, $waybill);
        } catch (ApaczkaSendSuperseded $exception) {
            // A newer attempt owns the row: this order is an extra one the owner has to cancel.
            Log::error('Apaczka created an order for a send attempt that no longer owns the shipment; cancel it in the Apaczka panel.', ['shipment' => $shipment->id, 'apaczka_order_id' => $orderId, 'waybill' => $waybill]);

            throw $exception;
        } catch (Throwable $exception) {
            // The order exists but the row could not record it: the owner adopts it by its id.
            Log::error('Apaczka created an order the shipment could not record; adopt it by its id.', ['shipment' => $shipment->id, 'apaczka_order_id' => $orderId, 'waybill' => $waybill, 'exception' => $exception::class]);

            throw ApaczkaSendOutcomeUnknown::forShipment($shipment, $exception);
        }

        return self::result($created, [SendRecovery::META]);
    }

    /**
     * The order an earlier order_send/ of this row created, when its id was recorded in the row
     * meta but never stored as the external id (the store failed, or the process died). It is
     * read again with order/{id}/; when Apaczka cannot answer now, the recorded id and waybill
     * stand in. Null when the row knows no such order.
     *
     * @throws ApaczkaSendOutcomeUnknown when the read fails in any other way: the order exists, so
     *                                   the row keeps it and the owner adopts it. This covers a
     *                                   failure of result() on an odd answer too, since it runs
     *                                   inside the same try: never a definite failure that would
     *                                   free the line for a second order.
     */
    public function knownOrderResult(Shipment $shipment): ?ShipmentResult
    {
        $orderId = SendRecovery::knownOrderId($shipment);

        if ($orderId === null || $shipment->external_id !== null) {
            return null;
        }

        try {
            $response = $this->client->order($orderId);
            $order = is_array($response['order'] ?? null) ? $response['order'] : $response;

            if (self::scalar($order['id'] ?? null) === $orderId) {
                return self::result($order, [SendRecovery::META]);
            }
        } catch (ApaczkaException $exception) {
            Log::info('Apaczka order of a recorded send could not be read; the recorded id is used.', ['shipment' => $shipment->id, 'status' => $exception->getCode()]);
        } catch (Throwable $exception) {
            throw ApaczkaSendOutcomeUnknown::forShipment($shipment, $exception);
        }

        return self::result(['id' => $orderId, 'waybill_number' => SendRecovery::knownWaybill($shipment)], [SendRecovery::META]);
    }

    /**
     * Everything before the send. Nothing has been sent yet, so any failure here is definite
     * (the row becomes Failed and its line free), never an unknown outcome.
     *
     * @return array<string, mixed>
     *
     * @throws ShipmentOperationFailed
     */
    private function prepare(ApaczkaServiceData $service, ShipmentRequest $request): array
    {
        try {
            if (!ApaczkaClient::isConfigured()) {
                throw ShipmentOperationFailed::carrier(__('apaczka::messages.errors.not_configured'));
            }

            if (!$this->settings->isSenderComplete()) {
                throw ShipmentOperationFailed::carrier(__('apaczka::shipments.errors.sender_incomplete'));
            }

            $order = $this->orderPayload($service, $request);
            $this->revaluate($service, $order);

            return $order;
        } catch (ShipmentOperationFailed $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::error('Apaczka shipment could not be prepared; nothing was sent.', [
                'shipment' => $request->shipment->id,
                'exception' => $exception::class,
                'message' => mb_substr($exception->getMessage(), 0, 500),
            ]);

            throw ShipmentOperationFailed::unexpected();
        }
    }

    /**
     * Flags the row's attempt for the owner and returns the exception for shipping-core, which
     * keeps the row Created and active and shows its message.
     */
    private function outcomeUnknown(Shipment $shipment, string $attempt, ?Throwable $cause = null): ApaczkaSendOutcomeUnknown
    {
        Log::warning('Apaczka order_send ended without a usable answer; the shipment waits for the owner.', [
            'shipment' => $shipment->id,
            'exception' => $cause instanceof Throwable ? $cause::class : null,
            'status' => $cause?->getCode(),
        ]);

        SendRecovery::markOutcomeUnknown($shipment, $attempt);

        return ApaczkaSendOutcomeUnknown::forShipment($shipment, $cause);
    }

    /**
     * The row's view of an Apaczka order (order_send/ or order/{id}/). Only the ids and statuses
     * are kept: the answer echoes the receiver's personal data. Created until tracking says more.
     *
     * @param  array<array-key, mixed>  $order
     * @param  list<string>  $forgetMetaKeys  removed by shipping-core together with storing the id
     */
    public static function result(array $order, array $forgetMetaKeys = []): ShipmentResult
    {
        $status = self::scalar($order['status'] ?? null);
        $waybill = self::scalar($order['waybill_number'] ?? null);

        return new ShipmentResult(
            externalId: (string) self::scalar($order['id'] ?? null),
            status: ShipmentStatus::Created,
            carrierStatus: $status,
            trackingNumber: $waybill,
            raw: array_filter([
                'id' => self::scalar($order['id'] ?? null),
                'status' => $status,
                'service_id' => self::scalar($order['service_id'] ?? null),
                'waybill_number' => $waybill,
                'pickup_number' => self::scalar($order['pickup_number'] ?? null),
            ], static fn (?string $value): bool => $value !== null),
            forgetMetaKeys: $forgetMetaKeys,
        );
    }

    /**
     * An Apaczka order has a waybill as soon as it exists, until it is cancelled or failed.
     */
    public function hasLabel(Shipment $shipment): bool
    {
        return !$shipment->is_return
            && $shipment->external_id !== null
            && !in_array($shipment->status, [ShipmentStatus::Cancelled, ShipmentStatus::Failed], true)
            && ApaczkaClient::isConfigured();
    }

    /**
     * The waybill/{id}/ PDF, streamed and never stored.
     *
     * @throws ShipmentOperationFailed
     */
    public function label(Shipment $shipment): ShipmentLabel
    {
        $id = (string) $shipment->external_id;

        try {
            $content = $this->client->waybill($id);
        } catch (ApaczkaException $exception) {
            throw ShipmentOperationFailed::carrier($exception->getMessage(), transient: $exception->outcomeUnknown());
        }

        $format = $this->settings->labelFormat();
        $name = preg_replace('/[^A-Za-z0-9_-]/', '', $id) ?: (string) $shipment->id;

        return new ShipmentLabel($content, $format->mimeType(), 'apaczka-'.$name.'.'.$format->extension());
    }

    /**
     * Apaczka cancels an order only until the carrier takes the parcel over.
     */
    public function canCancel(Shipment $shipment): bool
    {
        return !$shipment->is_return
            && $shipment->external_id !== null
            && in_array($shipment->status, [ShipmentStatus::Created, ShipmentStatus::Confirmed], true)
            && ApaczkaClient::isConfigured();
    }

    /**
     * cancel_order/{id}/. Apaczka refuses once the parcel was handed over; its error texts are
     * not documented, so a refusal of a dispatched parcel (Confirmed or later) reads as "too
     * late", and any other refusal shows Apaczka's own reason (cut, the secret masked).
     *
     * @return bool false when Apaczka refuses a dispatched parcel
     *
     * @throws ShipmentOperationFailed when Apaczka cannot be reached, or refuses a parcel not dispatched yet
     */
    public function cancel(Shipment $shipment): bool
    {
        if (!ApaczkaClient::isConfigured()) {
            throw ShipmentOperationFailed::carrier(__('apaczka::messages.errors.not_configured'));
        }

        try {
            $this->client->cancelOrder((string) $shipment->external_id);
        } catch (ApaczkaException $exception) {
            if ($exception->outcomeUnknown()) {
                throw ShipmentOperationFailed::carrier($exception->getMessage(), transient: true);
            }

            if ($shipment->status->isDispatched()) {
                return false;
            }

            throw ShipmentOperationFailed::carrier($exception->getMessage());
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ShipmentOperationFailed
     */
    private function orderPayload(ApaczkaServiceData $service, ShipmentRequest $request): array
    {
        $toPoint = $service->doorToPoint || $service->pointToPoint;
        $receiver = ReceiverAddress::fromOrder($request->order, doorDelivery: !$toPoint);

        if ($toPoint) {
            $point = trim((string) $request->targetPointCode);

            if ($point === '') {
                throw ShipmentOperationFailed::carrier(__('apaczka::shipments.errors.missing_point'));
            }

            $receiver['foreign_address_id'] = $point;
        }

        $currency = strtoupper($request->currency);
        $cod = $this->cashOnDelivery($request, $currency);
        $insurance = $request->insuranceAmount ?? 0;

        if ($insurance > 0 && $currency !== self::PLN) {
            throw ShipmentOperationFailed::carrier(__('apaczka::shipments.errors.insurance_currency'));
        }

        // Carriers refuse a cash on delivery above the declared value, so it is declared at least.
        $declaredValue = max($insurance, $cod['amount'] ?? 0);

        return OrderPayload::forShipment(
            service: $service,
            settings: $this->settings,
            receiver: $receiver,
            parcels: $this->parcels($request),
            pickup: self::pickup($request->sendingMethod),
            reference: $request->reference,
            cashOnDelivery: $cod,
            shipmentValue: $declaredValue > 0 ? $declaredValue : null,
        );
    }

    /**
     * @return array{amount: int, currency: string, bankaccount_id?: string, bankaccount?: string}|null
     *
     * @throws ShipmentOperationFailed
     */
    private function cashOnDelivery(ShipmentRequest $request, string $currency): ?array
    {
        $amount = $request->codAmount ?? 0;

        if ($amount <= 0) {
            return null;
        }

        if ($currency !== self::PLN) {
            throw ShipmentOperationFailed::cashOnDeliveryCurrencyMismatch($currency);
        }

        $account = $this->settings->codBankAccount() ?? throw ShipmentOperationFailed::carrier(__('apaczka::shipments.errors.cod_bank_account'));

        return ['amount' => $amount, 'currency' => self::PLN, ...$account];
    }

    /**
     * @return array{type: string, date?: string, hours_from?: string, hours_to?: string}
     *
     * @throws ShipmentOperationFailed
     */
    private static function pickup(?string $sendingMethod): array
    {
        $method = SendingMethodKey::parse($sendingMethod ?? SendingMethodKey::SELF);

        if ($method['type'] === PickupType::Self) {
            return ['type' => PickupType::Self->value];
        }

        return [
            'type' => PickupType::Courier->value,
            'date' => (string) $method['date'],
            'hours_from' => (string) $method['from'],
            'hours_to' => (string) $method['to'],
        ];
    }

    /**
     * The 'products' template reads the order items of the shipment's line: the bulk line
     * travels as the number of packages the checkout priced (bulkPackageCount()), each with an
     * equal share of the weights added up and the largest size per side; a separate line as one
     * parcel per unit. An unknown weight or size, and a line without items (an order from
     * before order_items.shipment_line_key), take the settings parcel, as the 'default' template
     * does.
     *
     * @return list<Parcel>
     */
    private function parcels(ShipmentRequest $request): array
    {
        $unknown = new Parcel(null, null, null, null);

        if ($request->parcelTemplate === self::TEMPLATE_DEFAULT) {
            return [$unknown];
        }

        $parcels = [];
        $weight = null;
        $dimensions = null;

        $items = $request->order->allItems()->get()
            ->filter(static fn (OrderItem $item): bool => ($item->getAttributes()['shipment_line_key'] ?? null) === $request->line->key && !$item->is_virtual);
        // The host's OrderCreator stores the class name; a morph map alias is accepted too.
        $productTypes = array_unique([Product::class, (new Product)->getMorphClass()]);
        $isProduct = static fn (OrderItem $item): bool => in_array($item->getAttribute('itemable_type'), $productTypes, true);
        $products = Product::query()
            ->whereKey($items->filter($isProduct)->pluck('itemable_id')->all())
            ->get()
            ->keyBy('id');

        foreach ($items as $item) {
            $product = $isProduct($item) ? $products->get($item->getAttribute('itemable_id')) : null;
            $parcel = $product instanceof Product ? self::productParcel($product) : $unknown;

            if (!$request->line->isBulk()) {
                array_push($parcels, ...array_fill(0, max(1, $item->quantity), $parcel));

                continue;
            }

            if ($parcel->weightGrams !== null) {
                $weight = ($weight ?? 0) + $parcel->weightGrams * max(1, $item->quantity);
            }

            if ($parcel->lengthMm !== null && $parcel->widthMm !== null && $parcel->heightMm !== null) {
                $dimensions = $dimensions === null
                    ? [$parcel->lengthMm, $parcel->widthMm, $parcel->heightMm]
                    : [max($dimensions[0], $parcel->lengthMm), max($dimensions[1], $parcel->widthMm), max($dimensions[2], $parcel->heightMm)];
            }
        }

        if (!$request->line->isBulk()) {
            return $parcels === [] ? [$unknown] : $parcels;
        }

        $count = self::bulkPackageCount($request->order, $items->filter($isProduct)->map(static fn (OrderItem $item): array => [$products->get($item->getAttribute('itemable_id')), (int) $item->quantity])->all());

        return array_fill(0, $count, new Parcel($weight === null ? null : (int) ceil($weight / $count), $dimensions[0] ?? null, $dimensions[1] ?? null, $dimensions[2] ?? null));
    }

    /**
     * The bulk line's package count, as the host checkout prices it (ShippingCalculator::
     * packagesFor()): with the global weight coefficient setting on and a row that counts
     * packages (calculate_weight_coefficient, bulk_capacity above 0), the products' weight
     * coefficients times their quantities over the row's bulk capacity, rounded up; else 1.
     *
     * @param  array<array-key, array{0: Product|null, 1: int}>  $products  product and quantity per order item
     */
    private static function bulkPackageCount(Order $order, array $products): int
    {
        $shipping = Shipping::query()->find($order->getAttribute('shipping_id'));

        if (!config('system-settings.calculate-weight-coefficient-in-bulk-shipping')
            || !$shipping instanceof Shipping
            || !$shipping->getAttribute('calculate_weight_coefficient')
            || (int) $shipping->getAttribute('bulk_capacity') <= 0) {
            return 1;
        }

        $coefficient = 0.0;

        foreach ($products as [$product, $quantity]) {
            if ($product instanceof Product) {
                $coefficient += $quantity * (float) ($product->getAttribute('weight_coefficient') ?? 0);
            }
        }

        return max(1, (int) ceil($coefficient / (int) $shipping->getAttribute('bulk_capacity')));
    }

    private static function productParcel(Product $product): Parcel
    {
        $length = self::measure($product->getAttribute('depth_mm'));
        $width = self::measure($product->getAttribute('width_mm'));
        $height = self::measure($product->getAttribute('height_mm'));
        $complete = $length !== null && $width !== null && $height !== null;

        return new Parcel(
            self::measure($product->getAttribute('unit_weight_g')),
            $complete ? $length : null,
            $complete ? $width : null,
            $complete ? $height : null,
        );
    }

    /**
     * A weight or size of 0 means "not entered", like null.
     */
    private static function measure(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    /**
     * order_valuation/ with the row's service, right before the send: Apaczka refuses here what
     * it would refuse in order_send/, and nothing has been created yet.
     *
     * @param  array<string, mixed>  $order
     *
     * @throws ShipmentOperationFailed
     */
    private function revaluate(ApaczkaServiceData $service, array $order): void
    {
        try {
            $response = $this->client->valuation($order, (int) config('apaczka.timeouts.default', 15));
        } catch (ApaczkaException $exception) {
            throw ShipmentOperationFailed::carrier($exception->getMessage(), transient: $exception->outcomeUnknown());
        }

        $table = $response['price_table'] ?? null;

        if (!is_array($table) || !is_array($table[$service->serviceId] ?? null)) {
            throw ShipmentOperationFailed::carrier(__('apaczka::shipments.errors.service_unavailable'));
        }
    }

    /**
     * Courier windows of the next COURIER_DAYS days pickup_hours/ lists for the sender's postal
     * code, keyed by SendingMethodKey::courier(). Empty for a service without courier pickup or
     * when the call fails: the form then offers drop-off only.
     *
     * @return array<string, string>
     */
    private function courierWindows(ApaczkaServiceData $service): array
    {
        $postalCode = $this->settings->sender()['postal_code'];

        if (!$service->pickupCourier || $postalCode === '') {
            return [];
        }

        try {
            // One call per create: shipping-core reads the options twice (validation, then the send).
            $response = Cache::remember(
                self::PICKUP_HOURS_CACHE_PREFIX.$service->serviceId.'.'.$postalCode,
                self::PICKUP_HOURS_CACHE_SECONDS,
                fn (): array => $this->client->call('pickup_hours', ['postal_code' => $postalCode, 'service_id' => OrderPayload::serviceId($service)], self::PICKUP_HOURS_TIMEOUT),
            );
        } catch (Throwable $exception) {
            Log::info('Apaczka pickup hours are unavailable; only drop-off is offered.', ['service_id' => $service->serviceId, 'exception' => $exception::class]);

            return [];
        }

        // Apaczka's pickup hours are Polish local time; a window of today that has ended is dropped.
        $now = CarbonImmutable::now(self::PICKUP_TIMEZONE);
        $today = $now->toDateString();
        $days = [];

        foreach (is_array($response['hours'] ?? null) ? $response['hours'] : [] as $key => $entry) {
            $date = is_array($entry) && is_string($entry['date'] ?? null) ? $entry['date'] : (string) $key;

            if (preg_match(self::DATE_PATTERN, $date) !== 1 || $date < $today) {
                continue;
            }

            $days[$date] = array_values(array_filter(
                self::windows(is_array($entry) ? ($entry['services'] ?? $entry) : null, $service->serviceId),
                static fn (array $window): bool => $date !== $today || $window[1] > $now->format('H:i'),
            ));
        }

        ksort($days);
        $windows = [];

        foreach (array_slice(array_filter($days), 0, self::COURIER_DAYS, true) as $date => $dayWindows) {
            foreach ($dayWindows as [$from, $to]) {
                $windows[SendingMethodKey::courier($date, $from, $to)] = (string) __('apaczka::shipments.sending_methods.courier', [
                    'date' => CarbonImmutable::parse($date)->format('d.m.Y'),
                    'from' => $from,
                    'to' => $to,
                ]);
            }
        }

        return $windows;
    }

    /**
     * The pickup windows in one pickup_hours/ day, read defensively (its shape is not documented):
     * a node with a from and a to time is a window; the service's own entry is preferred, and an
     * entry of another service is skipped.
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function windows(mixed $node, string $serviceId): array
    {
        if (!is_array($node)) {
            return [];
        }

        if (is_array($node[$serviceId] ?? null)) {
            $node = $node[$serviceId];
        }

        if (isset($node['service_id']) && self::scalar($node['service_id']) !== $serviceId) {
            return [];
        }

        $from = self::time($node, self::WINDOW_FROM_KEYS);
        $to = self::time($node, self::WINDOW_TO_KEYS);

        if ($from !== null && $to !== null) {
            return $from < $to ? [[$from, $to]] : [];
        }

        $windows = [];

        foreach ($node as $child) {
            foreach (self::windows($child, $serviceId) as $window) {
                $windows[$window[0].'-'.$window[1]] = $window;
            }
        }

        return array_values($windows);
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @param  list<string>  $keys
     */
    private static function time(array $node, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $node[$key] ?? null;

            if (is_string($value) && preg_match(self::TIME_PATTERN, $value) === 1) {
                return substr($value, 0, 5);
            }
        }

        return null;
    }

    private static function scalar(mixed $value): ?string
    {
        return is_scalar($value) && !is_bool($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }
}
