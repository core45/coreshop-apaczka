<?php

declare(strict_types=1);

namespace Core45\Apaczka\Filament\Pages;

use BackedEnum;
use Carbon\CarbonImmutable;
use Core45\Apaczka\Api\ApaczkaClient;
use Core45\Apaczka\Api\ApaczkaException;
use Core45\Apaczka\Handlers\ApaczkaServiceHandler;
use Core45\Apaczka\Shipments\SendRecovery;
use Core45\Shipping\Contracts\ProvidesOperatorMessage;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The outbound Apaczka shipments of every order. Selected parcels get one handover protocol
 * (turn_in/), the document the courier signs when taking them over. A row whose order_send/
 * ended without an answer (D6) is resolved here: adopt the Apaczka order found in the Apaczka
 * panel, or confirm that none exists (SendRecovery, also apaczka:resolve-send).
 *
 * Visible to staff who may view shipments; each row action re-checks the update ability on the
 * shipment's order, and the protocol (it lists the receivers) the label ability on each parcel.
 */
final class ApaczkaShipmentsPage extends Page implements HasTable
{
    use InteractsWithTable;

    /** The most parcels one handover protocol covers. */
    public const int MAX_HANDOVER_SHIPMENTS = 100;

    /** The protocol file is named after the day the courier takes the parcels, in Poland. */
    private const string PROTOCOL_TIMEZONE = 'Europe/Warsaw';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static ?string $slug = 'apaczka-shipments';

    protected static ?int $navigationSort = 122;

    public static function canAccess(): bool
    {
        return Gate::allows('viewAny', Shipment::class);
    }

    public static function getNavigationGroup(): ?string
    {
        $group = config('apaczka.filament.navigation_group');

        return is_string($group) && $group !== '' ? $group : null;
    }

    public static function getNavigationLabel(): string
    {
        return __('apaczka::shipments.page.navigation_label');
    }

    public function getTitle(): string
    {
        return __('apaczka::shipments.page.title');
    }

