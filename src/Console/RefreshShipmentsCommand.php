<?php

declare(strict_types=1);

namespace Core45\Apaczka\Console;

use Core45\Apaczka\Api\ApaczkaClient;
use Core45\Apaczka\Handlers\ApaczkaServiceHandler;
use Core45\Shipping\Contracts\ShippingHandler;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\ShipmentService;
use Core45\Shipping\ShippingHandlerRegistry;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Re-reads every unfinished Apaczka shipment (sent, so it has an Apaczka order id) of a
 * registered Apaczka handler and applies what changed: the safety net for lost or undelivered
 * pushes. ApaczkaServiceHandler::track() picks tracking/{waybill}/ or order/{id}/.
 *
 * A shipment with no news (its creation or an event) for apaczka.refresh.max_age_days is
 * skipped and counted, so a parcel stuck in an exception state is not polled forever. One row
 * failing, for any reason, never stops the others.
 */
final class RefreshShipmentsCommand extends Command
{
    public const string NAME = 'apaczka:refresh-shipments';

    private const int CHUNK = 100;

    protected $signature = self::NAME;

    protected $description = 'Refresh the status of unfinished Apaczka shipments';

    public function handle(ShipmentService $shipments, ShippingHandlerRegistry $registry): int
    {
        if (!ApaczkaClient::isConfigured()) {
            $this->warn('Apaczka is not configured (APACZKA_APP_ID, APACZKA_APP_SECRET); nothing to refresh.');

            return self::SUCCESS;
        }

        $handlers = array_values(array_map(
            static fn (ShippingHandler $handler): string => $handler->key(),
            array_filter($registry->all(), static fn (ShippingHandler $handler): bool => $handler instanceof ApaczkaServiceHandler),
        ));
        $final = array_values(array_map(
            static fn (ShipmentStatus $status): string => $status->value,
            array_filter(ShipmentStatus::cases(), static fn (ShipmentStatus $status): bool => $status->isFinal()),
        ));
        $days = max(1, (int) config('apaczka.refresh.max_age_days', 45));
        $cutoff = now()->subDays($days);
        $unfinished = static fn (): Builder => Shipment::query()
            ->whereIn('handler', $handlers)
            ->where('is_return', false)
            ->whereNotNull('external_id')
            ->whereNotIn('status', $final);
        $recent = static function (Builder $query) use ($cutoff): void {
            $query->where('created_at', '>=', $cutoff)
                ->orWhereHas('events', static fn (Builder $events): Builder => $events->where('occurred_at', '>=', $cutoff));
        };
        $skipped = $unfinished()->whereNot($recent)->count();
        $refreshed = 0;
        $failed = 0;

        $unfinished()
            ->where($recent)
            ->chunkById(self::CHUNK, function (Collection $chunk) use ($shipments, &$refreshed, &$failed): void {
                foreach ($chunk as $shipment) {
                    try {
                        $shipments->refresh($shipment);
                        $refreshed++;
                    } catch (ShipmentOperationFailed $exception) {
                        $failed++;
                        $this->warn("Shipment {$shipment->id}: ".mb_substr($exception->getMessage(), 0, 300));
                    } catch (Throwable $exception) {
                        $failed++;
                        $this->warn("Shipment {$shipment->id}: ".$exception::class);
                        Log::warning('apaczka: shipment refresh failed', ['shipment_id' => $shipment->id, 'exception' => $exception::class]);
                    }
                }
            });

        $this->info("Refreshed {$refreshed} Apaczka shipment(s), {$failed} failed, {$skipped} skipped (no news for {$days} days).");

        return self::SUCCESS;
    }
}
