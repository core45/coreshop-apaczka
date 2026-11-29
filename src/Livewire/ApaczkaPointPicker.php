<?php

declare(strict_types=1);

namespace Core45\Apaczka\Livewire;

use Core45\Apaczka\Handlers\ApaczkaServiceHandler;
use Core45\Shipping\Contracts\ShippingHandler;
use Core45\Shipping\ShippingHandlerRegistry;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Reactive;
use Livewire\Component;

/**
 * The Apaczka pickup point picker, mounted by the host from ApaczkaServiceHandler::pickerComponent().
 *
 * The official map widget runs in the browser and reports a foreign_access_point_id. That value is
 * never trusted: selectPoint() re-resolves it server-side through the handler (the synced points
 * table) and only then dispatches ShippingHandler::DELIVERY_POINT_SELECTED_EVENT with {handler, code}.
 */
final class ApaczkaPointPicker extends Component
{
    public const string NAME = 'apaczka-point-picker';

    /** Event a host may listen to when the customer clears the chosen point. */
    public const string CLEARED_EVENT = 'delivery-point-clear';

    private const int MAX_LOGGED_CODE_LENGTH = 64;

    /** Locked: the handler comes from the host mount, never from the browser. */
    #[Locked]
    public string $handler = '';

    /** Reactive: the host mounts the picker once, so a payment change must refresh it. */
    #[Reactive]
    public bool $cashOnDelivery = false;

    /** The label of the highlighted point; display state only. */
    public ?string $selectedLabel = null;

    public ?string $notice = null;

    /**
     * Null-safe: a code that does not resolve (tampered, or added since the nightly sync)
     * selects nothing, shows a notice and is logged.
     */
    public function selectPoint(mixed $code): void
    {
        $this->notice = null;
        $handler = $this->apaczkaHandler();

        if (!$handler instanceof ApaczkaServiceHandler || !is_string($code) || trim($code) === '') {
            return;
        }

        $point = $handler->resolvePoint($code);

        if ($point === null) {
            $this->selectedLabel = null;
            $this->notice = __('apaczka::messages.picker.point_unavailable');
            Log::warning('Apaczka picker: the selected point did not resolve.', [
                'handler' => $handler->key(),
                'code' => mb_substr(trim($code), 0, self::MAX_LOGGED_CODE_LENGTH),
            ]);

            return;
        }

        $this->selectedLabel = $point->label;
        $this->dispatch(ShippingHandler::DELIVERY_POINT_SELECTED_EVENT, handler: $handler->key(), code: $point->code);
    }

    public function clearSelection(): void
    {
        $this->selectedLabel = null;
        $this->notice = null;
        $this->dispatch(self::CLEARED_EVENT);
    }

    public function render(): View
    {
        $handler = $this->apaczkaHandler();
        $supplier = $handler?->service()->supplier;

        return view('apaczka::livewire.apaczka-point-picker', [
            'scriptUrl' => (string) config('apaczka.map.script_url'),
            'appId' => (string) config('apaczka.app_id'),
            'supplier' => $supplier === null ? null : (string) (config('apaczka.map.supplier_aliases')[$supplier] ?? $supplier),
            'criteria' => $this->criteria(),
        ]);
    }

    /**
     * Widget criteria: points that accept receivers, plus cash on delivery points while on-delivery
     * payment is selected.
     *
     * @return array<string, bool>
     */
    private function criteria(): array
    {
        return ['services_receiver' => true, ...($this->cashOnDelivery ? ['services_cod' => true] : [])];
    }

    private function apaczkaHandler(): ?ApaczkaServiceHandler
    {
        $handler = app(ShippingHandlerRegistry::class)->get($this->handler);

        return $handler instanceof ApaczkaServiceHandler ? $handler : null;
    }
}
