<?php

declare(strict_types=1);

namespace Core45\Apaczka\Shipments;

use Core45\Shipping\Contracts\ProvidesOperatorMessage;
use Core45\Shipping\Models\Shipment;
use RuntimeException;
use Throwable;

/**
 * order_send/ may have created an Apaczka order for this row: the call ended without a usable
 * answer, or an earlier call did. Deliberately not a ShipmentOperationFailed, which would mark
 * the row Failed and free its line for a second order: shipping-core keeps the row Created and
 * active instead (D6), stores this message as the row's error (ProvidesOperatorMessage), and
 * nothing resends until the owner resolves it (SendRecovery, apaczka:resolve-send).
 */
final class ApaczkaSendOutcomeUnknown extends RuntimeException implements ProvidesOperatorMessage
{
    public static function forShipment(Shipment $shipment, ?Throwable $previous = null): self
    {
        return new self((string) __('apaczka::shipments.errors.outcome_unknown', ['shipment' => $shipment->id]), 0, $previous);
    }

    public function operatorMessage(): string
    {
        return $this->getMessage();
    }
}
