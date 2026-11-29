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
use Illuminate\Database\Eloquent\Collection;

/**
 * Re-reads every unfinished Apaczka shipment (sent, so it has an Apaczka order id) of a
 * registered Apaczka handler and applies what changed: the safety net for lost or undelivered
 * pushes. ApaczkaServiceHandler::track() picks tracking/{waybill}/ or order/{id}/.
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
        $refreshed = 0;
        $failed = 0;

        Shipment::query()
            ->whereIn('handler', $handlers)
            ->where('is_return', false)
            ->whereNotNull('external_id')
            ->whereNotIn('status', $final)
            ->chunkById(self::CHUNK, function (Collection $chunk) use ($shipments, &$refreshed, &$failed): void {
                foreach ($chunk as $shipment) {
                    try {
                        $shipments->refresh($shipment);
                        $refreshed++;
                    } catch (ShipmentOperationFailed $exception) {
                        $failed++;
                        $this->warn("Shipment {$shipment->id}: ".mb_substr($exception->getMessage(), 0, 300));
                    }
                }
            });

        $this->info("Refreshed {$refreshed} Apaczka shipment(s), {$failed} failed.");

        return self::SUCCESS;
    }
}
