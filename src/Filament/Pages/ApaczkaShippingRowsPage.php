<?php

declare(strict_types=1);

namespace Core45\Apaczka\Filament\Pages;

use App\Models\Shipping;
use App\Models\SystemSetting;
use BackedEnum;
use Core45\Apaczka\Models\ApaczkaShippingRow;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * The shipping rows bound to Apaczka handlers, each with its markup on top of the live price:
 * a fixed amount (shown and entered as a decimal of the main currency) and a percentage.
 * Guarded by Update:SystemSetting; the edit action authorizes explicitly.
 */
final class ApaczkaShippingRowsPage extends Page implements HasTable
{
    use InteractsWithTable;

    public const float MAX_PERCENT = 999.99;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static ?string $slug = 'apaczka-shipping-rows';

    protected static ?int $navigationSort = 121;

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
        return __('apaczka::settings.rows.navigation_label');
    }

    public function getTitle(): string
    {
        return __('apaczka::settings.rows.title');
    }

    public function getSubheading(): string
    {
        return __('apaczka::settings.rows.subheading');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => Shipping::query()
                ->whereRaw("handler LIKE ? ESCAPE '!'", ['apaczka!_%']))
            ->columns([
                TextColumn::make('name')
                    ->label(__('apaczka::settings.rows.columns.name'))
                    ->state(fn (Shipping $record): ?string => $record->name),
                TextColumn::make('handler')
                    ->label(__('apaczka::settings.rows.columns.handler'))
                    ->searchable(),
                TextColumn::make('markup_fixed')
                    ->label(__('apaczka::settings.rows.columns.markup_fixed'))
                    ->state(fn (Shipping $record): string => self::formatMinor($this->markupFor($record)->markup_fixed ?? 0)),
                TextColumn::make('markup_percent')
                    ->label(__('apaczka::settings.rows.columns.markup_percent'))
                    ->state(fn (Shipping $record): string => number_format((float) ($this->markupFor($record)->markup_percent ?? 0), 2, ',', ' ').' %'),
            ])
            ->recordActions([
                Action::make('edit')
                    ->label(__('apaczka::settings.rows.edit'))
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->authorize(static fn (): bool => self::canAccess())
                    ->fillForm(fn (Shipping $record): array => [
                        'markup_fixed' => self::formatMinor($this->markupFor($record)->markup_fixed ?? 0),
                        'markup_percent' => number_format((float) ($this->markupFor($record)->markup_percent ?? 0), 2, '.', ''),
                    ])
                    ->schema([
                        TextInput::make('markup_fixed')
                            ->label(__('apaczka::settings.rows.fields.markup_fixed'))
                            ->helperText(__('apaczka::settings.rows.help.markup_fixed'))
                            ->required()
                            ->regex('/^\d[\d ]*(?:[.,]\d{1,2})?$/')
                            ->validationMessages(['regex' => __('apaczka::settings.rows.validation.markup_fixed')])
                            ->suffix(self::mainCurrencyCode()),
                        TextInput::make('markup_percent')
                            ->label(__('apaczka::settings.rows.fields.markup_percent'))
                            ->helperText(__('apaczka::settings.rows.help.markup_percent'))
                            ->required()
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(self::MAX_PERCENT)
                            ->step(0.01)
                            ->suffix('%'),
                    ])
                    ->action(function (array $data, Shipping $record): void {
                        abort_unless(self::canAccess(), 403);

                        ApaczkaShippingRow::query()->updateOrCreate(
                            ['shipping_id' => $record->id],
                            [
                                'markup_fixed' => self::parseMinor((string) $data['markup_fixed']),
                                'markup_percent' => number_format((float) $data['markup_percent'], 2, '.', ''),
                            ],
                        );

                        Notification::make()->title(__('apaczka::settings.rows.saved'))->success()->send();
                    }),
            ])
            ->paginated(false);
    }

    private function markupFor(Shipping $shipping): ?ApaczkaShippingRow
    {
        return ApaczkaShippingRow::query()->where('shipping_id', $shipping->id)->first();
    }

    private static function formatMinor(int $minor): string
    {
        return number_format($minor / 100, 2, ',', ' ');
    }

    /**
     * "1 234,56" or "1234.5" in the main currency to minor units.
     */
    private static function parseMinor(string $value): int
    {
        return (int) round(((float) str_replace([' ', ','], ['', '.'], trim($value))) * 100);
    }

    private static function mainCurrencyCode(): string
    {
        return (string) config('money.defaultCurrency', 'EUR');
    }
}
