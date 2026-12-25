<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div x-data="{ selected: $wire.$entangle(@js($getStatePath())), init() { if (!Array.isArray(this.selected)) this.selected = []; } }" class="space-y-2">
        <div class="overflow-x-auto">
            <table class="text-sm">
                <thead>
                    <tr>
                        <td></td>
                        @foreach (range(1, 5) as $liquidity)
                            <th scope="col" class="px-3 py-1">L{{ $liquidity }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach (range(1, 5) as $margin)
                        <tr>
                            <th scope="row" class="px-3 py-1">M{{ $margin }}</th>
                            @foreach (range(1, 5) as $liquidity)
                                <td class="px-3 py-1">
                                    <x-filament::input.checkbox x-model="selected"
                                        value="M{{ $margin }}:L{{ $liquidity }}"
                                        aria-label="M{{ $margin }} / L{{ $liquidity }}" />
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <x-filament::button type="button" color="gray" size="sm"
            x-on:click="selected = @js(\App\Domain\Feed\Services\FeedConfiguration::matrix())">
            Выбрать все
        </x-filament::button>
        <x-filament::button type="button" color="gray" size="sm" x-on:click="selected = []">
            Сбросить
        </x-filament::button>
        <p class="text-sm text-gray-500">Пустой выбор отключает фильтр M/L.</p>
    </div>
</x-dynamic-component>
