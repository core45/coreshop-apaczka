<?php

declare(strict_types=1);

namespace Core45\Apaczka\Console;

use App\Models\Shipping;
use App\Models\SystemSetting;
use App\Services\Checkout\ShippingRateResolver;
use Astrotomic\Translatable\Locales;
use Core45\Apaczka\Api\ApaczkaClient;
use Core45\Apaczka\Handlers\ApaczkaServiceHandler;
use Core45\Apaczka\Models\ApaczkaService;
use Core45\Apaczka\Models\ApaczkaShippingRow;
use Core45\Apaczka\Settings\ApaczkaSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Binds one shippings row to an Apaczka service handler (apaczka_{service_id}) or creates one.
 * Never guesses: the row (--shipping-id or --create) and the service (--service) are always
 * named by the owner. Runs apaczka:sync-services first when no service is stored. Idempotent.
 * It never reads or prints the credentials, only whether they are set. It does not run
 * migrations: INSTALL.md runs them as their own step.
 */
final class InstallCommand extends Command
{
    public const string NAME = 'apaczka:install';

    /** system_settings key: when this install first saw the structured address columns. */
    public const string STRUCTURED_COLUMNS_SEEN_KEY = 'apaczka.structured_columns_seen_at';

    private const array STRUCTURED_COLUMNS = ['shipping_street', 'shipping_postal_code', 'shipping_city'];

    protected $signature = self::NAME.'
        {--dry-run : List the services and shipping rows and change nothing}
        {--shipping-id= : Bind this existing shippings row}
        {--service= : The Apaczka service id to bind (see --dry-run)}
        {--create : Create a new inactive shippings row instead of binding an existing one}
        {--force : Bind a row that already uses another handler}';

    protected $description = 'Bind a shipping method to an Apaczka service';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $shippingId = $this->option('shipping-id');
        $create = (bool) $this->option('create');
        $serviceId = $this->option('service');

        if ($shippingId !== null && $create) {
            $this->error('Use either --shipping-id=N or --create, not both.');

            return self::INVALID;
        }

        if ($shippingId !== null && preg_match('/^[1-9][0-9]*\z/', (string) $shippingId) !== 1) {
            $this->error('--shipping-id must be a positive whole number.');

            return self::INVALID;
        }

        if ($dryRun) {
            $this->comment('Dry run: nothing will be changed.');
        }

        if (!$this->schemaIsReady()) {
            return self::FAILURE;
        }

        if (ApaczkaService::query()->doesntExist()) {
            if ($dryRun) {
                $this->warn('No Apaczka services are stored yet: run `php artisan apaczka:install` without --dry-run, or `apaczka:sync-services`, first.');
                $this->listShippingRows();

                return self::SUCCESS;
            }

            if (!$this->syncServices()) {
                return self::FAILURE;
            }
        }

        $this->listServices();
        $this->listShippingRows();
        $this->noteCredentials();

        $binding = $shippingId !== null || $create;

        if ($binding && !is_string($serviceId)) {
            $this->error('Pass --service=ID, the Apaczka service to bind (see the table above). The row is never guessed.');

            return self::FAILURE;
        }

        $missingColumns = $this->missingStructuredColumns();

        if ($missingColumns !== []) {
            $this->warn($this->missingColumnsMessage($missingColumns));
        }

        if (!$binding) {
            $this->line('Next: php artisan apaczka:install --shipping-id=N --service=ID, or --create --service=ID.');

            return self::SUCCESS;
        }

        if ($missingColumns !== []) {
            $this->error('Refusing to bind or create a row until the structured address columns exist (see above).');

            return self::FAILURE;
        }

        $result = $create
            ? $this->bindNew((string) $serviceId, $dryRun)
            : $this->bindExisting((int) $shippingId, (string) $serviceId, $dryRun, (bool) $this->option('force'));

        if ($result === self::SUCCESS && !$dryRun) {
            $this->recordStructuredColumns();
        }

