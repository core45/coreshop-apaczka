<?php

declare(strict_types=1);

namespace Core45\Apaczka\Shipments;

use Core45\Shipping\Contracts\ProvidesOperatorMessage;
use Core45\Shipping\Models\Shipment;
use RuntimeException;
use Throwable;

/**
 * This order_send/ attempt no longer owns the row: the row got its parcel meanwhile, or the
 * owner confirmed the attempt as not sent and a newer one claimed it. Nothing of this attempt is
 * written. Deliberately not a ShipmentOperationFailed, which would mark the row Failed although
 * it belongs to the newer attempt; shipping-core leaves a row that has its parcel as it is.
 */
final class ApaczkaSendSuperseded extends RuntimeException implements ProvidesOperatorMessage
{
    public static function forShipment(Shipment $shipment, ?Throwable $previous = null): self
    {
        return new self((string) __('apaczka::shipments.errors.send_superseded', ['shipment' => $shipment->id]), 0, $previous);
    }

    public function operatorMessage(): string
    {
        return $this->getMessage();
    }
}
