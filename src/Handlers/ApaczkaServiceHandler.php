<?php

declare(strict_types=1);

namespace Core45\Apaczka\Handlers;

use App\Models\Currency;
use App\Models\Order;
use App\Models\Shipping;
use Carbon\CarbonImmutable;
use Core45\Apaczka\Api\ApaczkaClient;
use Core45\Apaczka\Api\ApaczkaException;
use Core45\Apaczka\Models\ApaczkaPoint;
use Core45\Apaczka\Pricing\ApaczkaPriceQuoter;
use Core45\Apaczka\Services\ApaczkaServiceData;
use Core45\Apaczka\Settings\ApaczkaSettings;
use Core45\Apaczka\Shipments\ApaczkaShipments;
use Core45\Apaczka\Support\Scalar;
use Core45\Apaczka\Tracking\ApaczkaStatusMap;
use Core45\Shipping\Contracts\Capabilities\CancelsShipments;
use Core45\Shipping\Contracts\Capabilities\CreatesShipments;
use Core45\Shipping\Contracts\Capabilities\ProvidesLabels;
use Core45\Shipping\Contracts\Capabilities\QuotesShippingPrices;
use Core45\Shipping\Contracts\Capabilities\TracksShipments;
use Core45\Shipping\Contracts\ShippingHandler;
use Core45\Shipping\DeliveryPoint;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Pricing\Parcel;
use Core45\Shipping\Pricing\ShippingPriceQuote;
use Core45\Shipping\Pricing\ShippingPriceRequest;
use Core45\Shipping\Shipments\Data\ShipmentCreationOptions;
use Core45\Shipping\Shipments\Data\ShipmentLabel;
use Core45\Shipping\Shipments\Data\ShipmentRequest;
use Core45\Shipping\Shipments\Data\ShipmentResult;
use Core45\Shipping\Shipments\Data\TrackingEvent;
use Core45\Shipping\Shipments\Data\TrackingResult;
use Throwable;

/**
 * One shipping handler per Apaczka service: key apaczka_{service_id}.
 */
