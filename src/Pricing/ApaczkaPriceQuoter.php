<?php

declare(strict_types=1);

namespace Core45\Apaczka\Pricing;

use Carbon\CarbonImmutable;
use Core45\Apaczka\Api\ApaczkaClient;
use Core45\Apaczka\Api\ApaczkaException;
use Core45\Apaczka\Models\ApaczkaShippingRow;
use Core45\Apaczka\Services\ApaczkaServiceData;
use Core45\Apaczka\Settings\ApaczkaSettings;
use Core45\Apaczka\Shipments\OrderPayload;
use Core45\Shipping\Pricing\ShippingPriceQuote;
use Core45\Shipping\Pricing\ShippingPriceRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Live Apaczka prices for checkout, bounded so a hanging Apaczka never stalls the page:
 * - a breaker (shared through the cache) stops every quote for breaker_seconds after a
 *   connection failure, timeout or unusable answer;
 * - a per-request budget (request_budget_ms) caps the time all quotes of one request spend
 *   waiting on Apaczka. The container binds this class scoped, so the budget resets with each
 *   request or job.
 *
 * - a request with more than quote.max_parcels parcels is never sent: a very large cart cannot
 *   become a costly or slow valuation, and it is no Apaczka failure, so the breaker stays shut.
 *
 * Self-test requests (the doctor) skip both and never open the breaker. Null always means "use
 * the zone rate": quote() never throws, so a bad request or a cache outage cannot break the
 * checkout render. Each fallback logs one info line with a reason, never Apaczka's message.
 */
final class ApaczkaPriceQuoter
{
    public const string BREAKER_KEY = 'apaczka.quote.breaker_until';

    /** Milliseconds this request already spent waiting on Apaczka quotes. */
    private int $spentMs = 0;

    public function __construct(
        private readonly ApaczkaClient $client,
        private readonly ApaczkaSettings $settings,
        private readonly PlnToMainCurrency $currency,
    ) {}

    public function quote(ApaczkaServiceData $service, ShippingPriceRequest $request): ?ShippingPriceQuote
    {
        try {
            return $this->quoteOrFallBack($service, $request);
        } catch (Throwable $exception) {
            self::logFallback($service, 'error', ['exception' => $exception::class]);

            return null;
        }
    }

    private function quoteOrFallBack(ApaczkaServiceData $service, ShippingPriceRequest $request): ?ShippingPriceQuote
    {
        if (count($request->parcels) > max(1, (int) config('apaczka.quote.max_parcels', 20))) {
            self::logFallback($service, 'too_many_parcels', ['parcels' => count($request->parcels)]);

            return null;
        }

        $timeout = $request->selfTest ? $this->quoteTimeout() : $this->budgetedTimeout();

        if ($timeout === null) {
            return null;
        }

        $startedAtMs = now()->getTimestampMs();

        try {
            $response = $this->client->valuation(OrderPayload::forQuote($service, $request, $this->settings), $timeout);
        } catch (ApaczkaException $exception) {
            $unknown = $exception->outcomeUnknown();
            self::logFallback($service, $unknown ? 'unknown_outcome' : 'refused', ['status' => $exception->getCode()]);

            if ($unknown && !$request->selfTest) {
                $this->openBreaker();
            }

            return null;
        } finally {
            if (!$request->selfTest) {
                $this->spentMs += max(0, now()->getTimestampMs() - $startedAtMs);
            }
        }

        $gross = self::grossPrice($response, $service->serviceId);

        if ($gross === null) {
            self::logFallback($service, 'no_price');

            return null;
        }

        $main = $this->currency->convert($gross);

        if ($main === null) {
            self::logFallback($service, 'conversion_failed');

            return null;
        }

        $markup = ApaczkaShippingRow::query()->where('shipping_id', $request->shippingId)->first();

        return new ShippingPriceQuote(
            Markup::apply($main, (string) ($markup->markup_percent ?? '0'), (int) ($markup->markup_fixed ?? 0)),
            $this->currency->mainCurrencyCode(),
            CarbonImmutable::now(),
        );
    }

    /**
     * Whole seconds for the next call: min(timeouts.quote, remaining budget), or null while the
     * breaker is open or less than one second of the budget is left. Never 0: Guzzle reads a
     * 0 timeout as "wait forever".
     */
    private function budgetedTimeout(): ?int
    {
        if ($this->breakerIsOpen()) {
            return null;
        }

        $remainingMs = (int) config('apaczka.quote.request_budget_ms', 4000) - $this->spentMs;

        if ($remainingMs < 1000) {
            return null;
        }

        return min($this->quoteTimeout(), intdiv($remainingMs, 1000));
    }

    private function quoteTimeout(): int
    {
        return max(1, (int) config('apaczka.timeouts.quote', 3));
    }

    private function breakerIsOpen(): bool
    {
        $until = Cache::get(self::BREAKER_KEY);

        // Redis returns numeric values as strings.
        return is_numeric($until) && (int) $until > now()->getTimestamp();
    }

    private function openBreaker(): void
    {
        $seconds = (int) config('apaczka.quote.breaker_seconds', 120);

        if ($seconds <= 0) {
            return;
        }

        Cache::put(self::BREAKER_KEY, now()->addSeconds($seconds)->getTimestamp(), $seconds);
        Log::warning('Apaczka did not answer a price quote; live prices are paused and zone rates apply.', ['seconds' => $seconds]);
    }

    /**
     * @param  array<string, int|string>  $context  never Apaczka's message or request data
     */
    private static function logFallback(ApaczkaServiceData $service, string $reason, array $context = []): void
    {
        Log::info('Apaczka price quote fell back to the zone rate.', ['service_id' => $service->serviceId, 'reason' => $reason, ...$context]);
    }

    /**
     * The gross price in grosze from order_valuation's price_table, keyed by service id.
     *
     * @param  array<string, mixed>  $response
     */
    private static function grossPrice(array $response, string $serviceId): ?int
    {
        $table = $response['price_table'] ?? null;
        $entry = is_array($table) ? ($table[$serviceId] ?? null) : null;
        $gross = is_array($entry) ? ($entry['price_gross'] ?? null) : null;

        if (is_string($gross) && ctype_digit($gross)) {
            return (int) $gross;
        }

        return is_int($gross) && $gross >= 0 ? $gross : null;
    }
}
