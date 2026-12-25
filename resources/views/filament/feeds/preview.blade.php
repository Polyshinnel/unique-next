@php($result = $getLivewire()->feedPreview)
<div class="space-y-3">
    <x-filament::button type="button" wire:click="previewFeed" wire:loading.attr="disabled" wire:target="previewFeed">
        Сформировать пример
    </x-filament::button>
    @if (isset($result['matching']))
        <p class="text-sm" role="status">Подходят: {{ $result['matching'] }}. К выгрузке: {{ $result['selected'] }}. В примере: {{ $result['count'] }}.</p>
    @endif
    @if (!empty($result['errors']))
        <ul class="space-y-1 text-sm text-danger-600" role="alert">
            @foreach ($result['errors'] as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif
    @if (isset($result['xml']))
        <div x-data="{ copyStatus: '' }" class="space-y-2">
            <x-filament::button type="button" color="gray"
                x-on:click="try {
                    await navigator.clipboard.writeText($refs.xml.value);
                    copyStatus = 'Скопировано';
                } catch {
                    $refs.xml.select();
                    copyStatus = 'Текст выделен. Нажмите Ctrl+C или ⌘C.';
                }">
                Копировать XML
            </x-filament::button>
            <span x-text="copyStatus" role="status" class="text-sm"></span>
            <x-filament::input.wrapper>
                <textarea x-ref="xml" readonly rows="18" aria-label="Сформированный XML"
                    class="fi-input block w-full resize-y font-mono text-sm">{{ $result['xml'] }}</textarea>
            </x-filament::input.wrapper>
        </div>
    @endif
</div>
