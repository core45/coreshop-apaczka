<?php

declare(strict_types=1);

namespace Core45\Apaczka\Filament\Pages;

use App\Models\SystemSetting;
use BackedEnum;
use Closure;
use Core45\Apaczka\Enums\LabelFormat;
use Core45\Apaczka\Enums\PickupType;
use Core45\Apaczka\Models\ApaczkaService;
use Core45\Apaczka\Settings\ApaczkaSettings;
use Core45\Apaczka\Support\BankAccount;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The per-client Apaczka values: sender, default pickup, default parcel, COD bank account and
 * ceilings, label format. Stored in system_settings (apaczka.* keys) with defaults; only values
 * that differ from the default are stored (ApaczkaSettings::save()). The credentials stay in
 * .env: this page only shows whether they are set, never their values.
 *
 * Guarded like ManageSettings: the SystemSetting update ability (Update:SystemSetting),
 * checked again inside save().
 *
 * @property Schema $form
 */
final class ApaczkaSettingsPage extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static ?string $slug = 'apaczka-settings';

    protected static ?int $navigationSort = 120;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return Gate::allows('update', new SystemSetting);
    }

    public static function getNavigationGroup(): ?string
    {
        $group = config('apaczka.filament.navigation_group');

        return is_string($group) && $group !== '' ? $group : null;
    }

    public static function getNavigationLabel(): string
    {
        return __('apaczka::settings.navigation_label');
    }

    public function getTitle(): string
    {
        return __('apaczka::settings.title');
    }

    public function getSubheading(): string
    {
        return __('apaczka::settings.subheading');
    }

    public function mount(): void
    {
        $this->form->fill($this->currentState());
    }

    /**
     * @return array<string, mixed>
     */
    public function currentState(): array
    {
        $settings = app(ApaczkaSettings::class);
        $parcel = $settings->parcelDefaults();
        $state = [
            'pickup_type' => $settings->pickupType()->value,
            'parcel_length_mm' => $parcel->lengthMm,
            'parcel_width_mm' => $parcel->widthMm,
            'parcel_height_mm' => $parcel->heightMm,
            'parcel_weight_g' => $parcel->weightGrams,
            'cod_bankaccount_id' => $settings->stored(ApaczkaSettings::COD_BANKACCOUNT_ID),
            'cod_bankaccount' => $settings->stored(ApaczkaSettings::COD_BANKACCOUNT),
            'label_format' => $settings->labelFormat()->value,
        ];

        foreach ($settings->sender() as $field => $value) {
            $state['sender_'.$field] = $value;
        }

        foreach ($this->codServices() as $service) {
            $state['cod_max_'.$service->service_id] = number_format($settings->codMaxAmount($service->service_id) / 100, 2, '.', '');
        }

        return $state;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('apaczka::settings.sections.connection'))
                    ->schema([
                        TextEntry::make('credentials_status')
                            ->label(__('apaczka::settings.fields.credentials'))
                            ->state(fn (): string => self::credentialsAreSet()
                                ? __('apaczka::settings.credentials.set')
                                : __('apaczka::settings.credentials.not_set'))
                            ->helperText(__('apaczka::settings.help.credentials')),
                        TextEntry::make('environment')
                            ->label(__('apaczka::settings.fields.environment'))
                            ->state(fn (): string => config('apaczka.sandbox')
                                ? __('apaczka::settings.environment.sandbox')
                                : __('apaczka::settings.environment.production')),
                    ]),
                Section::make(__('apaczka::settings.sections.sender'))
                    ->description(__('apaczka::settings.help.sender'))
                    ->columns(2)
                    ->schema($this->senderFields()),
                Section::make(__('apaczka::settings.sections.sending'))
                    ->columns(2)
                    ->schema([
                        Select::make('pickup_type')
                            ->label(__('apaczka::settings.fields.pickup_type'))
                            ->hint(fn (): string => $this->sourceHint('pickup_type'))
                            ->helperText(__('apaczka::settings.help.pickup_type'))
                            ->options(PickupType::options())
                            ->required(),
                        Select::make('label_format')
                            ->visible(fn (): bool => count(LabelFormat::options()) > 1)
                            ->label(__('apaczka::settings.fields.label_format'))
                            ->hint(fn (): string => $this->sourceHint('label_format'))
                            ->options(LabelFormat::options())
                            ->required(),
                        ...$this->parcelFields(),
                    ]),
                Section::make(__('apaczka::settings.sections.cod'))
                    ->description(__('apaczka::settings.help.cod'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('cod_bankaccount_id')
                            ->label(__('apaczka::settings.fields.cod_bankaccount_id'))
                            ->hint(fn (): string => $this->sourceHint('cod_bankaccount_id'))
                            ->helperText(__('apaczka::settings.help.cod_bankaccount_id'))
                            ->maxLength(50),
                        TextInput::make('cod_bankaccount')
                            ->label(__('apaczka::settings.fields.cod_bankaccount'))
                            ->hint(fn (): string => $this->sourceHint('cod_bankaccount'))
                            ->helperText(__('apaczka::settings.help.cod_bankaccount'))
                            ->maxLength(40)
                            ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                                if (is_string($value) && trim($value) !== '' && BankAccount::normalize($value) === null) {
                                    $fail(__('apaczka::settings.validation.cod_bankaccount'));
                                }
                            }),
                        ...$this->codMaxFields(),
                    ]),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')
                            ->label(__('apaczka::settings.save'))
                            ->submit('save'),
                    ]),
                ]),
        ]);
    }

    public function save(): void
    {
        abort_unless(self::canAccess(), 403);

        $data = $this->form->getState();
        $values = [
            ApaczkaSettings::PICKUP_TYPE => self::string($data['pickup_type'] ?? null),
            ApaczkaSettings::LABEL_FORMAT => self::string($data['label_format'] ?? null),
            ApaczkaSettings::COD_BANKACCOUNT_ID => self::string($data['cod_bankaccount_id'] ?? null),
            ApaczkaSettings::COD_BANKACCOUNT => strtoupper(str_replace(' ', '', self::string($data['cod_bankaccount'] ?? null))),
            ApaczkaSettings::PARCEL_LENGTH_MM => self::string($data['parcel_length_mm'] ?? null),
            ApaczkaSettings::PARCEL_WIDTH_MM => self::string($data['parcel_width_mm'] ?? null),
            ApaczkaSettings::PARCEL_HEIGHT_MM => self::string($data['parcel_height_mm'] ?? null),
            ApaczkaSettings::PARCEL_WEIGHT_G => self::string($data['parcel_weight_g'] ?? null),
        ];

        foreach (ApaczkaSettings::SENDER_FIELDS as $field) {
            $values[ApaczkaSettings::SENDER_PREFIX.$field] = self::string($data['sender_'.$field] ?? null);
        }

        foreach ($this->codServices() as $service) {
            $values[ApaczkaSettings::COD_MAX_PREFIX.$service->service_id] = self::minor($data['cod_max_'.$service->service_id] ?? null);
        }

        app(ApaczkaSettings::class)->save($values);

        Notification::make()->title(__('apaczka::settings.saved'))->success()->send();
    }

    /**
     * "Default" while the field's setting has no stored row, "Set on this page" otherwise.
     */
    public function sourceHint(string $field): string
    {
        $key = self::settingKeys()[$field] ?? null;

        return $key !== null && app(ApaczkaSettings::class)->stored($key) !== null
            ? __('apaczka::settings.hint.stored')
            : __('apaczka::settings.hint.default');
    }

    /**
     * Form field => system_settings key.
     *
     * @return array<string, string>
     */
    private static function settingKeys(): array
    {
        $keys = [
            'pickup_type' => ApaczkaSettings::PICKUP_TYPE,
            'label_format' => ApaczkaSettings::LABEL_FORMAT,
            'cod_bankaccount_id' => ApaczkaSettings::COD_BANKACCOUNT_ID,
            'cod_bankaccount' => ApaczkaSettings::COD_BANKACCOUNT,
            'parcel_length_mm' => ApaczkaSettings::PARCEL_LENGTH_MM,
            'parcel_width_mm' => ApaczkaSettings::PARCEL_WIDTH_MM,
            'parcel_height_mm' => ApaczkaSettings::PARCEL_HEIGHT_MM,
            'parcel_weight_g' => ApaczkaSettings::PARCEL_WEIGHT_G,
        ];

        foreach (ApaczkaSettings::SENDER_FIELDS as $field) {
            $keys['sender_'.$field] = ApaczkaSettings::SENDER_PREFIX.$field;
        }

        return $keys;
    }

    /**
     * @return list<TextInput>
     */
    private function senderFields(): array
    {
        $inputs = [];

        foreach (ApaczkaSettings::SENDER_FIELDS as $field) {
            $input = TextInput::make('sender_'.$field)
                ->label(__('apaczka::settings.fields.sender_'.$field))
                ->hint(fn (): string => $this->sourceHint('sender_'.$field))
                ->maxLength(255);

            $inputs[] = match ($field) {
                'country_code' => $input->required()->length(2)->placeholder('PL'),
                'phone' => $input->tel(),
                'email' => $input->email(),
                default => $input,
            };
        }

        return $inputs;
    }

    /**
     * @return list<TextInput>
     */
    private function parcelFields(): array
    {
        $inputs = [];

        foreach (['parcel_length_mm', 'parcel_width_mm', 'parcel_height_mm', 'parcel_weight_g'] as $field) {
            $inputs[] = TextInput::make($field)
                ->label(__('apaczka::settings.fields.'.$field))
                ->hint(fn (): string => $this->sourceHint($field))
                ->integer()
                ->minValue(1)
                ->required();
        }

        return $inputs;
    }

    /**
     * @return list<TextInput>
     */
    private function codMaxFields(): array
    {
        $inputs = [];

        foreach ($this->codServices() as $service) {
            $inputs[] = TextInput::make('cod_max_'.$service->service_id)
                ->label(__('apaczka::settings.fields.cod_max', ['service' => $service->name]))
                ->numeric()
                ->minValue(0.01)
                ->step(0.01)
                ->suffix('PLN');
        }

        return $inputs;
    }

    /**
     * @return Collection<int, ApaczkaService>
     */
    private function codServices(): Collection
    {
        return ApaczkaService::query()->where('active', true)->where('cod_capable', true)->orderBy('name')->get();
    }

    private static function credentialsAreSet(): bool
    {
        return self::string(config('apaczka.app_id')) !== '' && self::string(config('apaczka.app_secret')) !== '';
    }

    private static function string(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private static function minor(mixed $value): string
    {
        if (is_string($value)) {
            $value = str_replace([' ', ','], ['', '.'], trim($value));
        }

        if (!is_numeric($value) || (float) $value <= 0) {
            return '';
        }

        return (string) (int) round(((float) $value) * 100);
    }
}
