@php
    use App\Domain\Feed\Services\FeedConfiguration;
    use App\Domain\Feed\Services\FeedSources;

    $contexts = [
        'root' => [],
        'products' => ['products'],
        'categories' => ['categories'],
        'photos' => ['products', 'photos'],
        'videos' => ['products', 'videos'],
        'characteristics' => ['products', 'characteristics'],
    ];
    $sourceGroups = array_map(fn (array $context) => FeedSources::options($context), $contexts);
    $collectionGroups = array_map(fn (array $context) => FeedSources::collections($context), $contexts);
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div class="space-y-4"
        x-data="{
            root: $wire.$entangle(@js($getStatePath())),
            path: [],
            collections: @js(FeedSources::COLLECTIONS),
            sourceGroups: @js($sourceGroups),
            collectionGroups: @js($collectionGroups),
            depth: @js(FeedConfiguration::MAX_DEPTH),
            init() {
                if (!this.root) this.root = @js(FeedConfiguration::legacyRoot());
                const prepare = node => {
                    if (!node.value || Array.isArray(node.value)) node.value = { source: '' };
                    node.attributes ??= [];
                    node.children ??= [];
                    for (const child of node.children) prepare(child);
                };
                prepare(this.root);
            },
            get node() {
                return this.path.reduce((node, index) => node.children[index], this.root);
            },
            get parentPath() {
                return this.path.slice(0, -1);
            },
            get parent() {
                return this.path.length ? this.parentPath.reduce((node, index) => node.children[index], this.root) : null;
            },
            get index() {
                return this.path.at(-1);
            },
            get rows() {
                const rows = [];
                const visit = (node, path) => {
                    rows.push({ node, path });
                    node.children.forEach((child, index) => visit(child, [...path, index]));
                };
                visit(this.root, []);
                return rows;
            },
            context(path) {
                let node = this.root;
                let context = 'root';
                for (const index of path) {
                    node = node.children[index];
                    if (node.repeat) context = node.repeat;
                }
                return context;
            },
            get tables() {
                return Object.values($wire.data.mapping?.tables ?? {}).map(table => table.key).filter(Boolean);
            },
            add() {
                if (this.rows.length >= 300 || this.path.length + 1 >= this.depth) return;
                const index = this.node.children.push({ name: 'element', value: { source: '' }, attributes: [], children: [] }) - 1;
                this.path = [...this.path, index];
            },
            move(direction) {
                const position = this.index + direction;
                if (!this.parent || position < 0 || position >= this.parent.children.length) return;
                const siblings = this.parent.children;
                const [node] = siblings.splice(this.index, 1);
                siblings.splice(position, 0, node);
                this.path = [...this.parentPath, position];
            },
            remove() {
                if (!this.parent) return;
                if (this.node.children.length && !confirm('Удалить элемент со всеми вложенными элементами?')) return;
                const position = this.index;
                const siblings = this.parent.children;
                this.path = this.parentPath;
                siblings.splice(position, 1);
            },
            errorKey() {
                const path = this.path.map(index => 'children.' + index).join('.');
                return @js($getStatePath()) + (path ? '.' + path : '');
            },
        }">
        <div class="grid gap-4 md:grid-cols-2">
            <div class="space-y-3">
                <ul class="max-h-96 space-y-1 overflow-auto rounded-lg border border-gray-200 p-2 dark:border-white/10" aria-label="Дерево элементов XML">
                    <template x-for="row in rows" :key="row.path.join('.')">
                        <li :style="{ marginInlineStart: row.path.length + 'rem' }">
                            <button type="button" class="block w-full rounded px-2 py-1 text-start font-mono text-sm hover:underline"
                                :class="{ 'bg-primary-50 text-primary-700 dark:bg-primary-950 dark:text-primary-300': row.path.join('.') === path.join('.') }"
                                :aria-current="row.path.join('.') === path.join('.') ? 'true' : null"
                                x-on:click="path = row.path">
                                <span x-text="'<' + (row.node.name || '…') + '>'"></span>
                                <span class="font-sans text-xs text-gray-500" x-text="collections[row.node.repeat] ?? ''"></span>
                            </button>
                        </li>
                    </template>
                </ul>
                <div class="flex flex-wrap gap-2">
                    <x-filament::button type="button" size="sm" color="gray" x-on:click="add()"
                        x-bind:disabled="rows.length >= 300 || path.length + 1 >= depth">Добавить вложенный элемент</x-filament::button>
                    <x-filament::button type="button" size="sm" color="gray" x-show="parent"
                        x-bind:disabled="index === 0" x-on:click="move(-1)">Выше</x-filament::button>
                    <x-filament::button type="button" size="sm" color="gray" x-show="parent"
                        x-bind:disabled="!parent || index >= parent.children.length - 1" x-on:click="move(1)">Ниже</x-filament::button>
                    <x-filament::button type="button" size="sm" color="danger" x-show="parent" x-on:click="remove()">Удалить</x-filament::button>
                </div>
            </div>

            <div class="space-y-3">
                <label class="block space-y-1 text-sm">
                    <span>Имя элемента</span>
                    <x-filament::input.wrapper>
                        <x-filament::input type="text" x-model="node.name" maxlength="120" required />
                    </x-filament::input.wrapper>
                </label>
                <template x-if="parent">
                    <div class="space-y-3">
                        <label class="block space-y-1 text-sm">
                            <span>Источник повторения</span>
                            <x-filament::input.wrapper>
                                <x-filament::input.select x-model="node.repeat">
                                    <option value="">Один элемент</option>
                                    <template x-for="(label, value) in collectionGroups[context(parentPath)]" :key="value">
                                        <option :value="value" x-text="label" :selected="node.repeat === value"></option>
                                    </template>
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </label>
                        <label class="block space-y-1 text-sm" x-show="node.repeat">
                            <span>Лимит коллекции</span>
                            <x-filament::input.wrapper>
                                <x-filament::input type="number" x-model.number="node.limit" min="1" max="2147483647" />
                            </x-filament::input.wrapper>
                        </label>
                    </div>
                </template>

                <details class="rounded-lg border border-gray-200 p-2 dark:border-white/10">
                    <summary class="cursor-pointer text-sm font-medium">Текст элемента</summary>
                    <div x-data="{ get binding() { return node.value }, isAttribute: false }" class="pt-2">
                        @include('filament.feeds.binding')
                    </div>
                </details>

                <details class="rounded-lg border border-gray-200 p-2 dark:border-white/10">
                    <summary class="cursor-pointer text-sm font-medium">Атрибуты <span x-text="'(' + node.attributes.length + ')'"></span></summary>
                    <div class="space-y-2 pt-2">
                        <template x-for="(attribute, index) in node.attributes" :key="index">
                            <details class="rounded-lg border border-gray-200 p-2 dark:border-white/10">
                                <summary class="cursor-pointer text-sm font-medium" x-text="attribute.name || 'Атрибут'"></summary>
                                <div class="space-y-2 pt-2">
                                    <label class="block space-y-1 text-sm">
                                        <span>Имя атрибута</span>
                                        <x-filament::input.wrapper>
                                            <x-filament::input type="text" x-model="attribute.name" maxlength="120" />
                                        </x-filament::input.wrapper>
                                    </label>
                                    <div x-data="{ get binding() { return attribute.value }, isAttribute: true }">
                                        @include('filament.feeds.binding')
                                    </div>
                                    <x-filament::button type="button" size="sm" color="danger" x-on:click="node.attributes.splice(index, 1)">Удалить атрибут</x-filament::button>
                                </div>
                            </details>
                        </template>
                        <x-filament::button type="button" size="sm" color="gray" x-bind:disabled="node.attributes.length >= 40"
                            x-on:click="node.attributes.push({ name: '', value: { source: '' } })">Добавить атрибут</x-filament::button>
                    </div>
                </details>
            </div>
        </div>

        @foreach ($errors->getMessages() as $key => $messages)
            @if (str_starts_with($key, $getStatePath().'.'))
                <p class="text-sm text-danger-600" x-show="@js($key).startsWith(errorKey() + '.')">
                    {{ implode(' ', $messages) }}
                </p>
            @endif
        @endforeach
    </div>
</x-dynamic-component>
