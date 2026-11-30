<?php

declare(strict_types=1);

use Core45\Apaczka\Filament\Pages\ApaczkaShipmentsPage;
use Core45\Apaczka\Shipments\SendRecovery;
use Core45\Apaczka\Tests\Support\ApaczkaTesting;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\ShipmentService;
use Core45\Shipping\Tests\Support\ShipmentTesting;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function (): void {
    ApaczkaTesting::configure();
    Carbon::setTestNow('2026-12-01 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function handoverTestShipment(array $attributes = []): Shipment
{
    return Shipment::factory()->create(['order_id' => ShipmentTesting::lockerOrder('apaczka_21')->id, 'handler' => 'apaczka_21', ...$attributes]);
}

/**
 * An Apaczka row whose order_send/ ended without an answer; $answerLost false leaves only the
 * attempt (the process died mid-call), which counts once STUCK_AFTER_MINUTES have passed.
 */
function handoverTestUnknownOutcome(bool $answerLost = true): Shipment
{
    $shipment = handoverTestShipment(['external_id' => null]);
    $attempt = SendRecovery::claimAttempt($shipment);

    if ($answerLost) {
        SendRecovery::markOutcomeUnknown($shipment, $attempt);
    }

    return $shipment;
}

/**
 * The token of the row's open send attempt.
 */
function handoverTestAttempt(Shipment $shipment): string
{
    return (string) $shipment->meta[SendRecovery::META][SendRecovery::ATTEMPT];
}

/**
 * The danger notification a refused handover protocol shows.
 */
function handoverTestRefusal(string $body): Notification
{
    return Notification::make()->title(__('apaczka::shipments.handover.failed'))->body($body)->danger()->persistent();
}

/**
 * @return list<mixed>
 */
function handoverTestSentOrderIds(): array
{
    $requests = Http::recorded(static fn (Request $request): bool => str_ends_with($request->url(), '/turn_in/'));

    return $requests->map(static fn (array $pair): mixed => json_decode((string) $pair[0]['request'], true, 512, JSON_THROW_ON_ERROR)['order_ids'] ?? null)->values()->all();
}

it('streams one handover protocol PDF for the selected shipments', function (): void {
    // 00:30 on 2 December in Poland: the protocol is named after the Polish date.
    Carbon::setTestNow('2026-12-01 23:30:00');
    Http::fake([ApaczkaTesting::url('turn_in/') => Http::response(['status' => 200, 'message' => '', 'response' => ['turn_in' => base64_encode('%PDF-1.4 turn in')]])]);
    $this->actingAs(ShipmentTesting::staff());
    $first = handoverTestShipment(['external_id' => '9001']);
    $second = handoverTestShipment(['external_id' => '9002']);
    $cancelled = handoverTestShipment(['external_id' => '9003', 'status' => ShipmentStatus::Cancelled]);
    $unsent = handoverTestUnknownOutcome();
    $return = handoverTestShipment(['external_id' => '9004', 'is_return' => true]);
    $inpost = handoverTestShipment(['external_id' => '9005', 'handler' => 'inpost_locker']);
    $lookalike = handoverTestShipment(['external_id' => '9006', 'handler' => 'apaczkaX21']);

    Livewire::test(ApaczkaShipmentsPage::class)
        ->assertCanSeeTableRecords([$first, $second, $cancelled, $unsent])
        ->assertCanNotSeeTableRecords([$return, $inpost, $lookalike])
        ->selectTableRecords([$second, $first, $cancelled, $unsent])
        ->callAction(TestAction::make('handoverProtocol')->table()->bulk())
        ->assertFileDownloaded('apaczka-turn-in-2026-12-02.pdf', '%PDF-1.4 turn in', 'application/pdf');

    expect(handoverTestSentOrderIds())->toBe([[9001, 9002]]);
});

it('hides the page without shipment access', function (): void {
    $this->actingAs(ShipmentTesting::staff(['ViewAny:Product']));

    Livewire::test(ApaczkaShipmentsPage::class)->assertForbidden();

    $this->actingAs(ShipmentTesting::staff(['ViewAny:Order']));

    Livewire::test(ApaczkaShipmentsPage::class)->assertSuccessful();
});

it('reports an Apaczka refusal as a notification', function (): void {
    Http::fake([ApaczkaTesting::url('turn_in/') => Http::response(['status' => 400, 'message' => 'Order 9001 cannot be turned in', 'response' => null])]);
    $this->actingAs(ShipmentTesting::staff());
    $shipment = handoverTestShipment(['external_id' => '9001']);

    Livewire::test(ApaczkaShipmentsPage::class)
        ->selectTableRecords([$shipment])
        ->callAction(TestAction::make('handoverProtocol')->table()->bulk())
        ->assertNotified(handoverTestRefusal('Order 9001 cannot be turned in'))
        ->assertNoFileDownloaded();

    expect(handoverTestSentOrderIds())->toBe([[9001]]);
});

it('refuses a handover protocol for more than 100 shipments or for a parcel the user may not print', function (): void {
    Http::fake();
    $order = ShipmentTesting::lockerOrder('apaczka_21');
    $shipments = collect(range(1, ApaczkaShipmentsPage::MAX_HANDOVER_SHIPMENTS + 1))
        ->map(static fn (int $index): Shipment => Shipment::factory()->for($order)->create(['handler' => 'apaczka_21', 'line_key' => 'line-'.$index, 'external_id' => (string) (9000 + $index)]));
    $this->actingAs(ShipmentTesting::staff());

    Livewire::test(ApaczkaShipmentsPage::class)
        ->selectTableRecords($shipments->all())
        ->callAction(TestAction::make('handoverProtocol')->table()->bulk())
        ->assertNotified(handoverTestRefusal(__('apaczka::shipments.handover.too_many', ['max' => ApaczkaShipmentsPage::MAX_HANDOVER_SHIPMENTS])))
        ->assertNoFileDownloaded();

    $this->actingAs(ShipmentTesting::staff(['ViewAny:Order', 'View:Order']));

    Livewire::test(ApaczkaShipmentsPage::class)
        ->selectTableRecords([$shipments->first()])
        ->callAction(TestAction::make('handoverProtocol')->table()->bulk())
        ->assertNotified(handoverTestRefusal(__('apaczka::shipments.handover.forbidden')))
        ->assertNoFileDownloaded();

    Http::assertNothingSent();
});

it('adopts or confirms not sent from the row actions, authorized per shipment', function (): void {
    $adoptable = handoverTestUnknownOutcome();
    $notSent = handoverTestUnknownOutcome();
    $interrupted = handoverTestUnknownOutcome(answerLost: false);
    $recorded = handoverTestUnknownOutcome();
    SendRecovery::recordSent($recorded, handoverTestAttempt($recorded), '9010', 'WB9010');
    $sent = handoverTestShipment(['external_id' => '9020']);
    Http::fake([ApaczkaTesting::url('order/9002/') => Http::response(['status' => 200, 'message' => '', 'response' => ['order' => [
        'id' => 9002, 'comment' => $adoptable->reference, 'waybill_number' => 'WB9002', 'status' => 'NEW',
    ]]])]);
    $this->travel(ShipmentService::STUCK_AFTER_MINUTES + 1)->minutes();

    // May view the orders, not update them.
    $this->actingAs(ShipmentTesting::staff(['ViewAny:Order', 'View:Order']));

    Livewire::test(ApaczkaShipmentsPage::class)
        ->assertActionHidden(TestAction::make('adoptApaczkaOrder')->table($adoptable))
        ->assertActionHidden(TestAction::make('confirmNotSent')->table($notSent));

    $this->actingAs(ShipmentTesting::staff());

    Livewire::test(ApaczkaShipmentsPage::class)
        ->assertActionHidden(TestAction::make('adoptApaczkaOrder')->table($sent))
        ->assertActionHidden(TestAction::make('confirmNotSent')->table($sent))
        // Apaczka answered with order 9010: it exists, so only adopting it is offered.
        ->assertActionHidden(TestAction::make('confirmNotSent')->table($recorded))
        ->assertActionVisible(TestAction::make('adoptApaczkaOrder')->table($recorded))
        ->mountAction(TestAction::make('adoptApaczkaOrder')->table($recorded))
        ->assertSchemaStateSet(['order_id' => '9010']);

    Livewire::test(ApaczkaShipmentsPage::class)
        ->mountAction(TestAction::make('confirmNotSent')->table($interrupted))
        ->assertMountedActionModalSee(__('apaczka::shipments.recovery.confirm_interrupted', ['reference' => $interrupted->reference, 'time' => '01.12.2026 10:00']));

    Livewire::test(ApaczkaShipmentsPage::class)
        ->callAction(TestAction::make('adoptApaczkaOrder')->table($adoptable), ['order_id' => '9002'])
        ->assertHasNoFormErrors()
        ->assertNotified(__('apaczka::shipments.recovery.adopted', ['order' => '9002']))
        ->callAction(TestAction::make('confirmNotSent')->table($notSent))
        ->assertNotified(__('apaczka::shipments.recovery.not_sent'));

    $adopted = $adoptable->fresh();
    $failed = $notSent->fresh();

    expect($adopted->external_id)->toBe('9002')
        ->and($adopted->tracking_number)->toBe('WB9002')
        ->and($adopted->meta)->not->toHaveKey(SendRecovery::META)
        ->and($failed->status)->toBe(ShipmentStatus::Failed)
        ->and($failed->active_key)->toBeNull()
        ->and($interrupted->fresh()->status)->toBe(ShipmentStatus::Created)
        ->and(Http::recorded(static fn (Request $request): bool => str_ends_with($request->url(), '/order_send/')))->toHaveCount(0);
});

it('shows a refused adoption as a notification and keeps the row waiting', function (): void {
    $shipment = handoverTestUnknownOutcome();
    Http::fake([ApaczkaTesting::url('order/9002/') => Http::response(['status' => 200, 'message' => '', 'response' => ['order' => [
        'id' => 9002, 'comment' => 'ANOTHER-ORDER', 'status' => 'NEW',
    ]]])]);
    $this->actingAs(ShipmentTesting::staff());

    Livewire::test(ApaczkaShipmentsPage::class)
        ->callAction(TestAction::make('adoptApaczkaOrder')->table($shipment), ['order_id' => '9002'])
        ->assertNotified(__('apaczka::shipments.recovery.failed'));

    expect($shipment->fresh()->external_id)->toBeNull()
        ->and(SendRecovery::hasUnknownOutcome($shipment->fresh()))->toBeTrue();
});

it('shows the operator message when the recorded order cannot be adopted now', function (): void {
    $shipment = handoverTestUnknownOutcome();
    SendRecovery::recordSent($shipment, handoverTestAttempt($shipment), '9010', 'WB9010');
    Http::fake([ApaczkaTesting::url('order/9010/') => static fn () => throw new RuntimeException('Unexpected client failure')]);
    $this->travel(ShipmentService::STUCK_AFTER_MINUTES + 1)->minutes();
    $this->actingAs(ShipmentTesting::staff());

    Livewire::test(ApaczkaShipmentsPage::class)
        ->callAction(TestAction::make('adoptApaczkaOrder')->table($shipment), ['order_id' => '9010'])
        ->assertNotified(Notification::make()
            ->title(__('apaczka::shipments.recovery.failed'))
            ->body(__('apaczka::shipments.errors.outcome_unknown', ['shipment' => $shipment->id]))
            ->danger()
            ->persistent());

    expect($shipment->fresh()->external_id)->toBeNull()
        ->and(SendRecovery::knownOrderId($shipment->fresh()))->toBe('9010');
});

it('explains and refuses "confirmed not sent" in the panel until the send attempt is old enough', function (): void {
    $shipment = handoverTestUnknownOutcome();
    $this->actingAs(ShipmentTesting::staff());

    Livewire::test(ApaczkaShipmentsPage::class)
        ->mountAction(TestAction::make('confirmNotSent')->table($shipment))
        ->assertMountedActionModalSee(__('apaczka::shipments.recovery.confirm_too_early', [
            'reference' => $shipment->reference,
            'time' => '01.12.2026 10:00',
            'available' => '01.12.2026 10:10',
        ]));

    Livewire::test(ApaczkaShipmentsPage::class)
        ->callAction(TestAction::make('confirmNotSent')->table($shipment))
        ->assertNotified(__('apaczka::shipments.recovery.failed'));

    expect($shipment->fresh()->status)->toBe(ShipmentStatus::Created)
        ->and(SendRecovery::hasUnknownOutcome($shipment->fresh()))->toBeTrue();
});
