<?php

declare(strict_types=1);

namespace Core45\Apaczka\Doctor;

use App\Models\SystemSetting;
use Carbon\CarbonImmutable;
use Core45\Apaczka\Api\ApaczkaClient;
use Core45\Apaczka\Api\ApaczkaException;
use Core45\Apaczka\Console\InstallCommand;
use Core45\Apaczka\Console\RefreshShipmentsCommand;
use Core45\Apaczka\Console\SyncPointsCommand;
use Core45\Apaczka\Console\SyncServicesCommand;
use Core45\Apaczka\Handlers\ApaczkaServiceHandler;
use Core45\Apaczka\Models\ApaczkaPoint;
use Core45\Apaczka\Models\ApaczkaService;
use Core45\Apaczka\Points\PointsSynchronizer;
use Core45\Apaczka\Settings\ApaczkaSettings;
use Core45\Apaczka\Shipments\ReceiverAddress;
use Core45\Apaczka\Support\WebhookSecret;
use Core45\Shipping\Contracts\ProvidesDoctorChecks;
use Core45\Shipping\Doctor\DoctorCheck;
use Core45\Shipping\Doctor\DoctorSeverity;
use Core45\Shipping\OnDeliveryPaymentMap;
use Core45\Shipping\ShippingHandlerRegistry;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The apaczka.* checks of shipping:doctor, registered with DoctorCheckProviders so they run
 * even before any Apaczka handler exists. Read-only: it never writes a setting or a row. Its
 * only network call is me/ (5 s), made only while the credentials are set. It never prints the
 * app secret, the webhook token or an exception message.
 */
