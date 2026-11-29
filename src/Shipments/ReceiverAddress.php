<?php

declare(strict_types=1);

namespace Core45\Apaczka\Shipments;

use App\Models\Country;
use App\Models\Order;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;

/**
 * The order_send receiver of an order, in Apaczka's address keys.
 *
 * The address comes from the structured alternative address columns when the customer gave an
 * alternative address (any column filled, or data.shipping_destination.is_alternative), else
 * from the customer's own street, postal code and city. An order placed with the old free-text
 * alternative address has the flag but no columns: it is never sent to the customer's own
 * address, so a door delivery refuses it as incomplete.
 */
final class ReceiverAddress
{
    /** @var list<string> */
    public const array STRUCTURED_COLUMNS = ['shipping_street', 'shipping_postal_code', 'shipping_city'];

    /** The customer's own address columns, in the order of STRUCTURED_COLUMNS. */
    private const array CUSTOMER_COLUMNS = ['street', 'postal_code', 'city'];

    /** Apaczka's address keys, in the order of STRUCTURED_COLUMNS. */
    private const array ADDRESS_KEYS = ['line1', 'postal_code', 'city'];

    /**
     * Name (the company for a company order), contact person, street, postal code, city,
     * country code, phone and email; empty parts are left out. A point delivery
     * ($doorDelivery false) is sent to the point, so its address may be incomplete.
     *
     * @return array<string, string>
     *
     * @throws ShipmentOperationFailed when a door delivery misses the name or a part of the address
     */
    public static function fromOrder(Order $order, bool $doorDelivery = true): array
    {
        $columns = self::usesAlternativeAddress($order) ? self::STRUCTURED_COLUMNS : self::CUSTOMER_COLUMNS;
        $address = [];

        foreach ($columns as $index => $column) {
            $address[self::ADDRESS_KEYS[$index]] = self::text($order->getAttribute($column));
        }

        $person = trim(self::text($order->getAttribute('first_name')).' '.self::text($order->getAttribute('family_name')));
        $company = (bool) $order->getAttribute('is_company') ? self::text($order->getAttribute('company_name')) : '';

        $receiver = [
            'name' => $company !== '' ? $company : $person,
            'contact_person' => $person,
            ...$address,
            'country_code' => self::countryCode($order),
            'phone' => self::text($order->getAttribute('phone')),
            'email' => self::email($order),
        ];

        if ($doorDelivery && in_array('', [$receiver['name'], $receiver['line1'], $receiver['postal_code'], $receiver['city'], $receiver['country_code']], true)) {
            throw ShipmentOperationFailed::carrier(__('apaczka::shipments.errors.receiver_incomplete'));
        }

        return array_filter($receiver, static fn (string $value): bool => $value !== '');
    }

    private static function usesAlternativeAddress(Order $order): bool
    {
        foreach (self::STRUCTURED_COLUMNS as $column) {
            if (self::text($order->getAttribute($column)) !== '') {
                return true;
            }
        }

        $data = $order->getAttribute('data');

        return is_array($data) && ($data['shipping_destination']['is_alternative'] ?? false) === true;
    }

    /**
     * The delivery country (shipping_country_id, else the customer's country_id), as its ISO code.
     */
    private static function countryCode(Order $order): string
    {
        $id = $order->getAttribute('shipping_country_id') ?? $order->getAttribute('country_id');
        $country = is_numeric($id) ? Country::query()->find((int) $id) : null;

        return $country instanceof Country ? strtoupper(self::text($country->getAttribute('short_code'))) : '';
    }

    private static function email(Order $order): string
    {
        $email = self::text($order->getAttribute('contact_email'));

        return $email !== '' ? $email : self::text($order->user?->getAttribute('email'));
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
