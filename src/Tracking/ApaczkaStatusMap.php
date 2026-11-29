<?php

declare(strict_types=1);

namespace Core45\Apaczka\Tracking;

use Core45\Shipping\Enums\ShipmentStatus;
use Illuminate\Support\Facades\Log;

/**
 * Apaczka statuses onto shipping-core's statuses. The push webhook and the tracking/ poll use
 * different lists (api-docs, read 2026-11-29); both are mapped here, including the two spellings
 * CANCELED (push) and CANCELLED (poll).
 *
 * Delivered, Returned and Cancelled are final in shipping-core, so only unambiguous statuses map
 * to them. Exception states (pickup expired, claimed, avizo, correction, ...) are known but map
 * to null: kept raw in carrier_status, status unchanged, because the parcel may still move on.
 * SENT is the cash on delivery payout, not a dispatch. A status in neither list is unknown:
 * null too, and logged once per process.
 */
final class ApaczkaStatusMap
{
    /** @var array<string, ShipmentStatus> */
    private const array MAP = [
        'NEW' => ShipmentStatus::Created,

        'READY_TO_SEND' => ShipmentStatus::Confirmed,
        'ADVISING' => ShipmentStatus::Confirmed,

        'POSTED' => ShipmentStatus::InTransit,
        'PICKUP' => ShipmentStatus::InTransit,
        'ON_THE_WAY' => ShipmentStatus::InTransit,
        'IN_TRANSIT' => ShipmentStatus::InTransit,
        'OUT_FOR_DELIVERY' => ShipmentStatus::InTransit,

        'READY_TO_PICKUP' => ShipmentStatus::ReadyForPickup,
        'REMINDER_SENT' => ShipmentStatus::ReadyForPickup,

        'DELIVERED' => ShipmentStatus::Delivered,
        'DELIVERED_NO_SYSTEM' => ShipmentStatus::Delivered,

        'RETURNED' => ShipmentStatus::Returned,
        'RETURNED_TO_SHIPPER' => ShipmentStatus::Returned,

        'CANCELED' => ShipmentStatus::Cancelled,
        'CANCELLED' => ShipmentStatus::Cancelled,
    ];

    /**
     * Known statuses deliberately left unmapped (kept raw, status unchanged, not logged).
     *
     * @var list<string>
     */
    public const array UNMAPPED = [
        'WAITING_FOR_PAYOUT', 'SENT', 'AVIZO', 'OTHER', 'UNKNOWN', 'PICKUP_EXPIRED', 'CLAIMED',
        'EXCEPTION', 'CORRECTION',
    ];

    /** @var array<string, true> */
    private static array $loggedUnknown = [];

    public static function map(string $status): ?ShipmentStatus
    {
        $status = strtoupper(trim($status));

        if (isset(self::MAP[$status])) {
            return self::MAP[$status];
        }

        if (!in_array($status, self::UNMAPPED, true) && !isset(self::$loggedUnknown[$status])) {
            self::$loggedUnknown[$status] = true;
            Log::warning('apaczka: unknown tracking status kept raw, shipment status unchanged', ['status' => mb_substr($status, 0, 100)]);
        }

        return null;
    }
}
