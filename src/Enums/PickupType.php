<?php

declare(strict_types=1);

namespace Core45\Apaczka\Enums;

/**
 * How the parcel reaches the carrier: the sender drops it off (SELF) or a courier collects it.
 */
enum PickupType: string
{
    case Self = 'SELF';
    case Courier = 'COURIER';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::Self->value => __('apaczka::settings.pickup_types.self'),
            self::Courier->value => __('apaczka::settings.pickup_types.courier'),
        ];
    }
}