final readonly class ApaczkaServiceHandler implements CancelsShipments, CreatesShipments, ProvidesLabels, QuotesShippingPrices, ShippingHandler, TracksShipments
{
    public const string KEY_PREFIX = 'apaczka_';

    public const string PICKER = 'apaczka-point-picker';

    private const string COD_CURRENCY = 'PLN';

    private const string SELF_TEST_COUNTRY = 'PL';

    /** Apaczka prices in PLN. */
    private const string QUOTE_CURRENCY = 'PLN';

    /** A waybill goes into the tracking/{waybill}/ route, so only route-safe ones are used. */
    private const string WAYBILL_PATTERN = '/^[A-Za-z0-9-]{1,64}\z/';

    public function __construct(private ApaczkaServiceData $service) {}

    public function key(): string
    {
        return self::KEY_PREFIX.strtolower($this->service->serviceId);
    }

    public function label(): string
    {
        return $this->service->name;
    }

    public function service(): ApaczkaServiceData
    {
        return $this->service;
    }

    public function requiresDeliveryPoint(): bool
    {
        return $this->service->doorToPoint || $this->service->pointToPoint;
    }

    public function pickerComponent(): ?string
    {
        return $this->requiresDeliveryPoint() ? self::PICKER : null;
    }

    public function resolvePoint(string $code): ?DeliveryPoint
    {
        $code = trim($code);

        if ($code === '' || $this->service->pointsType === null || $this->service->pointsType === '') {
            return null;
        }

        $point = ApaczkaPoint::query()
            ->where('points_type', $this->service->pointsType)
            ->where('code', $code)
            ->where('operating', true)
            ->first();

        if ($point === null) {
            return null;
        }

        return new DeliveryPoint(
            handler: $this->key(),
            code: $point->code,
            label: $point->name,
            addressLines: array_values(array_filter([$point->street, trim($point->postcode.' '.$point->city)], static fn (string $line): bool => $line !== '')),
            city: $point->city,
            postcode: $point->postcode,
            country: strtoupper($point->country_code),
            meta: [DeliveryPoint::META_CASH_ON_DELIVERY => $point->cod, 'supplier' => $point->supplier],
        );
    }

    /**
     * Whether the service can collect cash on delivery at all. Deliberately not tied to the bank
     * account: shipping-core reads it to decide that an unpaid on-delivery order still has to
     * collect, so a missing account must refuse the shipment loudly, never let the parcel go
     * without its cash. Checkout stops offering it through maxCashOnDeliveryAmount() instead.
     */
    public function supportsCashOnDelivery(): bool
    {
        return $this->service->codCapable;
    }

    /**
     * PLN only, and only while a valid payout bank account is set (null otherwise, so checkout
     * does not offer cash on delivery and a shipment with it is refused); the ceiling is the
     * settings page value for this service, else the config default. Read per call, since
     * handlers live in a boot-time registry.
     */
    public function maxCashOnDeliveryAmount(Currency $currency): ?int
    {
        $settings = app(ApaczkaSettings::class);

        if (strtoupper($currency->code) !== self::COD_CURRENCY || $settings->codBankAccount() === null) {
            return null;
        }

        return $settings->codMaxAmount($this->service->serviceId);
    }

    public function diagnose(): array
    {
        return [];
    }

    /**
     * Resolved per call, never held: handlers live in a boot-time singleton registry, while the
     * quoter is scoped and carries one request's time budget.
     */
    public function quoteShipping(ShippingPriceRequest $request): ?ShippingPriceQuote
    {
        return app(ApaczkaPriceQuoter::class)->quote($this->service, $request);
    }

    public function shipmentOptions(Order $order): ShipmentCreationOptions
    {
        return self::shipments()->shipmentOptions($this->service, $order);
    }

    public function createShipment(ShipmentRequest $request): ShipmentResult
    {
        return self::shipments()->createShipment($this->service, $request);
    }

    public function hasLabel(Shipment $shipment): bool
    {
        return self::shipments()->hasLabel($shipment);
    }

    public function shipmentLabel(Shipment $shipment): ShipmentLabel
    {
        return self::shipments()->label($shipment);
    }

    public function canCancel(Shipment $shipment): bool
    {
        return self::shipments()->canCancel($shipment);
    }

    public function cancel(Shipment $shipment): bool
    {
        return self::shipments()->cancel($shipment);
    }

    /**
     * tracking/{waybill}/ in production. The sandbox has no tracking/, and a shipment without a
     * waybill yet has nothing to track there, so both read order/{id}/ instead. Its one status has
     * no time of its own: it is stamped with the poll time and sent as a local event, which only
     * moves the shipment forward and never hides a carrier event (a push) stamped earlier. It
     * becomes an event only when it moves the shipment to a later stage, so a lagging answer is
     * dropped and repeated polls add no history.
     *
     * @throws ShipmentOperationFailed
     */
    public function track(Shipment $shipment): TrackingResult
    {
        $orderId = trim((string) $shipment->external_id);

        if ($orderId === '') {
            throw ShipmentOperationFailed::notInState('track');
        }

        if (!ApaczkaClient::isConfigured()) {
            throw ShipmentOperationFailed::carrier(__('apaczka::messages.errors.not_configured'));
        }

        $waybill = trim((string) $shipment->tracking_number);
        $client = app(ApaczkaClient::class);

        try {
            if (!config('apaczka.sandbox') && preg_match(self::WAYBILL_PATTERN, $waybill) === 1) {
                return new TrackingResult(self::trackingEvents($client->tracking($waybill)));
            }

            $response = $client->order($orderId);
        } catch (ApaczkaException $exception) {
            throw ShipmentOperationFailed::carrier($exception->getMessage(), transient: $exception->outcomeUnknown());
        }

        $order = is_array($response['order'] ?? null) ? $response['order'] : $response;
        $status = Scalar::string($order['status'] ?? null);
        $mapped = $status === null ? null : ApaczkaStatusMap::map($status);
        $events = $status !== null && $mapped instanceof ShipmentStatus && self::stage($mapped) > self::stage($shipment->status)
            ? [new TrackingEvent($status, CarbonImmutable::now(), $mapped, ['source' => 'order', 'status' => $status], local: true)]
            : [];

        return new TrackingResult($events, Scalar::string($order['waybill_number'] ?? null));
    }

    /**
     * config('apaczka.tracking_url') with {waybill} replaced, or null without one of them.
     */
    public function trackingUrl(Shipment $shipment): ?string
    {
        $template = config('apaczka.tracking_url');
        $waybill = trim((string) $shipment->tracking_number);

        if (!is_string($template) || !str_contains($template, '{waybill}') || $waybill === '') {
            return null;
        }

        return str_replace('{waybill}', rawurlencode($waybill), $template);
    }

    /**
     * A domestic request for the first shipping row bound to this handler: a point service is
     * priced to one operating PL point of its type, a door service to the sender's own postcode
     * and city. Null when no row is bound, no such point is synced or the sender address is unset.
     */
    public function quoteSelfTestRequest(): ?ShippingPriceRequest
    {
        $row = Shipping::query()->where('handler', $this->key())->orderBy('id')->first();

        if (!$row instanceof Shipping) {
            return null;
        }

        if ($this->requiresDeliveryPoint()) {
            $point = $this->service->pointsType === null || $this->service->pointsType === '' ? null : ApaczkaPoint::query()
                ->where('points_type', $this->service->pointsType)
                ->where('country_code', self::SELF_TEST_COUNTRY)
                ->where('operating', true)
                ->orderBy('id')
                ->first();

            return $point instanceof ApaczkaPoint ? $this->selfTestRequest($row, $point->postcode, $point->city, $point->code) : null;
        }

        $sender = app(ApaczkaSettings::class)->sender();

        if ($sender['postal_code'] === '' || $sender['city'] === '') {
            return null;
        }

        return $this->selfTestRequest($row, $sender['postal_code'], $sender['city'], null);
    }

    /**
     * Resolved per call like the quoter: handlers live in a boot-time singleton registry.
     */
    private static function shipments(): ApaczkaShipments
    {
        return app(ApaczkaShipments::class);
    }

    /**
     * The events of a tracking/{waybill}/ answer; its times are ISO 8601 (UTC without an offset).
     * An entry without a status or a readable time is skipped.
     *
     * @param  array<string, mixed>  $response
     * @return list<TrackingEvent>
     */
    private static function trackingEvents(array $response): array
    {
        $events = [];

        foreach (is_array($response['data'] ?? null) ? $response['data'] : [] as $entry) {
            $status = is_array($entry) ? Scalar::string($entry['status'] ?? null) : null;
            $time = is_array($entry) ? Scalar::string($entry['updated_at'] ?? null) : null;

            if ($status === null || $time === null) {
                continue;
            }

            try {
                $occurredAt = CarbonImmutable::parse($time, 'UTC');
            } catch (Throwable) {
                continue;
            }

            $events[] = new TrackingEvent($status, $occurredAt, ApaczkaStatusMap::map($status), array_filter([
                'source' => 'tracking',
                'status' => $status,
                'status_original' => Scalar::string($entry['status_original'] ?? null),
                'description' => Scalar::string($entry['description'] ?? null),
                'place' => Scalar::string($entry['place'] ?? null),
                'updated_at' => $time,
            ], static fn (?string $value): bool => $value !== null));
        }

        return $events;
    }

    /**
     * Delivery progress, for the forward-only order/{id}/ fallback. Final statuses rank last.
     */
    private static function stage(ShipmentStatus $status): int
    {
        return match ($status) {
            ShipmentStatus::Created => 0,
            ShipmentStatus::Confirmed => 1,
            ShipmentStatus::InTransit => 2,
            ShipmentStatus::ReadyForPickup => 3,
            ShipmentStatus::Delivered, ShipmentStatus::Returned, ShipmentStatus::Cancelled, ShipmentStatus::Failed => 4,
        };
    }

    private function selfTestRequest(Shipping $row, string $postcode, string $city, ?string $pointCode): ShippingPriceRequest
    {
        return new ShippingPriceRequest(
            shippingId: $row->id,
            countryCode: self::SELF_TEST_COUNTRY,
            postcode: $postcode,
            city: $city,
            pointCode: $pointCode,
            parcels: [new Parcel(null, null, null, null)],
            goodsValue: 0,
            currency: self::QUOTE_CURRENCY,
            selfTest: true,
        );
    }
}
