<?php

declare(strict_types=1);

namespace Core45\Apaczka\Console;

use Core45\Apaczka\Handlers\ApaczkaServiceHandler;
use Core45\Apaczka\Shipments\SendRecovery;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Resolves an Apaczka shipment whose order_send/ ended without an answer (D6), after the owner
 * checked the Apaczka panel: --order-id adopts the Apaczka order found there, --not-sent frees
 * the line because none exists. A shipment that recorded the order of its own answered send
 * adopts that order with no option.
 */
final class ResolveSendCommand extends Command
{
    public const string NAME = 'apaczka:resolve-send';

    protected $signature = self::NAME.'
        {shipment : The id of the shipments row}
        {--order-id= : The id of the Apaczka order found in the Apaczka panel (not needed when the shipment recorded it)}
        {--not-sent : Apaczka has no order for this shipment}';

    protected $description = 'Resolve an Apaczka shipment whose send ended without an answer';

    public function handle(SendRecovery $recovery): int
    {
        $orderId = $this->option('order-id');
        $orderId = is_string($orderId) ? trim($orderId) : '';
        $notSent = (bool) $this->option('not-sent');

        if ($orderId !== '' && $notSent) {
            $this->error((string) __('apaczka::shipments.resolve.one_option'));

            return self::FAILURE;
        }

        $id = filter_var($this->argument('shipment'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $shipment = is_int($id) ? Shipment::query()->find($id) : null;

        if (!$shipment instanceof Shipment || $shipment->is_return || !str_starts_with($shipment->handler, ApaczkaServiceHandler::KEY_PREFIX)) {
            $this->error((string) __('apaczka::shipments.resolve.not_found'));

            return self::FAILURE;
        }

        if (!$notSent && $orderId === '' && SendRecovery::knownOrderId($shipment) === null) {
            $this->error((string) __('apaczka::shipments.resolve.missing_option'));

            return self::FAILURE;
        }

        try {
            $notSent ? $recovery->confirmNotSent($shipment) : $recovery->adopt($shipment, $orderId !== '' ? $orderId : null);
        } catch (ShipmentOperationFailed $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable $exception) {
            Log::error('apaczka:resolve-send failed.', ['shipment' => $shipment->id, 'exception' => $exception::class, 'message' => mb_substr($exception->getMessage(), 0, 500)]);
            $this->error((string) __('apaczka::shipments.resolve.unexpected'));

            return self::FAILURE;
        }

        // adopt() stores the order on $shipment, also the recorded one taken without --order-id.
        $this->info((string) __($notSent ? 'apaczka::shipments.resolve.not_sent' : 'apaczka::shipments.resolve.adopted', ['shipment' => $shipment->id, 'order' => (string) $shipment->external_id]));

        return self::SUCCESS;
    }
}
