<?php

declare(strict_types=1);

namespace Core45\Apaczka\Console;

use Core45\Apaczka\Api\ApaczkaException;
use Core45\Apaczka\Handlers\ApaczkaServiceHandler;
use Core45\Apaczka\Models\ApaczkaService;
use Core45\Apaczka\Points\PointsSynchronizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class SyncPointsCommand extends Command
{
    public const string NAME = 'apaczka:sync-points';

    protected $signature = self::NAME.' {--type=* : Points type to sync (default: the types of active services bound to shipping rows)}';

    protected $description = 'Sync the Apaczka pickup points of the bound services';

    public function handle(PointsSynchronizer $synchronizer): int
    {
        $types = array_values(array_unique(array_filter(
            array_map(strval(...), (array) $this->option('type')),
            static fn (string $type): bool => $type !== '',
        )));

        if ($types === []) {
            $types = $this->boundPointsTypes();
        }

        if ($types === []) {
            $this->info('No bound Apaczka service needs pickup points.');

            return self::SUCCESS;
        }

        $failed = false;

        foreach ($types as $type) {
            try {
                $count = $synchronizer->sync($type);
                $this->info(sprintf('Apaczka points %s: %s listed.', $type, number_format($count, 0, ',', ' ')));
            } catch (ApaczkaException $exception) {
                $failed = true;
                $this->error("Apaczka points {$type}: {$exception->getMessage()} Stored points kept.");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function boundPointsTypes(): array
    {
        $bound = DB::table('shippings')->whereNotNull('handler')->pluck('handler')->all();

        $types = ApaczkaService::query()
            ->where('active', true)
            ->whereNotNull('points_type')
            ->where('points_type', '!=', '')
            ->get()
            ->filter(static fn (ApaczkaService $service): bool => in_array(ApaczkaServiceHandler::KEY_PREFIX.strtolower($service->service_id), $bound, true))
            ->map(static fn (ApaczkaService $service): string => (string) $service->points_type)
            ->unique()
            ->all();

        return array_values($types);
    }
}