    public function getSubheading(): string
    {
        return __('apaczka::shipments.page.subheading');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => Shipment::query()
                ->with('order')
                ->whereRaw("handler LIKE ? ESCAPE '!'", ['apaczka!_%'])
                ->where('is_return', false))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('order.uuid')
                    ->label(__('apaczka::shipments.page.columns.order'))
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('reference')
                    ->label(__('apaczka::shipments.page.columns.reference'))
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('external_id')
                    ->label(__('apaczka::shipments.page.columns.external_id'))
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('tracking_number')
                    ->label(__('apaczka::shipments.page.columns.tracking_number'))
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('status')
                    ->label(__('apaczka::shipments.page.columns.status'))
                    ->badge(),
                TextColumn::make('error')
                    ->label(__('apaczka::shipments.page.columns.error'))
                    ->placeholder('-')
                    ->wrap()
                    ->limit(200),
                TextColumn::make('created_at')
                    ->label(__('apaczka::shipments.page.columns.created_at'))
                    ->dateTime('d.m.Y H:i'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('apaczka::shipments.page.columns.status'))
                    ->options(ShipmentStatus::class),
            ])
            ->recordActions([
                Action::make('adoptApaczkaOrder')
                    ->label(__('apaczka::shipments.recovery.adopt'))
                    ->icon(Heroicon::OutlinedLink)
                    ->color('warning')
                    ->visible(fn (Shipment $record): bool => SendRecovery::hasUnknownOutcome($record))
                    ->authorize(fn (Shipment $record): bool => Gate::allows('update', $record))
                    ->modalDescription(fn (Shipment $record): string => __('apaczka::shipments.recovery.adopt_description', ['reference' => (string) $record->reference]))
                    ->fillForm(fn (Shipment $record): array => ['order_id' => SendRecovery::knownOrderId($record)])
                    ->schema([
                        TextInput::make('order_id')
                            ->label(__('apaczka::shipments.recovery.order_id'))
                            ->helperText(fn (Shipment $record): ?string => SendRecovery::knownOrderId($record) !== null
                                ? (string) __('apaczka::shipments.recovery.adopt_recorded', ['id' => (string) SendRecovery::knownOrderId($record)])
                                : null)
                            ->required(fn (Shipment $record): bool => SendRecovery::knownOrderId($record) === null)
                            ->regex('/^\d+$/')
                            ->maxLength(20),
                    ])
                    ->action(function (array $data, Shipment $record): void {
                        abort_unless(Gate::allows('update', $record), 403);

                        $orderId = is_scalar($data['order_id'] ?? null) ? trim((string) $data['order_id']) : '';

                        if (!self::resolve($record, static fn (SendRecovery $recovery): Shipment => $recovery->adopt($record, $orderId !== '' ? $orderId : null))) {
                            return;
                        }

                        Notification::make()
                            ->title(__('apaczka::shipments.recovery.adopted', ['order' => (string) $record->external_id]))
                            ->success()
                            ->send();
                    }),
                Action::make('confirmNotSent')
                    ->label(__('apaczka::shipments.recovery.confirm_not_sent'))
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->visible(fn (Shipment $record): bool => SendRecovery::hasUnknownOutcome($record) && SendRecovery::knownOrderId($record) === null)
                    ->authorize(fn (Shipment $record): bool => Gate::allows('update', $record))
                    ->requiresConfirmation()
                    ->modalHeading(__('apaczka::shipments.recovery.confirm_heading'))
                    ->modalDescription(fn (Shipment $record): string => match (true) {
                        // Too soon after the send: explain when it opens; confirming is refused until then.
                        !SendRecovery::canConfirmNotSent($record) => __('apaczka::shipments.recovery.confirm_too_early', [
                            'reference' => (string) $record->reference,
                            'time' => self::attemptTime($record),
                            'available' => SendRecovery::localTime(SendRecovery::confirmNotSentAvailableAt($record)),
                        ]),
                        SendRecovery::isMarkedUnknown($record) => __('apaczka::shipments.recovery.confirm_unanswered', ['reference' => (string) $record->reference, 'time' => self::attemptTime($record)]),
                        default => __('apaczka::shipments.recovery.confirm_interrupted', ['reference' => (string) $record->reference, 'time' => self::attemptTime($record)]),
                    })
                    ->action(function (Shipment $record): void {
                        abort_unless(Gate::allows('update', $record), 403);

                        if (!self::resolve($record, static fn (SendRecovery $recovery): Shipment => $recovery->confirmNotSent($record))) {
                            return;
                        }

                        Notification::make()->title(__('apaczka::shipments.recovery.not_sent'))->success()->send();
                    }),
            ])
            ->checkIfRecordIsSelectableUsing(fn (Shipment $record): bool => self::canHandOver($record))
            ->toolbarActions([
                BulkAction::make('handoverProtocol')
                    ->label(__('apaczka::shipments.handover.action'))
                    ->icon(Heroicon::OutlinedDocumentText)
                    ->authorize(fn (): bool => Gate::allows('viewAny', Shipment::class))
                    ->action(fn (Collection $records): ?StreamedResponse => self::handoverProtocol($records))
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    /**
     * A parcel Apaczka has an order for, neither cancelled nor failed: turn_in/ refuses the whole
     * protocol for a cancelled order.
     */
    private static function canHandOver(Shipment $shipment): bool
    {
        return $shipment->external_id !== null
            && !$shipment->is_return
            && !in_array($shipment->status, [ShipmentStatus::Cancelled, ShipmentStatus::Failed], true);
    }

    /**
     * One turn_in/ call for the selected parcels, streamed and never stored. The selection is
     * checked again here: the row checkboxes are only the browser's side.
     *
     * @param  Collection<array-key, Model>  $records
     */
    private static function handoverProtocol(Collection $records): ?StreamedResponse
    {
        $shipments = $records
            ->filter(static fn (mixed $record): bool => $record instanceof Shipment && str_starts_with($record->handler, ApaczkaServiceHandler::KEY_PREFIX) && self::canHandOver($record))
            ->sortBy('id')
            ->values();

        if ($shipments->isEmpty()) {
            self::notifyFailure(__('apaczka::shipments.handover.failed'), __('apaczka::shipments.handover.none'));

            return null;
        }

        if ($shipments->count() > self::MAX_HANDOVER_SHIPMENTS) {
            self::notifyFailure(__('apaczka::shipments.handover.failed'), __('apaczka::shipments.handover.too_many', ['max' => self::MAX_HANDOVER_SHIPMENTS]));

            return null;
        }

        if ($shipments->contains(static fn (Shipment $shipment): bool => Gate::denies('downloadLabel', $shipment))) {
            self::notifyFailure(__('apaczka::shipments.handover.failed'), __('apaczka::shipments.handover.forbidden'));

            return null;
        }

        /** @var list<string> $orderIds */
        $orderIds = $shipments->map(static fn (Shipment $shipment): string => (string) $shipment->external_id)->all();

        try {
            $pdf = app(ApaczkaClient::class)->turnIn($orderIds);
        } catch (ApaczkaException $exception) {
            self::notifyFailure(__('apaczka::shipments.handover.failed'), $exception->getMessage());

            return null;
        } catch (Throwable $exception) {
            Log::error('Apaczka handover protocol failed.', ['exception' => $exception::class, 'message' => mb_substr($exception->getMessage(), 0, 500)]);
            self::notifyFailure(__('apaczka::shipments.handover.failed'), __('apaczka::shipments.handover.unexpected'));

            return null;
        }

        return response()->streamDownload(
            static function () use ($pdf): void {
                echo $pdf;
            },
            'apaczka-turn-in-'.now(self::PROTOCOL_TIMEZONE)->format('Y-m-d').'.pdf',
            ['Content-Type' => 'application/pdf', 'Cache-Control' => 'no-store'],
        );
    }

    /**
     * Runs one SendRecovery decision for the row. A refusal or failure is shown as a danger
     * notification and returns false.
     *
     * @param  callable(SendRecovery): Shipment  $decision
     */
    private static function resolve(Shipment $record, callable $decision): bool
    {
        try {
            $decision(app(SendRecovery::class));
        } catch (ShipmentOperationFailed $exception) {
            self::notifyFailure(__('apaczka::shipments.recovery.failed'), $exception->getMessage());

            return false;
        } catch (Throwable $exception) {
            Log::error('Apaczka shipment could not be resolved from the panel.', ['shipment' => $record->id, 'exception' => $exception::class, 'message' => mb_substr($exception->getMessage(), 0, 500)]);
            // An exception that says what the owner should do (ApaczkaSendOutcomeUnknown) is shown as is.
            self::notifyFailure(
                __('apaczka::shipments.recovery.failed'),
                $exception instanceof ProvidesOperatorMessage ? $exception->operatorMessage() : __('apaczka::shipments.recovery.unexpected'),
            );

            return false;
        }

        return true;
    }

    private static function attemptTime(Shipment $shipment): string
    {
        $attemptedAt = SendRecovery::attemptedAt($shipment);

        try {
            return $attemptedAt === null ? '-' : CarbonImmutable::parse($attemptedAt)->setTimezone((string) config('app.timezone'))->format('d.m.Y H:i');
        } catch (Throwable) {
            return '-';
        }
    }

    private static function notifyFailure(string $title, string $message): void
    {
        Notification::make()
            ->title($title)
            ->body($message)
            ->danger()
            ->persistent()
            ->send();
    }
}
