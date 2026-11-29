<?php

declare(strict_types=1);

namespace Core45\Apaczka\Shipments;

use Core45\Apaczka\Enums\PickupType;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;

/**
 * The sending method keys of the Create shipment form (D5): 'self' (the sender drops the parcel
 * off) or one courier pickup window, "courier:{date}:{from}-{to}" with the date as Y-m-d and the
 * hours as HH:MM.
 */
final class SendingMethodKey
{
    public const string SELF = 'self';

    private const string COURIER_PREFIX = 'courier:';

    /** The hours contain colons themselves, so the key is matched as a whole, never split. */
    private const string COURIER_PATTERN = '/^courier:(\d{4}-\d{2}-\d{2}):((?:[01]\d|2[0-3]):[0-5]\d)-((?:[01]\d|2[0-3]):[0-5]\d)\z/';

    public static function courier(string $date, string $from, string $to): string
    {
        return self::COURIER_PREFIX."{$date}:{$from}-{$to}";
    }

    /**
     * @return array{type: PickupType, date: ?string, from: ?string, to: ?string}
     *
     * @throws ShipmentOperationFailed when the key is neither 'self' nor a courier window
     */
    public static function parse(string $key): array
    {
        if ($key === self::SELF) {
            return ['type' => PickupType::Self, 'date' => null, 'from' => null, 'to' => null];
        }

        if (preg_match(self::COURIER_PATTERN, $key, $matches) !== 1) {
            throw ShipmentOperationFailed::invalidOption('sending_method');
        }

        return ['type' => PickupType::Courier, 'date' => $matches[1], 'from' => $matches[2], 'to' => $matches[3]];
    }
}
