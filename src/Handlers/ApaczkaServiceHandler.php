<?php

declare(strict_types=1);

namespace Core45\Apaczka\Handlers;

use App\Models\Currency;
use App\Models\Order;
use App\Models\Shipping;
use Core45\Apaczka\Models\ApaczkaPoint;
use Core45\Apaczka\Pricing\ApaczkaPriceQuoter;
use Core45\Apaczka\Services\ApaczkaServiceData;
use Core45\Apaczka\Settings\ApaczkaSettings;
use Core45\Apaczka\Shipments\ApaczkaShipments;
use Core45\Shipping\Contracts\Capabilities\CancelsShipments;
use Core45\Shipping\Contracts\Capabilities\CreatesShipments;
use Core45\Shipping\Contracts\Capabilities\ProvidesLabels;
use Core45\Shipping\Contracts\Capabilities\QuotesShippingPrices;
use Core45\Shipping\Contracts\ShippingHandler;
use Core45\Shipping\DeliveryPoint;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Pricing\Parcel;
use Core45\Shipping\Pricing\ShippingPriceQuote;
use Core45\Shipping\Pricing\ShippingPriceRequest;
use Core45\Shipping\Shipments\Data\ShipmentCreationOptions;
use Core45\Shipping\Shipments\Data\ShipmentLabel;
use Core45\Shipping\Shipments\Data\ShipmentRequest;
use Core45\Shipping\Shipments\Data\ShipmentResult;

/**
 * One shipping handler per Apaczka service: key apaczka_{service_id}.
 */
final readonly class ApaczkaServiceHandler implements CancelsShipments, CreatesShipments, ProvidesLabels, QuotesShippingPrices, ShippingHandler
{
    public const string KEY_PREFIX = 'apaczka_';

    public const string PICKER = 'apaczka-point-picker';

    private const string COD_CURRENCY = 'PLN';

    private const string SELF_TEST_COUNTRY = 'PL';

    /** Apaczka prices in PLN. */
    private const string QUOTE_CURRENCY = 'PLN';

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

    public function supportsCashOnDelivery(): bool
    {
        return $this->service->codCapable;
    }

    /**
     * PLN only; the ceiling is the settings page value for this service, else the config default.
     */
    public function maxCashOnDeliveryAmount(Currency $currency): ?int
    {
        if (strtoupper($currency->code) !== self::COD_CURRENCY) {
            return null;
        }

        return app(ApaczkaSettings::class)->codMaxAmount($this->service->serviceId);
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
