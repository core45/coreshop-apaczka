@assets
    <script src="{{ $scriptUrl }}" defer></script>
@endassets

<div
    data-cod-only="{{ $cashOnDelivery ? '1' : '0' }}"
    x-data="{
        map: null,
        open() {
            if (typeof ApaczkaMap === 'undefined') { return; }
            if (this.map === null) {
                this.map = new ApaczkaMap({
                    app_id: @js($appId),
                    countryCode: 'PL',
                    criteria: @js($criteria),
                    onChange: (record) => { if (record) { $wire.selectPoint(record.foreign_access_point_id); } },
                });
                @if($supplier !== null)
                this.map.setFilterSupplierAllowed([@js($supplier)]);
                @endif
            }
            this.map.show();
        },
    }"
>
    <div wire:ignore>
        <button type="button" x-on:click="open()" class="w-full px-4 py-2 theme-border theme-rounded theme-bg-2">
            {{ __('apaczka::messages.picker.choose') }}
        </button>
    </div>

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
