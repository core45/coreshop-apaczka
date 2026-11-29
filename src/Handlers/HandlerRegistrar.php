<?php

declare(strict_types=1);

namespace Core45\Apaczka\Handlers;

use Core45\Apaczka\Models\ApaczkaService;
use Core45\Apaczka\Services\ApaczkaServiceData;
use Core45\Shipping\ShippingHandlerRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Registers one handler per active service. Runs on every boot, so it must never throw: a
 * missing table (before migrate) or an unreachable database registers nothing.
 */
final class HandlerRegistrar
{
    public const string CACHE_KEY = 'apaczka.services.registry';

    /** Mirrors the registry's own key pattern (shippings.handler is string(50)). */
    private const string KEY_PATTERN = '/^[a-z][a-z0-9_]{0,49}\z/';

    /**
     * @return int how many handlers were registered
     */
    public function register(ShippingHandlerRegistry $registry): int
    {
        try {
            /** @var list<array<string, mixed>> $rows */
            $rows = Cache::remember(self::CACHE_KEY, 3600, static fn (): array => ApaczkaService::query()
                ->where('active', true)
                ->orderBy('service_id')
                ->get()
                ->map(static fn (ApaczkaService $service): array => ApaczkaServiceData::fromModel($service)->toArray())
                ->all());
        } catch (Throwable) {
            return 0;
        }

        $registered = 0;

        foreach ($rows as $row) {
            $handler = new ApaczkaServiceHandler(ApaczkaServiceData::fromArray($row));

            if (preg_match(self::KEY_PATTERN, $handler->key()) !== 1) {
                Log::warning('Apaczka service key is not a valid handler key; skipped.', ['key' => $handler->key()]);

                continue;
            }

            if ($registry->has($handler->key())) {
                Log::warning('Apaczka handler key is already taken; skipped.', ['key' => $handler->key()]);

                continue;
            }

            $registry->extend($handler);
            $registered++;
        }

        return $registered;
    }
}
