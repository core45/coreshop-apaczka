<?php

declare(strict_types=1);

namespace Core45\Apaczka\Pricing;

/**
 * The customer price of one Apaczka shipment: gross x (1 + percent / 100), rounded up to a whole
 * minor unit, plus the fixed markup once per shipment. Never below 0.
 */
final class Markup
{
    /**
     * @param  int  $gross  Apaczka gross price in minor units of the main currency.
     * @param  string  $percent  Percent with up to two decimals (apaczka_shipping_rows.markup_percent).
     * @param  int  $fixed  Minor units of the main currency, added once.
     */
    public static function apply(int $gross, string $percent, int $fixed): int
    {
        $basisPoints = (int) round((float) $percent * 100);

        return max(0, intdiv($gross * (10000 + $basisPoints) + 9999, 10000) + $fixed);
    }
}
