<?php

declare(strict_types=1);

namespace Core45\Apaczka\Settings;

use App\Models\SystemSetting;
use Core45\Apaczka\Enums\LabelFormat;
use Core45\Apaczka\Enums\PickupType;
use Core45\Apaczka\Support\BankAccount;
use Core45\Shipping\Pricing\Parcel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The per-client Apaczka business values (multi-company codebase): stored in system_settings
 * under apaczka.* keys by the Apaczka settings page, each falling back to a default.
 *
 * system-settings-db loads every system_settings row into config('system-settings') keyed by
 * its literal key, so these dotted keys are read from that array directly. An empty value
 * means "not set": the default applies. save() stores only values that differ from the
 * defaults (defaults()), so a later config change still reaches every field the admin did not
 * deliberately change.
 *
 * Secrets never live here (system_settings values are plain text): the app id and secret stay
 * in .env.
 */
final class ApaczkaSettings
{
    public const string SENDER_PREFIX = 'apaczka.sender_';

    public const string PICKUP_TYPE = 'apaczka.pickup_type';

    public const string PARCEL_LENGTH_MM = 'apaczka.parcel_length_mm';

    public const string PARCEL_WIDTH_MM = 'apaczka.parcel_width_mm';

    public const string PARCEL_HEIGHT_MM = 'apaczka.parcel_height_mm';

    public const string PARCEL_WEIGHT_G = 'apaczka.parcel_weight_g';

    public const string COD_BANKACCOUNT_ID = 'apaczka.cod_bankaccount_id';

    public const string COD_BANKACCOUNT = 'apaczka.cod_bankaccount';

    public const string LABEL_FORMAT = 'apaczka.label_format';

    /** Followed by the service id; the value is in grosze. */
    public const string COD_MAX_PREFIX = 'apaczka.cod_max_';

    /** @var list<string> */
    public const array SENDER_FIELDS = ['name', 'contact_person', 'street', 'postal_code', 'city', 'country_code', 'phone', 'email'];

    /** The contact person may be left empty: the sender name stands in for it. */
    private const array OPTIONAL_SENDER_FIELDS = ['contact_person'];

    private const string SYSTEM_SETTINGS_CACHE_KEY = 'system-settings';

    private const string DEFAULT_COUNTRY = 'PL';

    private const string DEFAULT_PICKUP_TYPE = 'SELF';

    /** Used when a product has no dimensions or weight of its own. */
    private const array DEFAULT_PARCEL = [
        self::PARCEL_LENGTH_MM => 300,
        self::PARCEL_WIDTH_MM => 200,
        self::PARCEL_HEIGHT_MM => 100,
        self::PARCEL_WEIGHT_G => 1000,
    ];

    /**
     * The stored value of a key, or null when it is unset or empty.
     */
    public function stored(string $key): ?string
    {
        $settings = config('system-settings');
        $raw = is_array($settings) ? ($settings[$key] ?? null) : null;

        if (!is_scalar($raw)) {
            return null;
        }

        $value = trim((string) $raw);

        return $value === '' ? null : $value;
    }

    /**
     * @return array<string, string> keyed by SENDER_FIELDS; '' for an unset field
     */
    public function sender(): array
    {
        $sender = [];

        foreach (self::SENDER_FIELDS as $field) {
            $sender[$field] = $this->stored(self::SENDER_PREFIX.$field) ?? $this->senderDefault($field);
        }

        return $sender;
    }

    public function isSenderComplete(): bool
    {
        return array_all($this->sender(), fn ($value, $field) => !($value === '' && !in_array($field, self::OPTIONAL_SENDER_FIELDS, true)));
    }

    public function pickupType(): PickupType
    {
        return PickupType::tryFrom((string) $this->stored(self::PICKUP_TYPE)) ?? PickupType::from(self::DEFAULT_PICKUP_TYPE);
    }

    /**
     * The parcel used when a product has no dimensions or weight of its own.
     */
    public function parcelDefaults(): Parcel
    {
        return new Parcel(
            weightGrams: $this->parcelValue(self::PARCEL_WEIGHT_G),
            lengthMm: $this->parcelValue(self::PARCEL_LENGTH_MM),
            widthMm: $this->parcelValue(self::PARCEL_WIDTH_MM),
            heightMm: $this->parcelValue(self::PARCEL_HEIGHT_MM),
        );
    }