        return $result;
    }

    private function schemaIsReady(): bool
    {
        $missing = [];

        foreach (['shippings.handler', 'apaczka_services.service_id', 'apaczka_shipping_rows.shipping_id'] as $path) {
            [$table, $column] = explode('.', $path);

            if (!Schema::hasColumn($table, $column)) {
                $missing[] = $path;
            }
        }

        if ($missing === []) {
            return true;
        }

        $this->error('Missing '.implode(', ', $missing).'. Run php artisan migrate --pretend, check the output, then php artisan migrate, and run this command again.');

        return false;
    }

    private function syncServices(): bool
    {
        if (!ApaczkaClient::isConfigured()) {
            $this->error('APACZKA_APP_ID and APACZKA_APP_SECRET are not set in .env, so the services cannot be synced. Set them and run this command again.');

            return false;
        }

        if ($this->call(SyncServicesCommand::NAME) !== self::SUCCESS) {
            $this->error('The first services sync failed (see above). Fix the cause and run php artisan apaczka:install again.');

            return false;
        }

        if (ApaczkaService::query()->doesntExist()) {
            $this->error('The account returned no usable services. Check the Apaczka account and the APACZKA_SANDBOX setting.');

            return false;
        }

        return true;
    }

    private function listServices(): void
    {
        $this->table(['id', 'name', 'supplier', 'delivery', 'COD', 'active'], ApaczkaService::query()->orderBy('service_id')->get()->map(
            fn (ApaczkaService $service): array => [
                $service->service_id,
                $service->name,
                $service->supplier,
                $this->deliveryKind($service),
                $service->cod_capable ? 'yes' : 'no',
                $service->active ? 'yes' : 'no',
            ],
        )->all());
    }

    private function deliveryKind(ApaczkaService $service): string
    {
        $point = $service->door_to_point || $service->point_to_point || $service->point_to_door;
        $door = $service->door_to_door || $service->point_to_door;

        return match (true) {
            $point && $door => 'point or door',
            $point => 'point',
            default => 'door',
        };
    }

    private function listShippingRows(): void
    {
        $rows = DB::table('shippings')->orderBy('id')->get(['id', 'active', 'handler']);
        $names = $this->shippingNames();

        $this->table(['id', 'name', 'handler', 'zone rates', 'active'], $rows->map(fn (object $row): array => [
            $row->id,
            $names[$row->id] ?? '',
            $row->handler ?? '-',
            $this->zoneRateCount((int) $row->id),
            $row->active ? 'yes' : 'no',
        ])->all());
    }

    private function noteCredentials(): void
    {
        if (!ApaczkaClient::isConfigured()) {
            $this->warn('APACZKA_APP_ID or APACZKA_APP_SECRET is not set in .env: labels, quotes and syncs will not work until the owner sets them.');
        }
    }

    /**
     * Stores when the structured address columns were first seen, once. The doctor never writes it.
     */
    private function recordStructuredColumns(): void
    {
        if (SystemSetting::query()->where('key', self::STRUCTURED_COLUMNS_SEEN_KEY)->exists()) {
            return;
        }

        SystemSetting::query()->create([
            'key' => self::STRUCTURED_COLUMNS_SEEN_KEY,
            'name' => 'Apaczka: structured columns seen at',
            'value' => now()->toIso8601String(),
            'description' => 'Written by apaczka:install (core45/coreshop-apaczka).',
        ]);
        ApaczkaSettings::flushCache();
    }

    /**
     * @return list<string>
     */
    private function missingStructuredColumns(): array
    {
        return array_values(array_filter(
            self::STRUCTURED_COLUMNS,
            static fn (string $column): bool => !Schema::hasColumn('orders', $column),
        ));
    }

    /**
     * @param  list<string>  $missing
     */
    private function missingColumnsMessage(array $missing): string
    {
        return 'The orders table lacks '.implode(', ', $missing).'. These columns belong to the host shop, not to this package. '
            .'Follow the "## Structured alternative address" section (Detect, then Convert) of packages/coreshop-shipping-core/INSTALL.md '
            .'and the same section of packages/coreshop-apaczka/INSTALL.md, then run this command again. Nothing was written.';
    }

    private function bindExisting(int $shippingId, string $serviceId, bool $dryRun, bool $force): int
    {
        $service = $this->usableService($serviceId);

        if (!$service instanceof ApaczkaService) {
            return self::FAILURE;
        }

        $key = $this->handlerKey($service);
        $row = DB::table('shippings')->where('id', $shippingId)->first(['id', 'handler']);

        if ($row === null) {
            $this->error("shippings row {$shippingId} does not exist. Pick an id from the table above.");

            return self::FAILURE;
        }

        if ($row->handler !== null && $row->handler !== $key && !$force && str_starts_with((string) $row->handler, ApaczkaServiceHandler::KEY_PREFIX)) {
            $this->error("shippings row {$shippingId} is already bound to the Apaczka '{$row->handler}' handler. Run again with --force to move it to '{$key}', or pick another row.");

            return self::FAILURE;
        }

        if ($row->handler !== null && $row->handler !== $key && !$force) {
            $this->error("shippings row {$shippingId} is bound to the '{$row->handler}' handler. Unbind it with that package's uninstall command, pick another row, or run again with --force.");

            return self::FAILURE;
        }

        if ($dryRun) {
            $this->line("[would] Bind shippings row {$shippingId} to the '{$key}' handler and create its zero markup row.");
            $this->warnWhenNoZoneRate($shippingId);

            return self::SUCCESS;
        }

        DB::transaction(function () use ($shippingId, $key): void {
            DB::table('shippings')->where('id', $shippingId)->update(['handler' => $key, 'updated_at' => now()]);
            ApaczkaShippingRow::query()->firstOrCreate(['shipping_id' => $shippingId], ['markup_fixed' => 0, 'markup_percent' => 0]);
        });
        $this->forgetRateCache();

        $this->info($row->handler === $key
            ? "[already done] shippings row {$shippingId} uses the '{$key}' handler."
            : "[done] Bound shippings row {$shippingId} to the '{$key}' handler.");
        $this->warnWhenNoZoneRate($shippingId);
        $this->line('Next: run php artisan shipping:doctor and fix what it reports.');

        return self::SUCCESS;
    }

    private function bindNew(string $serviceId, bool $dryRun): int
    {
        $service = $this->usableService($serviceId);

        if (!$service instanceof ApaczkaService) {
            return self::FAILURE;
        }

        $key = $this->handlerKey($service);

        if ($dryRun) {
            $this->line("[would] Create an inactive shippings row named \"{$service->name}\" bound to '{$key}', with a zero markup row.");

            return self::SUCCESS;
        }

        $shipping = DB::transaction(function () use ($service, $key): Shipping {
            $shipping = new Shipping(['active' => false, 'price' => 0, 'handler' => $key]);

            foreach (app(Locales::class)->all() as $locale) {
                $shipping->translateOrNew($locale)->setAttribute('name', __('apaczka::messages.install.default_name', ['service' => $service->name], $locale));
            }

            $shipping->save();
            ApaczkaShippingRow::query()->create(['shipping_id' => $shipping->id, 'markup_fixed' => 0, 'markup_percent' => 0]);

            return $shipping;
        });
        $this->forgetRateCache();

        $this->info("[done] Created shippings row {$shipping->id} bound to '{$key}'. It is inactive: add a zone rate for it in the admin panel, then activate it.");
        $this->warnWhenNoZoneRate((int) $shipping->id);

        return self::SUCCESS;
    }

    private function usableService(string $serviceId): ?ApaczkaService
    {
        $service = ApaczkaService::query()->where('service_id', $serviceId)->first();

        if (!$service instanceof ApaczkaService) {
            $this->error("Apaczka service '{$serviceId}' is not stored. Pick an id from the table above (Allegro-only services are never stored).");

            return null;
        }

        if (!$service->active) {
            $this->error("Apaczka service '{$serviceId}' is inactive: the account no longer offers it. Pick an active one.");

            return null;
        }

        return $service;
    }

    private function handlerKey(ApaczkaService $service): string
    {
        return ApaczkaServiceHandler::KEY_PREFIX.strtolower($service->service_id);
    }

    private function warnWhenNoZoneRate(int $shippingId): void
    {
        if ($this->zoneRateCount($shippingId) === 0) {
            $this->warn("shippings row {$shippingId} has no zone rate, so customers will not see it: a zone rate is the gate and the fallback price. Add one in the admin panel.");
        }
    }

    private function zoneRateCount(int $shippingId): int
    {
        if (!Schema::hasTable('shipping_zone_rates')) {
            return 0;
        }

        return DB::table('shipping_zone_rates')->where('shipping_id', $shippingId)->count();
    }

    private function forgetRateCache(): void
    {
        if (class_exists(ShippingRateResolver::class)) {
            app(ShippingRateResolver::class)->forgetCache();
        }
    }

    /**
     * @return array<int|string, string>
     */
    private function shippingNames(): array
    {
        $locale = app()->getLocale();
        $names = [];

        foreach (DB::table('shipping_translations')->get(['shipping_id', 'locale', 'name']) as $translation) {
            if (!isset($names[$translation->shipping_id]) || $translation->locale === $locale) {
                $names[$translation->shipping_id] = (string) $translation->name;
            }
        }

        return $names;
    }
}
