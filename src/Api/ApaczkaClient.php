<?php

declare(strict_types=1);

namespace Core45\Apaczka\Api;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use stdClass;

/**
 * Signed client for the Apaczka API v2. The request JSON is encoded once; that exact string is
 * both signed and sent.
 */
final class ApaczkaClient
{
    public static function isConfigured(): bool
    {
        return filled(config('apaczka.app_id')) && filled(config('apaczka.app_secret'));
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     *
     * @throws ApaczkaException
     */
    public function call(string $route, array $request = [], ?int $timeoutSeconds = null): array
    {
        if (!self::isConfigured()) {
            throw ApaczkaException::notConfigured();
        }

        $route = rtrim($route, '/').'/';
        $json = json_encode($request === [] ? new stdClass : $request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $expires = now()->addSeconds((int) config('apaczka.expires_seconds', 300))->getTimestamp();
        $appId = (string) config('apaczka.app_id');

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout($timeoutSeconds ?? (int) config('apaczka.timeouts.default', 15))
                ->post($this->baseUrl().$route, [
                    'app_id' => $appId,
                    'request' => $json,
                    'expires' => $expires,
                    'signature' => ApaczkaSigner::sign($appId, $route, $json, $expires, (string) config('apaczka.app_secret')),
                ]);
        } catch (ConnectionException) {
            throw ApaczkaException::unreachable();
        }

        $body = $response->json();

        if ($response->status() >= 500 || !is_array($body) || !isset($body['status'])) {
            throw ApaczkaException::unknownOutcome($response->status());
        }

        $status = (int) $body['status'];

        // Apaczka answers HTTP 200 with its own status in the body: a server error there may come
        // after the request was executed, so it is no refusal.
        if ($status >= 500) {
            throw ApaczkaException::unknownOutcome($status);
        }

        if ($status !== 200) {
            $message = is_string($body['message'] ?? null) && $body['message'] !== '' ? $body['message'] : 'Apaczka refused the request.';

            throw ApaczkaException::refused(str_replace((string) config('apaczka.app_secret'), '***', $message), $status);
        }

        $payload = $body['response'] ?? [];

        return is_array($payload) ? $payload : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function serviceStructure(): array
    {
        return $this->call('service_structure');
    }

    /**
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    public function valuation(array $order, int $timeout): array
    {
        return $this->call('order_valuation', ['order' => $order], $timeout);
    }

    /**
     * Not idempotent: never retry blindly.
     *
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    public function orderSend(array $order): array
    {
        return $this->call('order_send', ['order' => $order]);
    }

    /**
     * @return array<string, mixed>
     */
    public function order(string $id): array
    {
        return $this->call("order/{$id}");
    }

    /**
     * @return array<string, mixed>
     */
    public function cancelOrder(string $id): array
    {
        return $this->call("cancel_order/{$id}");
    }

    /**
     * The label PDF bytes.
     */
    public function waybill(string $id): string
    {
        return $this->decodePdf($this->call("waybill/{$id}"), 'waybill');
    }

    /**
     * The handover protocol PDF bytes. Apaczka order ids are numbers, and turn_in/ takes them as
     * JSON integers ({"order_ids":[123,456]}).
     *
     * @param  list<string>  $orderIds
     *
     * @throws ApaczkaException when an id is not a number (nothing is sent)
     */
    public function turnIn(array $orderIds): string
    {
        $ids = [];

        foreach ($orderIds as $orderId) {
            if (!ctype_digit($orderId)) {
                throw ApaczkaException::refused((string) __('apaczka::shipments.errors.invalid_order_id'), 0);
            }

            $ids[] = (int) $orderId;
        }

        return $this->decodePdf($this->call('turn_in', ['order_ids' => $ids]), 'turn_in');
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function pickupHours(array $query): array
    {
        return $this->call('pickup_hours', $query);
    }

    /**
     * @return array<string, mixed>
     */
    public function tracking(string $waybill): array
    {
        return $this->call("tracking/{$waybill}");
    }

    /**
     * Whole-country pickup point list of one carrier type.
     *
     * @return array<string, mixed>
     */
    public function points(string $type): array
    {
        return $this->call("points/{$type}", [], (int) config('apaczka.timeouts.points', 120));
    }

    /**
     * Account details; used by the doctor to prove the credentials work.
     *
     * @return array<string, mixed>
     */
    public function me(): array
    {
        return $this->call('me');
    }

    private function baseUrl(): string
    {
        return (string) config(config('apaczka.sandbox') ? 'apaczka.base_urls.sandbox' : 'apaczka.base_urls.production');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function decodePdf(array $payload, string $key): string
    {
        $bytes = base64_decode((string) ($payload[$key] ?? ''), true);

        if ($bytes === false || $bytes === '') {
            throw ApaczkaException::refused('Apaczka returned no PDF.', 0);
        }

        return $bytes;
    }
}
