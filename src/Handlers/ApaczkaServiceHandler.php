<?php

declare(strict_types=1);

namespace Core45\Apaczka\Handlers;

use App\Models\Currency;
use Core45\Apaczka\Models\ApaczkaPoint;
use Core45\Apaczka\Services\ApaczkaServiceData;
use Core45\Apaczka\Settings\ApaczkaSettings;
use Core45\Shipping\Contracts\ShippingHandler;
use Core45\Shipping\DeliveryPoint;

/**
 * One shipping handler per Apaczka service: key apaczka_{service_id}.
 */
final readonly class ApaczkaServiceHandler implements ShippingHandler
{
    public const string KEY_PREFIX = 'apaczka_';

    public const string PICKER = 'apaczka-point-picker';

    private const string COD_CURRENCY = 'PLN';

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
}
