<?php

declare(strict_types=1);

namespace Core45\Apaczka\Shipments;

use Core45\Apaczka\Services\ApaczkaServiceData;
use Core45\Apaczka\Settings\ApaczkaSettings;
use Core45\Apaczka\Support\WebhookSecret;
use Core45\Shipping\Pricing\Parcel;
use Core45\Shipping\Pricing\ShippingPriceRequest;

/**
 * Builds the Apaczka order object (the value of "order" in order_valuation and order_send).
 * Weights are sent in kg and dimensions as dimension1/2/3 in cm: Apaczka silently ignores
 * unknown keys, so length/width/height would be dropped.
 */
final class OrderPayload
{
    private const string SHIPMENT_TYPE = 'PACZKA';

    /**
     * The valuation order of one price request. A point service gets the chosen point as the
     * receiver's foreign_address_id; before a point is chosen it is priced to the destination
     * postcode and city.
     *
     * @return array<string, mixed>
     */
    public static function forQuote(ApaczkaServiceData $service, ShippingPriceRequest $request, ApaczkaSettings $settings): array
    {
        $receiver = array_filter([
            'country_code' => strtoupper($request->countryCode),
            'postal_code' => $request->postcode,
            'city' => $request->city,
        ], static fn (?string $value): bool => $value !== null && trim($value) !== '');

        if (($service->doorToPoint || $service->pointToPoint) && $request->pointCode !== null && trim($request->pointCode) !== '') {
            $receiver['foreign_address_id'] = trim($request->pointCode);
        }

        return [
            'service_id' => self::serviceId($service),
            'address' => [
                'sender' => self::sender($settings),
                'receiver' => $receiver,
            ],
            'shipment' => array_map(
                static fn (Parcel $parcel): array => self::shipment($parcel, $settings->parcelDefaults()),
                $request->parcels,
            ),
            'pickup' => ['type' => $settings->pickupType()->value],
        ];
    }

    /**
     * The order_send/ order of one shipment. The shop reference goes into comment, which
     * order/{id}/ echoes, so a lost call can be matched to its row later (SendRecovery).
     * push_tracking_url points Apaczka's status pushes at this shop's webhook.
     *
     * @param  array<string, string>  $receiver  ReceiverAddress::fromOrder(), with foreign_address_id for a point
     * @param  list<Parcel>  $parcels  a null field takes the settings parcel
     * @param  array{type: string, date?: string, hours_from?: string, hours_to?: string}  $pickup
     * @param  array{amount: int, currency: string, bankaccount_id?: string, bankaccount?: string}|null  $cashOnDelivery  grosze
     * @param  int|null  $shipmentValue  declared value in grosze
     * @return array<string, mixed>
     */
    public static function forShipment(
        ApaczkaServiceData $service,
        ApaczkaSettings $settings,
        array $receiver,
        array $parcels,
        array $pickup,
        string $reference,
        ?array $cashOnDelivery = null,
        ?int $shipmentValue = null,
    ): array {
        $defaults = $settings->parcelDefaults();
        $webhookToken = WebhookSecret::path();

        return array_filter([
            'service_id' => self::serviceId($service),
            'address' => [
                'sender' => self::sender($settings),
                'receiver' => $receiver,
            ],
            'shipment' => array_map(static fn (Parcel $parcel): array => self::shipment($parcel, $defaults), $parcels),
            'pickup' => $pickup,
            'content' => (string) __('apaczka::shipments.content', ['reference' => $reference]),
            'comment' => $reference,
            'cod' => $cashOnDelivery,
            'shipment_value' => $shipmentValue,
            'push_tracking_url' => $webhookToken === '' ? null : route('apaczka.webhook', $webhookToken),
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Apaczka service ids are integers; a non-numeric id is passed through unchanged.
     */
    public static function serviceId(ApaczkaServiceData $service): int|string
    {
        return ctype_digit($service->serviceId) ? (int) $service->serviceId : $service->serviceId;
    }

    /**
     * The sender address of the settings page, in Apaczka's address keys. Unset fields are left out.
     *
     * @return array<string, string>
     */
    private static function sender(ApaczkaSettings $settings): array
    {
        $sender = $settings->sender();

        return array_filter([
            'name' => $sender['name'],
            'contact_person' => $sender['contact_person'] !== '' ? $sender['contact_person'] : $sender['name'],
            'line1' => $sender['street'],
            'postal_code' => $sender['postal_code'],
            'city' => $sender['city'],
            'country_code' => strtoupper($sender['country_code']),
            'phone' => $sender['phone'],
            'email' => $sender['email'],
        ], static fn (string $value): bool => $value !== '');
    }

    /**
     * One parcel; a null field takes the settings default.
     *
     * @return array{shipment_type_code: string, is_nstd: int, weight: float, dimension1: int, dimension2: int, dimension3: int}
     */
    private static function shipment(Parcel $parcel, Parcel $defaults): array
    {
        return [
            'shipment_type_code' => self::SHIPMENT_TYPE,
            'is_nstd' => 0,
            'weight' => round(($parcel->weightGrams ?? (int) $defaults->weightGrams) / 1000, 3),
            'dimension1' => self::centimetres($parcel->lengthMm ?? (int) $defaults->lengthMm),
            'dimension2' => self::centimetres($parcel->widthMm ?? (int) $defaults->widthMm),
            'dimension3' => self::centimetres($parcel->heightMm ?? (int) $defaults->heightMm),
        ];
    }

    /**
     * Millimetres to whole centimetres, rounded up so a parcel is never declared smaller.
     */
    private static function centimetres(int $millimetres): int
    {
        return intdiv($millimetres + 9, 10);
    }
}
