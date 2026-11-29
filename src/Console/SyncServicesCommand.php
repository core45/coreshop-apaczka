<?php

declare(strict_types=1);

namespace Core45\Apaczka\Console;

use Core45\Apaczka\Api\ApaczkaException;
use Core45\Apaczka\Services\ServiceSynchronizer;
use Illuminate\Console\Command;

final class SyncServicesCommand extends Command
{
    public const string NAME = 'apaczka:sync-services';

    protected $signature = self::NAME;

    protected $description = 'Sync the account services from Apaczka';

    public function handle(ServiceSynchronizer $synchronizer): int
    {
        try {
            $result = $synchronizer->sync();
        } catch (ApaczkaException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Apaczka services: %d created, %d updated, %d deactivated, %d Allegro-only skipped.',
            $result['created'],
            $result['updated'],
            $result['deactivated'],
            $result['skipped_allegro'],
        ));

        return self::SUCCESS;
    }
}