    /**
     * The COD bank account: the Apaczka bankaccount_id is preferred over a raw account number. A
     * raw number that is not a valid NRB or IBAN (BankAccount) counts as none, so cash on
     * delivery is not offered and no payout goes to a mistyped account.
     *
     * @return array{bankaccount_id?: string, bankaccount?: string}|null
     */
    public function codBankAccount(): ?array
    {
        $id = $this->stored(self::COD_BANKACCOUNT_ID);

        if ($id !== null) {
            return ['bankaccount_id' => $id];
        }

        $account = $this->stored(self::COD_BANKACCOUNT);
        $valid = $account === null ? null : BankAccount::normalize($account);

        return $valid === null ? null : ['bankaccount' => $valid];
    }

    public function labelFormat(): LabelFormat
    {
        return LabelFormat::tryFrom((string) $this->stored(self::LABEL_FORMAT)) ?? LabelFormat::Pdf;
    }

    /**
     * The COD ceiling of one service in grosze: the settings page value, else the config default.
     */
    public function codMaxAmount(string $serviceId): int
    {
        return self::positiveInt($this->stored(self::COD_MAX_PREFIX.$serviceId)) ?? self::configuredCodMax();
    }

    public function usesDefaultCodMax(string $serviceId): bool
    {
        return self::positiveInt($this->stored(self::COD_MAX_PREFIX.$serviceId)) === null;
    }

    /**
     * The value each setting key has while nothing is stored, in the form save() gets it.
     *
     * @return array<string, string> setting key => default
     */
    public function defaults(): array
    {
        $defaults = [
            self::PICKUP_TYPE => self::DEFAULT_PICKUP_TYPE,
            self::COD_BANKACCOUNT_ID => '',
            self::COD_BANKACCOUNT => '',
            self::LABEL_FORMAT => LabelFormat::Pdf->value,
        ];

        foreach (self::DEFAULT_PARCEL as $key => $value) {
            $defaults[$key] = (string) $value;
        }

        foreach (self::SENDER_FIELDS as $field) {
            $defaults[self::SENDER_PREFIX.$field] = $this->senderDefault($field);
        }

        return $defaults;
    }

    /**
     * Stores the given keys in system_settings, except those that are empty or equal to their
     * default: their rows are removed, so the default applies. Visible to this request and,
     * through the cleared cache, to the next ones.
     *
     * @param  array<string, string>  $state  setting key => value
     */
    public function save(array $state): void
    {
        $defaults = $this->defaults();
        $configuredCodMax = (string) self::configuredCodMax();
        $values = array_map(trim(...), $state);
        $stored = array_filter(
            $values,
            static fn (string $value, string $key): bool => $value !== '' && $value !== ($defaults[$key] ?? (str_starts_with($key, self::COD_MAX_PREFIX) ? $configuredCodMax : null)),
            ARRAY_FILTER_USE_BOTH,
        );
        $removed = array_keys(array_diff_key($values, $stored));

        DB::transaction(static function () use ($stored, $removed): void {
            if ($removed !== []) {
                SystemSetting::query()->whereIn('key', $removed)->delete();
            }

            foreach ($stored as $key => $value) {
                SystemSetting::query()->updateOrCreate(
                    ['key' => $key],
                    ['name' => 'Apaczka: '.str_replace(['apaczka.', '_'], ['', ' '], $key), 'value' => $value, 'description' => 'Managed by the Apaczka settings page (core45/coreshop-apaczka).'],
                );
            }
        });

        self::flushCache();

        $current = config('system-settings');
        $current = array_diff_key(is_array($current) ? $current : [], array_flip($removed));
        config(['system-settings' => [...$current, ...$stored]]);
    }

    /**
     * Drops the cached system_settings rows after a write: SystemSettingsDBServiceProvider caches
     * every row under this key, and the next request loads them again.
     */
    public static function flushCache(): void
    {
        Cache::forget(self::SYSTEM_SETTINGS_CACHE_KEY);
    }

    private function senderDefault(string $field): string
    {
        return $field === 'country_code' ? self::DEFAULT_COUNTRY : '';
    }

    private function parcelValue(string $key): int
    {
        return self::positiveInt($this->stored($key)) ?? self::DEFAULT_PARCEL[$key];
    }

    private static function configuredCodMax(): int
    {
        return (int) config('apaczka.cod.max_amount');
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (!is_numeric($value) || (int) $value <= 0) {
            return null;
        }

        return (int) $value;
    }
}
