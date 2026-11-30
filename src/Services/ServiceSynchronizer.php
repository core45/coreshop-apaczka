<?php

declare(strict_types=1);

namespace Core45\Apaczka\Services;

use Core45\Apaczka\Api\ApaczkaClient;
use Core45\Apaczka\Api\ApaczkaException;
use Core45\Apaczka\Handlers\HandlerRegistrar;
use Core45\Apaczka\Models\ApaczkaService;
use Core45\Apaczka\Support\Scalar;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Mirrors the account's service_structure/ into apaczka_services. Allegro-only services are
 * skipped; a stored service the account no longer lists is deactivated (never deleted, so a
 * bound shipping row can still be named by the doctor).
 */
final readonly class ServiceSynchronizer
{
    /** Option names that mark a service as able to collect cash on delivery. */
    private const array COD_OPTION_KEYS = ['cod', 'cash_on_delivery'];

    public function __construct(private ApaczkaClient $client) {}

    /**
     * @return array{created: int, updated: int, deactivated: int, skipped_allegro: int}
     *
     * @throws ApaczkaException
     */
    public function sync(): array
    {
        $services = $this->client->serviceStructure()['services'] ?? null;

        if (!is_array($services)) {
            throw new ApaczkaException('Apaczka returned a service list in an unexpected shape; nothing was changed.');
        }

        if ($services === []) {
            throw new ApaczkaException('Apaczka returned no services; nothing was changed.');
        }

        $result = ['created' => 0, 'updated' => 0, 'deactivated' => 0, 'skipped_allegro' => 0];
        $seen = [];

        DB::transaction(function () use ($services, &$result, &$seen): void {
            foreach ($services as $entry) {
                // The docs show both service_id and id for a service item: prefer service_id.
                $rawId = is_array($entry) ? ($entry['service_id'] ?? $entry['id'] ?? null) : null;

                if (!is_array($entry) || !is_scalar($rawId) || (string) $rawId === '') {
                    continue;
                }

                $serviceId = (string) $rawId;
                $name = is_scalar($entry['name'] ?? null) ? (string) $entry['name'] : $serviceId;

                if (preg_match('/allegro/i', $serviceId.' '.$name) === 1) {
                    $result['skipped_allegro']++;

                    continue;
                }

                $seen[] = $serviceId;
                $service = ApaczkaService::query()->firstOrNew(['service_id' => $serviceId]);
                $service->exists ? $result['updated']++ : $result['created']++;

                $service->fill([
                    'name' => $name,
                    'supplier' => is_scalar($entry['supplier'] ?? null) ? mb_substr((string) $entry['supplier'], 0, 50) : '',
                    'domestic' => (bool) ($entry['domestic'] ?? false),
                    'pickup_courier' => (bool) ($entry['pickup_courier'] ?? false),
                    'door_to_door' => (bool) ($entry['door_to_door'] ?? false),
                    'door_to_point' => (bool) ($entry['door_to_point'] ?? false),
                    'point_to_point' => (bool) ($entry['point_to_point'] ?? false),
                    'point_to_door' => (bool) ($entry['point_to_door'] ?? false),
                    'cod_capable' => self::detectsCashOnDelivery($entry['options'] ?? null),
                    'active' => true,
                    'points_type' => $this->pointsType($entry['points_type'] ?? null),
                    'flags' => array_diff_key($entry, array_flip(['service_id', 'id', 'name', 'supplier'])),
                    'synced_at' => now(),
                ])->save();
            }

            $result['deactivated'] = ApaczkaService::query()
                ->where('active', true)
                ->whereNotIn('service_id', $seen)
                ->update(['active' => false]);
        });

        Cache::forget(HandlerRegistrar::CACHE_KEY);

        return $result;
    }

    /**
     * Whether a service_structure/ options entry (a list of option names, or a map keyed by
     * them) names a cash on delivery option.
     */
    private static function detectsCashOnDelivery(mixed $options): bool
    {
        if (!is_array($options)) {
            return false;
        }

        $names = array_map(
            static fn (mixed $name): string => strtolower(Scalar::text($name)),
            array_is_list($options) ? $options : array_keys($options),
        );

        return array_intersect(self::COD_OPTION_KEYS, $names) !== [];
    }

    private function pointsType(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = $value[0] ?? null;
        }

        return is_scalar($value) && (string) $value !== '' ? mb_substr((string) $value, 0, 50) : null;
    }
}
