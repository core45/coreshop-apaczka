<?php

declare(strict_types=1);

namespace Core45\Apaczka\Console;

use App\Services\Checkout\ShippingRateResolver;
use Core45\Apaczka\Handlers\ApaczkaServiceHandler;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Clears the Apaczka handler of the chosen shippings rows (all of them without --shipping-id)
 * and deletes their markup rows. The rows become ordinary zone-priced methods again. Tables,
 * services, points and shipments stay. Idempotent.
 */
final class UninstallCommand extends Command
{
    public const string NAME = 'apaczka:uninstall';

    protected $signature = self::NAME.'
        {--shipping-id=* : Unbind only this shippings row (repeatable)}
        {--dry-run : Show what would change and change nothing}';

    protected $description = 'Unbind Apaczka shipping rows (tables and shipments are kept)';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if (!Schema::hasColumn('shippings', 'handler')) {
            $this->line('[already done] shippings.handler does not exist, so no row is bound.');

            return self::SUCCESS;
        }

        $bound = $this->boundIds();
        $requested = array_values(array_unique(array_map(intval(...), (array) $this->option('shipping-id'))));

        if ($requested !== []) {
            $foreign = array_values(array_diff($requested, $bound));

            if ($foreign !== []) {
                $this->error('shippings row(s) '.implode(', ', $foreign).' are not bound to an Apaczka handler. Nothing was changed.');

                return self::FAILURE;
            }

            $bound = $requested;
        }

        if ($bound === []) {
            $this->line('[already done] No shippings row uses an Apaczka handler.');

            return self::SUCCESS;
        }

        $ids = implode(', ', $bound);

        if ($dryRun) {
            $this->comment('Dry run: nothing will be changed.');
            $this->line("[would] Clear the handler of shippings row(s) {$ids} and delete their markup rows.");

            return self::SUCCESS;
        }

        DB::transaction(static function () use ($bound): void {
            DB::table('shippings')->whereIn('id', $bound)->update(['handler' => null, 'updated_at' => now()]);
            DB::table('apaczka_shipping_rows')->whereIn('shipping_id', $bound)->delete();
        });

        if (class_exists(ShippingRateResolver::class)) {
            app(ShippingRateResolver::class)->forgetCache();
        }

        foreach (DB::table('shippings')->whereIn('id', $bound)->where('active', true)->orderBy('id')->pluck('id') as $activeId) {
            $this->warn("shippings row {$activeId} stays active as an ordinary zone-priced method: deactivate it in the admin panel if it should not be offered.");
        }

        $this->info("[done] Cleared the handler of shippings row(s) {$ids} and deleted their markup rows.");
        $this->line('Kept: all Apaczka tables and shipments. The rows are ordinary zone-priced methods again; deactivate them in the admin panel if they should not be offered.');

        return self::SUCCESS;
    }

    /**
     * @return list<int>
     */
    private function boundIds(): array
    {
        // Filtered in PHP: a SQL LIKE would read the underscore of the prefix as a wildcard.
        return array_values(DB::table('shippings')
            ->where('handler', 'like', 'apaczka%')
            ->orderBy('id')
            ->get(['id', 'handler'])
            ->filter(static fn (object $row): bool => str_starts_with((string) $row->handler, ApaczkaServiceHandler::KEY_PREFIX))
            ->map(static fn (object $row): int => (int) $row->id)
            ->all());
    }
}
