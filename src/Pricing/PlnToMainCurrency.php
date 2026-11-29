<?php

declare(strict_types=1);

namespace Core45\Apaczka\Pricing;

use App\Models\Currency;

/**
 * Apaczka prices in PLN; host lines are priced in the shop's main currency. A currency's
 * exchange_rate means "1 unit of it = rate units of the main currency" (host CurrencyService).
 *
 * The main currency is the currencies row flagged main_currency, else config money.defaultCurrency:
 * the same source the markup page labels markup_fixed with (ApaczkaShippingRowsPage), and the
 * same row the host CurrencyService::getMainCurrency() reads. CurrencyService itself is not used:
 * it does not exist outside the Coreshop host (standalone package tests).
 *
 * The main currency row is read once per instance; the scoped ApaczkaPriceQuoter holds one
 * instance per request, so several quotes in one checkout render share one lookup.
 */
final class PlnToMainCurrency
{
    private const string PLN = 'PLN';

    private bool $mainLoaded = false;

    private ?Currency $main = null;

    /**
     * @return int|null minor units of the main currency; null when PLN has no row or no rate above 0,
     *                  or when no currency is main and the fallback is not PLN (rates are relative to the main row)
     */
    public function convert(int $grosze): ?int
    {
        $main = $this->mainCurrency();

        if (!$main instanceof Currency) {
            return $this->mainCurrencyCode() === self::PLN ? $grosze : null;
        }

        if (strtoupper($main->code) === self::PLN) {
            return $grosze;
        }

        $pln = Currency::query()->where('code', self::PLN)->first();

        if (!$pln instanceof Currency || (float) $pln->exchange_rate <= 0) {
            return null;
        }

        return (int) round($grosze * (float) $pln->exchange_rate);
    }

    public function mainCurrencyCode(): string
    {
        $code = $this->mainCurrency()?->code;

        return strtoupper(is_string($code) && $code !== '' ? $code : (string) config('money.defaultCurrency', 'EUR'));
    }

    private function mainCurrency(): ?Currency
    {
        if (!$this->mainLoaded) {
            $this->main = Currency::query()->where('main_currency', true)->first();
            $this->mainLoaded = true;
        }

        return $this->main;
    }
}