final readonly class ApaczkaDoctor implements ProvidesDoctorChecks
{
    private const string SECTION_MIGRATIONS = 'Migrations';

    private const string SECTION_CREDENTIALS = 'Credentials';

    private const string SECTION_SERVICES = 'Services sync';

    private const string SECTION_BIND = 'Bind the row';

    private const string SECTION_POINTS = 'Points sync';

    private const string SECTION_STRUCTURED = 'Structured alternative address';

    private const string SECTION_SETTINGS = 'Settings page';

    private const string SECTION_WEBHOOK = 'Webhook';

    private const string SECTION_SCHEDULE = 'Schedule';

    private const string SECTION_PRIVACY = 'Privacy';

    private const int API_TIMEOUT_SECONDS = 5;

    private const int FRESH_HOURS = 48;

    /** Without a recorded conversion time: how many recent alternative-address orders are read. */
    private const int RECENT_ALTERNATIVE_ORDERS = 50;

    private const int MAX_LISTED = 20;

    private const string REBIND = 'php artisan apaczka:install --dry-run';

    public function __construct(
        private ShippingHandlerRegistry $registry,
        private ApaczkaClient $client,
        private ApaczkaSettings $settings,
        private OnDeliveryPaymentMap $paymentMap,
    ) {}

    /**
     * @return list<DoctorCheck>
     */
    public function doctorChecks(): array
    {
        try {
            return $this->checks();
        } catch (Throwable $exception) {
            return [new DoctorCheck(
                id: 'apaczka.doctor_failed',
                passed: false,
                severity: DoctorSeverity::Error,
                message: 'The Apaczka checks could not run ('.class_basename($exception).', code '.$exception->getCode().'). A table or column is probably missing.',
                file: 'database/migrations',
                anchor: 'create_apaczka_services_table',
                fix: 'Run php artisan migrate --pretend, check it, then php artisan migrate, and run php artisan shipping:doctor again.',
                installSection: self::SECTION_MIGRATIONS,
            )];
        }
    }

    /**
     * @return list<DoctorCheck>
     */
    private function checks(): array
    {
        $activeServices = ApaczkaService::query()->where('active', true)->orderBy('service_id')->get()->toBase()
            ->keyBy(static fn (ApaczkaService $service): string => ApaczkaServiceHandler::KEY_PREFIX.strtolower($service->service_id));
        $boundRows = $this->boundRows();
        $boundServices = $activeServices->only(array_values(array_unique(array_values($boundRows))));

        $checks = [$this->credentialsCheck()];

        if (ApaczkaClient::isConfigured()) {
            $checks[] = $this->apiReachableCheck();
        }

        $checks[] = $this->servicesSyncedCheck($activeServices);

        if ($activeServices->isNotEmpty()) {
            $checks[] = $this->servicesFreshCheck($activeServices);
        }

        return [
            ...$checks,
            $this->handlersRegisteredCheck($activeServices),
            $this->boundServiceMissingCheck($boundRows, $activeServices),
            $this->noBoundRowCheck($boundRows),
            $this->rowZoneRateCheck($boundRows),
            $this->pointsSyncedCheck($boundServices),
            $this->pointsShrunkCheck($boundServices),
            $this->senderCheck(),
            ...$this->cashOnDeliveryChecks($boundServices),
            $this->codCapableCheck($boundServices),
            $this->webhookCheck(),
            $this->scheduleCheck(),
            $this->structuredAddressCheck(),
            $this->privacyCheck(),
        ];
    }

    private function credentialsCheck(): DoctorCheck
    {
        $configured = ApaczkaClient::isConfigured();
        $environment = config('apaczka.sandbox') ? 'sandbox' : 'production';

        return new DoctorCheck(
            id: 'apaczka.credentials',
            passed: $configured,
            severity: DoctorSeverity::Error,
            message: $configured
                ? "APACZKA_APP_ID and APACZKA_APP_SECRET are set ({$environment} panel)."
                : 'APACZKA_APP_ID or APACZKA_APP_SECRET is not set, so prices, labels and syncs cannot work.',
            file: $configured ? null : '.env',
            anchor: $configured ? null : 'APACZKA_APP_ID',
            fix: $configured ? null : 'Ask the owner for the Apaczka WebAPI app id and secret and write them to .env only (with APACZKA_SANDBOX), then run php artisan config:clear.',
            installSection: self::SECTION_CREDENTIALS,
        );
    }

    private function apiReachableCheck(): DoctorCheck
    {
        $failure = null;

        try {
            $this->client->call('me', [], self::API_TIMEOUT_SECONDS);
        } catch (ApaczkaException $exception) {
            $failure = $exception->outcomeUnknown()
                ? 'Apaczka did not answer me/ (connection failure, timeout or HTTP '.$exception->getCode().').'
                : 'Apaczka refused me/ (status '.$exception->getCode().'): the app id, the secret or APACZKA_SANDBOX is wrong.';
        }

        return new DoctorCheck(
            id: 'apaczka.api_reachable',
            passed: $failure === null,
            severity: DoctorSeverity::Error,
            message: $failure ?? 'Apaczka answered me/ with these credentials.',
            fix: $failure === null ? null : 'Ask the owner to re-check the app id, the secret and APACZKA_SANDBOX together (a sandbox app works only with APACZKA_SANDBOX=true). Do not retry in a loop.',
            installSection: self::SECTION_CREDENTIALS,
        );
    }

    /**
     * @param  Collection<string, ApaczkaService>  $activeServices
     */
    private function servicesSyncedCheck(Collection $activeServices): DoctorCheck
    {
        $synced = $activeServices->isNotEmpty();

        return new DoctorCheck(
            id: 'apaczka.services_synced',
            passed: $synced,
            severity: DoctorSeverity::Error,
            message: $synced
                ? number_format($activeServices->count(), 0, ',', ' ').' active Apaczka service(s) are stored.'
                : 'No active Apaczka service is stored: apaczka_services is empty or every service was deactivated.',
            fix: $synced ? null : 'Run php artisan '.SyncServicesCommand::NAME.' and read its output (it needs the credentials).',
            installSection: self::SECTION_SERVICES,
        );
    }

    /**
     * @param  Collection<string, ApaczkaService>  $activeServices
     */
    private function servicesFreshCheck(Collection $activeServices): DoctorCheck
    {
        $latest = $activeServices->max(static fn (ApaczkaService $service): int => $service->synced_at?->getTimestamp() ?? 0);
        $fresh = is_int($latest) && $latest >= now()->subHours(self::FRESH_HOURS)->getTimestamp();

        return new DoctorCheck(
            id: 'apaczka.services_fresh',
            passed: $fresh,
            severity: DoctorSeverity::Warning,
            message: $fresh
                ? 'The Apaczka services were synced within the last '.self::FRESH_HOURS.' hours.'
                : 'The Apaczka services were last synced more than '.self::FRESH_HOURS.' hours ago, so a service the account dropped may still be offered.',
            fix: $fresh ? null : 'Run php artisan '.SyncServicesCommand::NAME.', then check that the server runs php artisan schedule:run every minute.',
            installSection: self::SECTION_SERVICES,
        );
    }

    /**
     * @param  Collection<string, ApaczkaService>  $activeServices
     */
    private function handlersRegisteredCheck(Collection $activeServices): DoctorCheck
    {
        $registered = array_filter(array_keys($this->registry->all()), static fn (string $key): bool => str_starts_with($key, ApaczkaServiceHandler::KEY_PREFIX));
        $passed = $activeServices->isEmpty() || $registered !== [];

        return new DoctorCheck(
            id: 'apaczka.handlers_registered',
            passed: $passed,
            severity: DoctorSeverity::Error,
            message: $passed
                ? number_format(count($registered), 0, ',', ' ').' Apaczka handler(s) are registered.'
                : 'Active Apaczka services are stored, but no apaczka_* handler is registered in this process.',
            fix: $passed ? null : 'Run php artisan '.SyncServicesCommand::NAME.' (it clears the cached service list), then run php artisan shipping:doctor again. If it still fails, look in the log for "Apaczka handler key is already taken" or "not a valid handler key".',
            installSection: self::SECTION_SERVICES,
        );
    }

    /**
     * @param  array<int, string>  $boundRows
     * @param  Collection<string, ApaczkaService>  $activeServices
     */
    private function boundServiceMissingCheck(array $boundRows, Collection $activeServices): DoctorCheck
    {
        $orphans = array_filter($boundRows, static fn (string $key): bool => !$activeServices->has($key));
        $parts = [];

        foreach ($orphans as $id => $key) {
            $parts[] = "shippings row {$id} ('{$key}')";
        }

        $commands = array_map(static fn (int $id): string => "php artisan apaczka:install --shipping-id={$id} --service=ID --force", array_keys($orphans));

        return new DoctorCheck(
            id: 'apaczka.bound_service_missing',
            passed: $orphans === [],
            severity: DoctorSeverity::Error,
            message: $orphans === []
                ? 'Every Apaczka-bound shipping row uses an active service of this account.'
                : self::listed($parts).' is bound to a service that is not an active service of this Apaczka account (removed from the account, Allegro-only, or the ids changed with a sandbox and production switch). It has no handler, so customers are not offered it.',
            fix: $orphans === [] ? null : 'Re-bind every listed row: run '.self::REBIND.', ask the owner which active service replaces each, then '.implode('; ', $commands).' (--force because each row still holds its old Apaczka key).',
            installSection: self::SECTION_BIND,
        );
    }

    /**
     * @param  array<int, string>  $boundRows
     */
    private function noBoundRowCheck(array $boundRows): DoctorCheck
    {
        return new DoctorCheck(
            id: 'apaczka.no_bound_row',
            passed: $boundRows !== [],
            severity: DoctorSeverity::Warning,
            message: $boundRows !== []
                ? 'Shipping rows bound to Apaczka: '.implode(', ', array_keys($boundRows)).'.'
                : 'No shippings row is bound to an apaczka_* handler, so Apaczka is not offered at checkout.',
            fix: $boundRows !== [] ? null : 'Run '.self::REBIND.' and bind the row the owner names with --shipping-id=N --service=ID (or --create --service=ID).',
            installSection: self::SECTION_BIND,
        );
    }

    /**
     * @param  array<int, string>  $boundRows
     */
    private function rowZoneRateCheck(array $boundRows): DoctorCheck
    {
        $tableExists = Schema::hasTable('shipping_zone_rates');
        $withRate = $boundRows === [] || !$tableExists
            ? []
            : DB::table('shipping_zone_rates')->whereIn('shipping_id', array_keys($boundRows))->distinct()->pluck('shipping_id')->map(static fn (mixed $id): int => (int) $id)->all();
        $missing = array_values(array_diff(array_keys($boundRows), $withRate));

        return new DoctorCheck(
            id: 'apaczka.row_zone_rate',
            passed: $missing === [],
            severity: DoctorSeverity::Warning,
            message: match (true) {
                $missing === [] => 'Every Apaczka-bound shipping row has a zone rate.',
                !$tableExists => 'The shipping_zone_rates table does not exist, so no Apaczka-bound row ('.implode(', ', $missing).') can have a zone rate and customers never see them.',
                default => 'Apaczka-bound shippings row(s) without a zone rate, so customers never see them: '.implode(', ', $missing).'. The zone rate is the gate and the fallback price.',
            },
            fix: match (true) {
                $missing === [] => null,
                !$tableExists => 'This host has no shipping zones table: run php artisan migrate --pretend to check for a pending host migration, else stop and ask the owner.',
                default => 'Ask the owner to add a zone rate (the fallback price) for each listed row in the admin panel.',
            },
            installSection: self::SECTION_BIND,
        );
    }

    /**
     * Every bound point service must have operating points of its type stored.
     *
     * @param  Collection<string, ApaczkaService>  $boundServices
     */
    private function pointsSyncedCheck(Collection $boundServices): DoctorCheck
    {
        $problems = [];

        foreach ($boundServices as $key => $service) {
            if (!self::needsPoints($service)) {
                continue;
            }

            $type = (string) $service->points_type;

            if ($type === '') {
                $problems[] = "'{$key}' (Apaczka gave no points type)";
            } elseif (!ApaczkaPoint::query()->where('points_type', $type)->where('operating', true)->exists()) {
                $problems[] = "'{$key}' (no operating {$type} point)";
            }
        }

        return new DoctorCheck(
            id: 'apaczka.points_synced',
            passed: $problems === [],
            severity: DoctorSeverity::Error,
            message: $problems === []
                ? 'Every bound point service has operating pickup points stored.'
                : 'Bound point services without pickup points, so customers cannot choose a point: '.self::listed($problems).'.',
            fix: $problems === [] ? null : 'Run php artisan '.SyncPointsCommand::NAME.' and read its output. A service without a points type cannot deliver to points: re-sync the services or bind another one.',
            installSection: self::SECTION_POINTS,
        );
    }

    /**
     * Reads the last sync of each bound points type from PointsSynchronizer::SETTING_KEY.
     *
     * @param  Collection<string, ApaczkaService>  $boundServices
     */
    private function pointsShrunkCheck(Collection $boundServices): DoctorCheck
    {
        $stored = json_decode((string) $this->storedSetting(PointsSynchronizer::SETTING_KEY), true);
        $types = is_array($stored) && is_array($stored['types'] ?? null) ? $stored['types'] : [];
        $shrunk = [];

        foreach ($boundServices as $service) {
            $type = (string) $service->points_type;
            $last = $types[$type] ?? null;

            if (!self::needsPoints($service) || $type === '' || !is_array($last) || in_array($type, $shrunk, true)) {
                continue;
            }

            if (($last['shrunk'] ?? false) === true || (int) ($last['count'] ?? 0) === 0) {
                $shrunk[] = $type;
            }
        }

        return new DoctorCheck(
            id: 'apaczka.points_shrunk',
            passed: $shrunk === [],
            severity: DoctorSeverity::Warning,
            message: $shrunk === []
                ? 'The last points sync of every bound points type looked complete.'
                : 'The last points sync was empty or under half the previous count for: '.implode(', ', $shrunk).'. Nothing was marked stale.',
            fix: $shrunk === [] ? null : 'Run php artisan '.SyncPointsCommand::NAME.' again in a few minutes. If it shrinks again, tell the owner.',
            installSection: self::SECTION_POINTS,
        );
    }

    private function senderCheck(): DoctorCheck
    {
        $complete = $this->settings->isSenderComplete();
        $missing = array_keys(array_filter($this->settings->sender(), static fn (string $value, string $field): bool => $value === '' && $field !== 'contact_person', ARRAY_FILTER_USE_BOTH));

        return new DoctorCheck(
            id: 'apaczka.sender_incomplete',
            passed: $complete,
            severity: DoctorSeverity::Error,
            message: $complete
                ? 'The Apaczka sender address is complete.'
                : 'The Apaczka sender address misses: '.implode(', ', $missing).'. Shipments cannot be created without it.',
            fix: $complete ? null : 'Ask the owner for the sender data and enter it on the Apaczka settings page in the admin panel.',
            installSection: self::SECTION_SETTINGS,
        );
    }

    /**
     * The bound COD-capable services that the payment rules map to an on-delivery payment.
     *
     * @param  Collection<string, ApaczkaService>  $boundServices
     * @return list<DoctorCheck>
     */
    private function cashOnDeliveryChecks(Collection $boundServices): array
    {
        $codServices = $boundServices->filter(fn (ApaczkaService $service, string $key): bool => $service->cod_capable && $this->paymentMap->paymentIdFor($key) !== null);
        $bankAccountSet = $this->settings->codBankAccount() !== null;
        $bankAccountOk = $codServices->isEmpty() || $bankAccountSet;
        $defaultLimit = $codServices->filter(fn (ApaczkaService $service): bool => $this->settings->usesDefaultCodMax($service->service_id))->keys()->all();
        $defaultAmount = number_format((int) config('apaczka.cod.max_amount') / 100, 2, ',', ' ').' PLN';

        return [
            new DoctorCheck(
                id: 'apaczka.cod_bank_account',
                passed: $bankAccountOk,
                severity: DoctorSeverity::Error,
                message: $bankAccountOk
                    ? ($codServices->isEmpty() ? 'No bound Apaczka service is used with on-delivery payment.' : 'The cash on delivery bank account is set.')
                    : 'Bound services take on-delivery payment ('.implode(', ', $codServices->keys()->all()).') but no COD bank account is set, so their shipments cannot be created.',
                fix: $bankAccountOk ? null : 'Ask the owner for the bankaccount_id registered in the Apaczka panel (or the account number) and enter it on the Apaczka settings page.',
                installSection: self::SECTION_SETTINGS,
            ),
            new DoctorCheck(
                id: 'apaczka.cod_limit_default',
                passed: $defaultLimit === [],
                severity: DoctorSeverity::Warning,
                message: $defaultLimit === []
                    ? 'Every bound cash on delivery service has its own COD limit.'
                    : 'These cash on delivery services still use the default COD limit of '.$defaultAmount.': '.implode(', ', $defaultLimit).'.',
                fix: $defaultLimit === [] ? null : "Ask the owner for each service's COD limit from the Apaczka contract and set it on the Apaczka settings page.",
                installSection: self::SECTION_SETTINGS,
            ),
        ];
    }

    /**
     * A bound service the payment rules map to an on-delivery payment, but whose synced
     * service_structure/ entry is not COD-capable: checkout never offers that payment for it, so
     * cash on delivery silently disappears. A warning, since the detection of COD in the synced
     * options is not confirmed yet.
     *
     * @param  Collection<string, ApaczkaService>  $boundServices
     */
    private function codCapableCheck(Collection $boundServices): DoctorCheck
    {
        $notCapable = $boundServices
            ->filter(fn (ApaczkaService $service, string $key): bool => !$service->cod_capable && $this->paymentMap->paymentIdFor($key) !== null)
            ->keys()
            ->all();

        return new DoctorCheck(
            id: 'apaczka.cod_capable',
            passed: $notCapable === [],
            severity: DoctorSeverity::Warning,
            message: $notCapable === []
                ? 'Every bound service mapped to on-delivery payment can collect cash on delivery.'
                : 'On-delivery payment is mapped for these bound services, but their synced Apaczka service is not cash-on-delivery capable, so checkout never offers that payment for them: '.implode(', ', $notCapable).'.',
            fix: $notCapable === [] ? null : 'Run php artisan '.SyncServicesCommand::NAME.' and check again. If the services still show no cash on delivery, check in the Apaczka panel whether the account offers it for them, or remove them from coreshop-shipping.payment_rules.on_delivery_by_handler.',
            installSection: self::SECTION_SERVICES,
        );
    }

    /**
     * The push tracking URL is sent with every order (push_tracking_url); it needs the route and
     * a token, which is derived from APACZKA_APP_SECRET. Neither the token nor the URL is printed.
     */
    private function webhookCheck(): DoctorCheck
    {
        $route = Route::has('apaczka.webhook');
        $token = WebhookSecret::path() !== '';

        return new DoctorCheck(
            id: 'apaczka.webhook',
            passed: $route && $token,
            severity: DoctorSeverity::Error,
            message: match (true) {
                !$route => 'The route apaczka.webhook is not registered, so Apaczka cannot push status changes.',
                !$token => 'APACZKA_APP_SECRET is not set, so the push tracking URL has no token and new orders are sent without one.',
                default => 'The push tracking route is registered; every new order carries its URL under '.rtrim((string) config('app.url'), '/').'/webhooks/apaczka/.',
            },
            fix: $route && $token ? null : 'Set the credentials (Credentials section). If the route is still missing, run php artisan route:clear and check that Core45\Apaczka\ApaczkaServiceProvider is loaded.',
            installSection: self::SECTION_WEBHOOK,
        );
    }

    private function scheduleCheck(): DoctorCheck
    {
        $commands = array_map(static fn (Event $event): string => (string) $event->command, app(Schedule::class)->events());
        $missing = array_values(array_filter(
            [SyncServicesCommand::NAME, SyncPointsCommand::NAME, RefreshShipmentsCommand::NAME],
            static fn (string $name): bool => !array_any($commands, static fn (string $command): bool => str_contains($command, $name)),
        ));

        return new DoctorCheck(
            id: 'apaczka.schedule',
            passed: $missing === [],
            severity: DoctorSeverity::Warning,
            message: $missing === []
                ? 'The services sync, points sync and shipment refresh are scheduled (they run only while the credentials are set).'
                : 'Not in the schedule: '.implode(', ', $missing).'.',
            fix: $missing === [] ? null : 'Check that Core45\Apaczka\ApaczkaServiceProvider is loaded and that config apaczka.schedule holds valid cron expressions; then ask the host admin to confirm php artisan schedule:run runs every minute.',
            installSection: self::SECTION_SCHEDULE,
        );
    }

    /**
     * The host must store the alternative address in the three order columns. Fails while a
     * column is missing, and while orders with an alternative address are still written without
     * shipping_street: every one created since apaczka:install recorded the conversion time, or, when
     * that time is not recorded, those among the latest RECENT_ALTERNATIVE_ORDERS of them. The
     * alternative flag is filtered in SQL (a JSON boolean, compiled per driver by Laravel).
     */
    private function structuredAddressCheck(): DoctorCheck
    {
        $columns = ReceiverAddress::STRUCTURED_COLUMNS;

        if (!Schema::hasColumns('orders', $columns)) {
            $missing = array_values(array_filter($columns, static fn (string $column): bool => !Schema::hasColumn('orders', $column)));

            return new DoctorCheck(
                id: 'apaczka.host.structured_address',
                passed: false,
                severity: DoctorSeverity::Error,
                message: 'The orders table lacks '.implode(', ', $missing).': the host still stores the alternative delivery address as one text field, and Apaczka cannot print a label from it.',
                file: 'database/migrations',
                anchor: 'shipping_street',
                fix: 'Do the host change in INSTALL.md section "Structured alternative address" (Detect, then Convert), then run php artisan shipping:doctor again.',
                installSection: self::SECTION_STRUCTURED,
            );
        }

        $since = $this->conversionTime();
        $alternative = DB::table('orders')->where('data->shipping_destination->is_alternative', true);

        if ($since instanceof CarbonImmutable) {
            // Every alternative-address order since the conversion, however many ordinary orders follow.
            $withoutStreet = $alternative->where('created_at', '>=', $since)
                ->where(static fn (Builder $query): Builder => $query->whereNull('shipping_street')->orWhereRaw("trim(shipping_street) = ''"));
            $freeTextCount = (clone $withoutStreet)->count();
            $freeText = $withoutStreet->orderByDesc('id')->limit(self::MAX_LISTED)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
        } else {
            $freeText = $alternative->orderByDesc('id')->limit(self::RECENT_ALTERNATIVE_ORDERS)->get(['id', 'shipping_street'])
                ->filter(static fn (object $order): bool => trim((string) $order->shipping_street) === '')
                ->map(static fn (object $order): int => (int) $order->id)
                ->values()
                ->all();
            $freeTextCount = count($freeText);
        }

        $scope = $since instanceof CarbonImmutable
            ? 'since apaczka:install recorded the conversion ('.$since->toIso8601String().')'
            : 'among the latest '.self::RECENT_ALTERNATIVE_ORDERS.' orders with an alternative address (no conversion time is recorded yet)';

        return new DoctorCheck(
            id: 'apaczka.host.structured_address',
            passed: $freeText === [],
            severity: DoctorSeverity::Error,
            message: $freeText === []
                ? 'The orders table has the structured alternative address columns and new alternative-address orders fill them.'
                : 'Orders with an alternative address but no shipping_street '.$scope.': '.self::listed(array_values(array_map(strval(...), $freeText)), $freeTextCount).'. The host still writes the address as free text.',
            file: $freeText === [] ? null : 'app/Services/Checkout/OrderCreator.php',
            anchor: $freeText === [] ? null : 'alternative_address',
            fix: $freeText === [] ? null : ($since instanceof CarbonImmutable
                ? 'Make the order creation write shipping_street, shipping_postal_code and shipping_city (INSTALL.md section "Structured alternative address", Convert step 5).'
                : 'If the Convert steps are done and the listed orders were placed before them, go on to "Bind the row": apaczka:install records the conversion time and this check then reads only newer orders. Otherwise do Convert step 5.'),
            installSection: self::SECTION_STRUCTURED,
        );
    }

    private function privacyCheck(): DoctorCheck
    {
        $confirmed = (bool) config('apaczka.privacy_confirmed');

        return new DoctorCheck(
            id: 'apaczka.privacy',
            passed: $confirmed,
            severity: DoctorSeverity::Warning,
            message: $confirmed
                ? 'The owner confirmed that the privacy policy names Apaczka (Alsendo) as a processor.'
                : 'The privacy policy must name Apaczka (Alsendo) as a processor.',
            fix: $confirmed ? null : 'Tell the owner. Once the owner confirms the policy names Apaczka (Alsendo), set APACZKA_PRIVACY_CONFIRMED=true in .env.',
            installSection: self::SECTION_PRIVACY,
        );
    }

    /**
     * Shipping row id => apaczka_* handler key, for every bound row.
     *
     * @return array<int, string>
     */
    private function boundRows(): array
    {
        $rows = [];

        foreach (DB::table('shippings')->whereNotNull('handler')->orderBy('id')->get(['id', 'handler']) as $row) {
            $handler = (string) $row->handler;

            if (str_starts_with($handler, ApaczkaServiceHandler::KEY_PREFIX)) {
                $rows[(int) $row->id] = $handler;
            }
        }

        return $rows;
    }

    /**
     * When apaczka:install first saw the structured columns; null when unset or unreadable.
     */
    private function conversionTime(): ?CarbonImmutable
    {
        $value = $this->storedSetting(InstallCommand::STRUCTURED_COLUMNS_SEEN_KEY);

        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->timezone((string) config('app.timezone', 'UTC'));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Read from the table, not config('system-settings'): that copy is loaded once at boot.
     */
    private function storedSetting(string $key): ?string
    {
        $value = SystemSetting::query()->where('key', $key)->value('value');

        return is_scalar($value) ? (string) $value : null;
    }

    private static function needsPoints(ApaczkaService $service): bool
    {
        return $service->door_to_point || $service->point_to_point;
    }

    /**
     * @param  list<string>  $items
     * @param  int|null  $total  How many there are in all, when $items holds only the first ones.
     */
    private static function listed(array $items, ?int $total = null): string
    {
        $shown = array_slice($items, 0, self::MAX_LISTED);
        $more = ($total ?? count($items)) - count($shown);

        return implode(', ', $shown).($more > 0 ? " and {$more} more" : '');
    }
}
