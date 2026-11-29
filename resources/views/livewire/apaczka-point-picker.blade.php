<div
    data-cod-only="{{ $cashOnDelivery ? '1' : '0' }}"
    x-data="{
        map: null,
        builtForCod: null,
        missing: @js($scriptUrl === null),
        open() {
            if (typeof ApaczkaMap === 'undefined') { this.missing = true; return; }
            this.missing = false;
            const cod = Boolean($wire.cashOnDelivery);
            if (this.map === null || this.builtForCod !== cod) {
                const criteria = [{ field: 'services_receiver', operator: 'eq', value: true }];
                if (cod) { criteria.push({ field: 'services_cod', operator: 'eq', value: true }); }
                this.builtForCod = cod;
                this.map = new ApaczkaMap({
                    app_id: @js($appId),
                    countryCode: 'PL',
                    criteria: criteria,
                    filterServicesCod: cod,
                    onChange: (record) => { if (record) { $wire.selectPoint(record.foreign_access_point_id); } },
                });
                @if($supplier !== null)
                this.map.setFilterSupplierAllowed([@js($supplier)]);
                @endif
            }
            this.map.show({});
        },
    }"
>
    @if($scriptUrl !== null)
        @assets
            <script src="{{ $scriptUrl }}" defer></script>
        @endassets
    @endif

    <div wire:ignore>
        <button type="button" x-on:click="open()" class="w-full px-4 py-2 theme-border theme-rounded theme-bg-2">
            {{ __('apaczka::messages.picker.choose') }}
        </button>
    </div>

    <p x-show="missing" x-cloak class="mt-2 text-sm text-red-600" role="alert">{{ __('apaczka::messages.picker.map_unavailable') }}</p>

    @if($selectedLabel !== null)
        <div class="mt-2 flex items-center justify-between">
            <span>{{ $selectedLabel }}</span>
            <button type="button" wire:click="clearSelection" class="hover:text-red-600" aria-label="{{ __('apaczka::messages.picker.clear') }}">&times;</button>
        </div>
    @endif

    @if($notice !== null)
        <p class="mt-2 text-sm text-red-600" role="alert">{{ $notice }}</p>
    @endif
</div>
