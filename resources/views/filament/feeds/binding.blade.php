<div class="space-y-2">
    <label class="block space-y-1 text-sm">
        <span>Источник значения</span>
        <x-filament::input.wrapper>
            <x-filament::input.select x-model="binding.source">
                <option value="" x-text="isAttribute ? 'Выберите источник' : 'Без текстового значения'"></option>
                <template x-for="(options, group) in sourceGroups[context(path)]" :key="group">
                    <optgroup :label="group">
                        <template x-for="(label, value) in options" :key="value">
                            <option :value="value" x-text="label" :selected="binding.source === value"></option>
                        </template>
                    </optgroup>
                </template>
            </x-filament::input.select>
        </x-filament::input.wrapper>
    </label>

    <div class="space-y-2" x-show="binding.source">
        <label class="block space-y-1 text-sm" x-show="binding.source === 'constant'">
            <span>Значение константы</span>
            <x-filament::input.wrapper>
                <textarea class="fi-input block w-full" x-model="binding.constant" maxlength="65535"></textarea>
            </x-filament::input.wrapper>
        </label>
        <label class="block space-y-1 text-sm">
            <span>Таблица соответствий</span>
            <x-filament::input.wrapper>
                <x-filament::input.select x-model="binding.map">
                    <option value="">Без преобразования</option>
                    <template x-for="table in tables" :key="table">
                        <option :value="table" x-text="table" :selected="binding.map === table"></option>
                    </template>
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
        <label class="flex items-center gap-2 text-sm">
            <x-filament::input.checkbox x-model="binding.required" />
            <span>Обязательное значение</span>
        </label>
        <label class="block space-y-1 text-sm">
            <span>Если значение отсутствует</span>
            <x-filament::input.wrapper>
                <x-filament::input.select x-model="binding.missing">
                    <option value="">Пропустить</option>
                    @foreach(\App\Domain\Feed\Services\FeedConfiguration::MISSING as $value => $label)
                        @if ($value !== 'omit')
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endif
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
        <label class="block space-y-1 text-sm" x-show="binding.missing === 'default'">
            <span>Значение по умолчанию</span>
            <x-filament::input.wrapper>
                <textarea class="fi-input block w-full" x-model="binding.default" maxlength="65535"></textarea>
            </x-filament::input.wrapper>
        </label>
        <label class="block space-y-1 text-sm">
            <span>Максимальная длина</span>
            <x-filament::input.wrapper>
                <x-filament::input type="number" min="1" max="65535" x-model.number="binding.max_length" />
            </x-filament::input.wrapper>
        </label>
        <label class="block space-y-1 text-sm">
            <span>Формат значения</span>
            <x-filament::input.wrapper>
                <x-filament::input.select x-model="binding.format">
                    <option value="">Как есть</option>
                    @foreach(\App\Domain\Feed\Services\FeedConfiguration::FORMATS as $value => $label)
                        @if ($value !== 'text')
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endif
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
        <div class="grid grid-cols-2 gap-2" x-show="binding.format === 'number'">
            <label class="block space-y-1 text-sm">
                <span>Десятичных знаков</span>
                <x-filament::input.wrapper>
                    <x-filament::input type="number" x-model.number="binding.decimals" min="0" max="12" placeholder="2" />
                </x-filament::input.wrapper>
            </label>
            <label class="block space-y-1 text-sm">
                <span>Разделитель</span>
                <x-filament::input.wrapper>
                    <x-filament::input.select x-model="binding.decimal_separator">
                        <option value="">Точка</option>
                        <option value="comma">Запятая</option>
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>
        </div>
        <label class="block space-y-1 text-sm" x-show="binding.format === 'date'">
            <span>Формат даты</span>
            <x-filament::input.wrapper>
                <x-filament::input type="text" x-model="binding.date_format" maxlength="80" placeholder="Y-m-d H:i" />
            </x-filament::input.wrapper>
            <span class="text-gray-500">Для даты с T укажите Y-m-d\TH:i.</span>
        </label>
        <div class="grid grid-cols-2 gap-2" x-show="binding.format === 'boolean'">
            <label class="block space-y-1 text-sm">
                <span>Значение «Да»</span>
                <x-filament::input.wrapper>
                    <x-filament::input type="text" x-model="binding.true_value" maxlength="255" placeholder="true" />
                </x-filament::input.wrapper>
            </label>
            <label class="block space-y-1 text-sm">
                <span>Значение «Нет»</span>
                <x-filament::input.wrapper>
                    <x-filament::input type="text" x-model="binding.false_value" maxlength="255" placeholder="false" />
                </x-filament::input.wrapper>
            </label>
        </div>
        <label class="block space-y-1 text-sm">
            <span>Обработка HTML</span>
            <x-filament::input.wrapper>
                <x-filament::input.select x-model="binding.html">
                    <option value="">Сохранить HTML</option>
                    <option value="strip">Оставить текст</option>
                    <option value="cdata" x-bind:disabled="isAttribute" x-show="!isAttribute">Записать в CDATA</option>
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
    </div>
</div>
