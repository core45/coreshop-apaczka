<?php

declare(strict_types=1);

namespace Core45\Apaczka\Points;

use App\Models\SystemSetting;
use Core45\Apaczka\Api\ApaczkaClient;
use Core45\Apaczka\Api\ApaczkaException;
use Core45\Apaczka\Models\ApaczkaPoint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Mirrors the whole-country points/{type}/ list into apaczka_points. A failed call changes
 * nothing. An empty list, or one under half the previous operating count, is upserted but
 * marks nothing stale; the result is stored under SETTING_KEY for the doctor.
 */
final readonly class PointsSynchronizer
{
    /** system_settings key read by the doctor check apaczka.points_shrunk. */
    public const string SETTING_KEY = 'apaczka.points_sync';

    private const int CHUNK_SIZE = 500;

    private const float SHRINK_RATIO = 0.5;

    public function __construct(private ApaczkaClient $client) {}

    /**
     * @return int how many points the list held
     *
     * @throws ApaczkaException
     */
    public function sync(string $pointsType): int
    {
        $response = $this->client->call("points/{$pointsType}", ['country_code' => 'PL'], (int) config('apaczka.timeouts.points', 120));
        $rows = $this->rows($pointsType, $response['points'] ?? []);

        $count = count($rows);
        $previousCount = ApaczkaPoint::query()->where('points_type', $pointsType)->where('operating', true)->count();
        $shrunk = $count === 0 || ($previousCount > 0 && $count < $previousCount * self::SHRINK_RATIO);
        $now = now();

        DB::transaction(function () use ($pointsType, $rows, $shrunk, $now): void {
            if (!$shrunk) {
                ApaczkaPoint::query()
                    ->where('points_type', $pointsType)
                    ->where('operating', true)
                    ->update(['operating' => false, 'missing_since' => $now]);
            }

            foreach (array_chunk($rows, self::CHUNK_SIZE) as $chunk) {
                ApaczkaPoint::query()->upsert(
                    array_map(static fn (array $row): array => [...$row, 'operating' => true, 'missing_since' => null, 'synced_at' => $now, 'created_at' => $now, 'updated_at' => $now], $chunk),
                    ['points_type', 'code'],
                    ['supplier', 'name', 'street', 'postcode', 'city', 'country_code', 'cod', 'operating', 'missing_since', 'synced_at', 'updated_at'],
                );
            }
        });

        if ($shrunk) {
            Log::warning('Apaczka points list is empty or far smaller than before; nothing marked stale.', [
                'points_type' => $pointsType,
                'count' => $count,
                'previous_count' => $previousCount,
            ]);
        }

        $this->record($pointsType, $count, $previousCount, $shrunk);

        return $count;
    }

    /**
     * @return list<array{points_type: string, code: string, supplier: string, name: string, street: string, postcode: string, city: string, country_code: string, cod: bool}>
     */
    private function rows(string $pointsType, mixed $points): array
    {
        $rows = [];

        foreach (is_array($points) ? $points : [] as $point) {
            $code = is_array($point) ? ($point['foreign_address_id'] ?? $point['id'] ?? null) : null;

            if (!is_scalar($code) || trim((string) $code) === '') {
                continue;
            }

            $address = is_array($point['address'] ?? null) ? $point['address'] : [];
            $street = $this->text($address['line1'] ?? null, 255) ?: trim($this->text($address['street'] ?? null, 200).' '.$this->text($address['house_number'] ?? null, 20));
            $country = strtoupper($this->text($address['country_code'] ?? null, 2));

            // Keyed by code: a repeated code in one list would break the upsert.
            $rows[mb_substr(trim((string) $code), 0, 64)] = [
                'points_type' => $pointsType,
                'code' => mb_substr(trim((string) $code), 0, 64),
                'supplier' => $this->text($point['type'] ?? null, 50) ?: $pointsType,
                'name' => $this->text($point['name'] ?? null, 255),
                'street' => $street,
                'postcode' => $this->text($address['postal_code'] ?? null, 20),
                'city' => $this->text($address['city'] ?? null, 255),
                'country_code' => preg_match('/^[A-Z]{2}\z/', $country) === 1 ? $country : 'PL',
                'cod' => filter_var($point['option_cod'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ];
        }

        return array_values($rows);
    }

    private function text(mixed $value, int $limit): string
    {
        return is_scalar($value) ? mb_substr(trim((string) $value), 0, $limit) : '';
    }

    private function record(string $pointsType, int $count, int $previousCount, bool $shrunk): void
    {
        $entry = SystemSetting::query()->where('key', self::SETTING_KEY)->first();
        $stored = $entry instanceof SystemSetting ? json_decode((string) $entry->value, true) : null;
        $types = is_array($stored) && is_array($stored['types'] ?? null) ? $stored['types'] : [];
        $syncedAt = now()->toIso8601String();

        $types[$pointsType] = ['count' => $count, 'previous_count' => $previousCount, 'synced_at' => $syncedAt, 'shrunk' => $shrunk];

        SystemSetting::query()->updateOrCreate(
            ['key' => self::SETTING_KEY],
            [
                'name' => 'Apaczka last points sync',
                'value' => json_encode(['count' => $count, 'previous_count' => $previousCount, 'synced_at' => $syncedAt, 'points_type' => $pointsType, 'shrunk' => $shrunk, 'types' => $types], JSON_THROW_ON_ERROR),
                'description' => 'Written by apaczka:sync-points (core45/coreshop-apaczka); read by the doctor.',
            ],
        );

        // SystemSettingsDBServiceProvider caches every row under this key.
        Cache::forget('system-settings');
    }
}
