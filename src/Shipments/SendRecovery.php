<?php

declare(strict_types=1);

namespace Core45\Apaczka\Shipments;

use Carbon\CarbonImmutable;
use Core45\Apaczka\Api\ApaczkaClient;
use Core45\Apaczka\Api\ApaczkaException;
use Core45\Apaczka\Handlers\ApaczkaServiceHandler;
use Core45\Shipping\Contracts\Capabilities\TracksShipments;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\ShipmentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The double-send safeguard of order_send/ (D6), which is not idempotent and has no lookup by
 * reference. Before the call the row records the attempt in meta['apaczka']; a refusal or an
 * answer removes it again. While it is there, no call is made for the row: the outcome is
 * unknown until the owner checks the Apaczka panel and either adopts the Apaczka order by its
 * id (adopt()) or confirms that none was created (confirmNotSent()), through
 * apaczka:resolve-send or the row actions (C9).
 */
final readonly class SendRecovery
{
    public const string META = 'apaczka';

    /** ISO 8601 time the last order_send/ call started. */
    public const string SEND_ATTEMPTED_AT = 'send_attempted_at';

    /** true once that call ended without a usable answer. */
    public const string OUTCOME_UNKNOWN = 'send_outcome_unknown';

    /** Apaczka's cancelled status, polling and push spellings. */
    private const array CANCELLED_STATUSES = ['CANCELLED', 'CANCELED'];

    public function __construct(
        private ApaczkaClient $client,
        private ShipmentService $shipments,
    ) {}

    public static function attemptedAt(Shipment $shipment): ?string
    {
        $value = self::state($shipment)[self::SEND_ATTEMPTED_AT] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Whether the row awaits the owner's decision: an outbound Apaczka row, still Created without
     * an external id, whose send attempt ended without an answer, or started so long ago
     * (ShipmentService::STUCK_AFTER_MINUTES) that it cannot still be running (the PHP process
     * died mid-call).
     */
    public static function hasUnknownOutcome(Shipment $shipment): bool
    {
        $attemptedAt = self::attemptedAt($shipment);

        if ($attemptedAt === null
            || $shipment->is_return
            || $shipment->status !== ShipmentStatus::Created
            || $shipment->external_id !== null
            || !str_starts_with($shipment->handler, ApaczkaServiceHandler::KEY_PREFIX)) {
            return false;
        }

        if ((self::state($shipment)[self::OUTCOME_UNKNOWN] ?? false) === true) {
            return true;
        }

        try {
            return CarbonImmutable::parse($attemptedAt)->lt(now()->subMinutes(ShipmentService::STUCK_AFTER_MINUTES));
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * Records the attempt, under the row lock, right before order_send/.
     *
     * @throws ApaczkaSendOutcomeUnknown when an earlier attempt is still unresolved
     */
    public static function claimAttempt(Shipment $shipment): void
    {
        self::changeState($shipment, static function (array $state) use ($shipment): array {
            if (isset($state[self::SEND_ATTEMPTED_AT])) {
                throw ApaczkaSendOutcomeUnknown::forShipment($shipment);
            }

            return [self::SEND_ATTEMPTED_AT => now()->toIso8601String()];
        });
    }

    /**
     * The attempt ended without a usable answer: it stays, flagged for the owner.
     */
    public static function markOutcomeUnknown(Shipment $shipment): void
    {
        self::changeState($shipment, static fn (array $state): array => [...$state, self::OUTCOME_UNKNOWN => true]);
    }

    /**
     * Apaczka answered (an order or a refusal): nothing is unresolved any more.
     */
    public static function forgetAttempt(Shipment $shipment): void
    {
        self::changeState($shipment, static fn (): array => []);
    }

    /**
     * Makes Apaczka order $apaczkaOrderId the row's parcel, after the owner found it in the
     * Apaczka panel: it is read with order/{id}/ and must carry the row's reference (sent as
     * comment). shipping-core stores it like a successful create (ShipmentCreated fires).
     * Nothing is sent to Apaczka.
     *
     * @throws ShipmentOperationFailed when the row has no unknown outcome, or the order is not the row's
     */
    public function adopt(Shipment $shipment, string $apaczkaOrderId): Shipment
    {
        if (!ctype_digit($apaczkaOrderId)) {
            throw ShipmentOperationFailed::carrier(__('apaczka::shipments.errors.invalid_order_id'));
        }

        if (!self::hasUnknownOutcome($shipment)) {
            throw ShipmentOperationFailed::carrier(__('apaczka::shipments.errors.not_unknown'));
        }

        try {
            $response = $this->client->order($apaczkaOrderId);
        } catch (ApaczkaException $exception) {
            throw ShipmentOperationFailed::carrier($exception->getMessage(), transient: $exception->outcomeUnknown());
        }

        $order = is_array($response['order'] ?? null) ? $response['order'] : $response;
        $id = $order['id'] ?? null;

        if (!is_scalar($id) || (string) $id !== $apaczkaOrderId || !self::carriesReference($order, (string) $shipment->reference)) {
            throw ShipmentOperationFailed::carrier(__('apaczka::shipments.errors.reference_mismatch', ['id' => $apaczkaOrderId]));
        }

        if (in_array(strtoupper(is_string($order['status'] ?? null) ? $order['status'] : ''), self::CANCELLED_STATUSES, true)) {
            throw ShipmentOperationFailed::carrier(__('apaczka::shipments.errors.adopt_cancelled', ['id' => $apaczkaOrderId]));
        }

        $result = ApaczkaShipments::result($order);

        $updated = DB::transaction(function () use ($shipment, $result): Shipment {
            $locked = Shipment::query()->whereKey($shipment->getKey())->lockForUpdate()->firstOrFail();

            if (!self::hasUnknownOutcome($locked)) {
                throw ShipmentOperationFailed::carrier(__('apaczka::shipments.errors.not_unknown'));
            }

            return $this->shipments->recordLostCreate($locked, $result, [self::META]);
        });

        $shipment->setRawAttributes($updated->getAttributes(), true);
        $this->refreshTracking($shipment);

        return $shipment;
    }

    /**
     * The owner checked the Apaczka panel: no order exists for the row. The attempt is removed and
     * the row becomes Failed, which frees its line for Create or Retry.
     *
     * @throws ShipmentOperationFailed when the row has no unknown outcome
     */
    public function confirmNotSent(Shipment $shipment): Shipment
    {
        $updated = DB::transaction(function () use ($shipment): Shipment {
            $locked = Shipment::query()->whereKey($shipment->getKey())->lockForUpdate()->firstOrFail();

            if (!self::hasUnknownOutcome($locked)) {
                throw ShipmentOperationFailed::carrier(__('apaczka::shipments.errors.not_unknown'));
            }

            $meta = $locked->meta ?? [];
            unset($meta[self::META]);
            $locked->forceFill(['meta' => $meta])->save();

            return $this->shipments->markFailed($locked, (string) __('apaczka::shipments.errors.confirmed_not_sent'));
        });

        $shipment->setRawAttributes($updated->getAttributes(), true);

        return $shipment;
    }

    /**
     * Tracking catches up on the next poll when the handler cannot track (yet) or Apaczka fails now.
     */
    private function refreshTracking(Shipment $shipment): void
    {
        if (!$shipment->shippingHandler() instanceof TracksShipments) {
            return;
        }

        try {
            $this->shipments->refresh($shipment);
        } catch (ShipmentOperationFailed $exception) {
            Log::info('Apaczka tracking of an adopted order could not be refreshed now.', ['shipment' => $shipment->id, 'error' => $exception->getMessage()]);
        }
    }

    /**
     * @param  array<array-key, mixed>  $order
     */
    private static function carriesReference(array $order, string $reference): bool
    {
        if ($reference === '') {
            return false;
        }

        $comment = $order['comment'] ?? null;
        $externalId = $order['externalId'] ?? null;

        return (is_string($comment) && trim($comment) === $reference)
            || (is_string($externalId) && trim($externalId) === $reference);
    }

    /**
     * @return array<string, mixed>
     */
    private static function state(Shipment $shipment): array
    {
        $state = ($shipment->meta ?? [])[self::META] ?? null;

        return is_array($state) ? $state : [];
    }

    /**
     * Rewrites meta['apaczka'] of the row re-read under its lock (an empty state removes the
     * key) and copies the stored row back into $shipment.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $change
     */
    private static function changeState(Shipment $shipment, callable $change): void
    {
        $updated = DB::transaction(static function () use ($shipment, $change): Shipment {
            $locked = Shipment::query()->whereKey($shipment->getKey())->lockForUpdate()->firstOrFail();
            $meta = $locked->meta ?? [];
            $state = $change(self::state($locked));

            if ($state === []) {
                unset($meta[self::META]);
            } else {
                $meta[self::META] = $state;
            }

            $locked->forceFill(['meta' => $meta])->save();

            return $locked;
        });

        $shipment->setRawAttributes($updated->getAttributes(), true);
    }
}
