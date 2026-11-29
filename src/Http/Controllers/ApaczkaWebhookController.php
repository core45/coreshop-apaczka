<?php

declare(strict_types=1);

namespace Core45\Apaczka\Http\Controllers;

use Core45\Apaczka\Api\ApaczkaSigner;
use Core45\Apaczka\Handlers\ApaczkaServiceHandler;
use Core45\Apaczka\Support\RawJsonField;
use Core45\Apaczka\Support\WebhookSecret;
use Core45\Apaczka\Tracking\ApaczkaStatusMap;
use Core45\Apaczka\Tracking\WarsawTime;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\Data\TrackingEvent;
use Core45\Shipping\Shipments\Data\TrackingResult;
use Core45\Shipping\Shipments\ShipmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Apaczka push tracking: POST /webhooks/apaczka/{secret}, the order's push_tracking_url.
 *
 * 1. The path token must equal WebhookSecret::path() (hash_equals), else 404; without a
 *    configured secret the webhook is off (404 for everyone).
 * 2. The signature is the HMAC-SHA256 of "{app_id}::{response}:" keyed with APACZKA_APP_SECRET,
 *    checked over the exact response text of the raw body (RawJsonField), never a re-encoded
 *    value. The official SDK signs json_encode() of the decoded response (unescaped unicode and
 *    slashes) instead; that form is accepted too until a captured push settles which one Apaczka
 *    uses. A missing, wrong or unreadable signature answers 400 (as the API docs say) and
 *    changes nothing; a body over MAX_BODY_BYTES answers 413 before it is read.
 * 3. Only the verified text is decoded and applied: its orderNumber selects our Apaczka shipment
 *    by external id, and its statuses go through ShipmentService::applyTracking(), which records
 *    each event once, so Apaczka's redelivery is harmless.
 *
 * An unknown shipment, or any failure while applying, still answers 200 (and is logged): Apaczka
 * redelivers until it gets a 200, and the scheduled refresh picks the change up anyway.
 * Rate-limited by the route (throttle:apaczka-webhook).
 */
final class ApaczkaWebhookController
{
    private const int SDK_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS;

    /** Bytes; a status push is a few kilobytes, so anything larger is refused before it is scanned. */
    public const int MAX_BODY_BYTES = 65536;

    public function __invoke(Request $request, string $secret): JsonResponse
    {
        $expected = WebhookSecret::path();

        if ($expected === '' || !hash_equals($expected, $secret)) {
            abort(404);
        }

        if ((int) $request->headers->get('Content-Length', '0') > self::MAX_BODY_BYTES || strlen($request->getContent()) > self::MAX_BODY_BYTES) {
            return new JsonResponse(['status' => 'payload too large'], 413);
        }

        [$response, $signature] = self::signedParts($request);

        if ($response === null || $signature === null || !self::verified($response, $signature)) {
            return new JsonResponse(['status' => 'invalid signature'], 400);
        }

        try {
            $this->apply($response);
        } catch (Throwable $exception) {
            Log::warning('apaczka: push could not be applied', ['exception' => $exception::class, 'message' => mb_substr($exception->getMessage(), 0, 300)]);
        }

        return new JsonResponse(['status' => 'ok']);
    }

    /**
     * The raw response text and the signature, from a JSON body or a form body.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private static function signedParts(Request $request): array
    {
        $body = $request->getContent();

        if (str_starts_with(ltrim($body), '{')) {
            $response = RawJsonField::extract($body, 'response');
            $signature = RawJsonField::extract($body, 'signature');
            $signature = $signature === null ? null : json_decode($signature);

            return [$response, is_string($signature) ? $signature : null];
        }

        $response = $request->request->get('response');
        $signature = $request->request->get('signature');

        return [is_string($response) ? $response : null, is_string($signature) ? $signature : null];
    }

    private static function verified(string $response, string $signature): bool
    {
        $appId = (string) config('apaczka.app_id');
        $secret = (string) config('apaczka.app_secret');
        $signature = strtolower(trim($signature));

        if ($appId === '' || $secret === '' || $signature === '') {
            return false;
        }

        if (ApaczkaSigner::verifyPush($appId, $response, $signature, $secret)) {
            return true;
        }

        $decoded = json_decode($response, false);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return false;
        }

        $reencoded = json_encode($decoded, self::SDK_FLAGS);

        return is_string($reencoded) && $reencoded !== $response && ApaczkaSigner::verifyPush($appId, $reencoded, $signature, $secret);
    }

    private function apply(string $response): void
    {
        $data = json_decode($response, true);
        $data = is_array($data) ? $data : [];
        $orderNumber = self::scalar($data['orderNumber'] ?? null);
        $shipment = $orderNumber === null ? null : Shipment::query()
            ->where('external_id', $orderNumber)
            ->where('is_return', false)
            ->where('handler', 'like', 'apaczka%')
            ->latest('id')
            ->get()
            ->first(static fn (Shipment $candidate): bool => str_starts_with($candidate->handler, ApaczkaServiceHandler::KEY_PREFIX));

        if (!$shipment instanceof Shipment) {
            Log::info('apaczka: push for an unknown shipment ignored', ['order_number' => $orderNumber === null ? null : mb_substr($orderNumber, 0, 50)]);

            return;
        }

        $events = [];

        foreach (is_array($data['statuses'] ?? null) ? $data['statuses'] : [] as $entry) {
            $event = is_array($entry) ? self::event($entry) : null;

            if ($event instanceof TrackingEvent) {
                $events[] = $event;
            }
        }

        app(ShipmentService::class)->applyTracking($shipment, new TrackingResult($events, self::scalar($data['trackingNumber'] ?? null)), $orderNumber);
    }

    /**
     * @param  array<array-key, mixed>  $entry
     */
    private static function event(array $entry): ?TrackingEvent
    {
        $status = self::scalar($entry['status'] ?? null);
        $time = self::scalar($entry['updatedAt'] ?? null);

        if ($status === null || $time === null) {
            Log::info('apaczka: push status without a status or time skipped');

            return null;
        }

        try {
            $occurredAt = WarsawTime::parse($time);
        } catch (InvalidArgumentException) {
            Log::info('apaczka: push status with an unreadable time skipped', ['status' => mb_substr($status, 0, 100)]);

            return null;
        }

        return new TrackingEvent($status, $occurredAt, ApaczkaStatusMap::map($status), ['source' => 'push', ...$entry]);
    }

    private static function scalar(mixed $value): ?string
    {
        return is_scalar($value) && !is_bool($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }
}
