<div class="space-y-2">
    <x-filament::button type="button" color="gray" wire:click="countFeedAssortment" wire:loading.attr="disabled" wire:target="countFeedAssortment">
        Подсчитать объявления
    </x-filament::button>
    @if (isset($getLivewire()->feedCount['matching']))
        <p class="text-sm" role="status">Подходят: {{ $getLivewire()->feedCount['matching'] }}. К выгрузке: {{ $getLivewire()->feedCount['selected'] }}.</p>
    @endif
    @if (isset($getLivewire()->feedCount['errors']))
        <ul class="text-sm text-danger-600" role="alert">
            @foreach ($getLivewire()->feedCount['errors'] as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif
</div>
