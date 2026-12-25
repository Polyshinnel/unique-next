@once
    <style>
        .feed-product-picker-anchor { position: relative; }
        .feed-product-picker-popup {
            position: absolute;
            z-index: 40;
            inset-inline: 0;
            inset-block-start: calc(100% + .375rem);
            border: 1px solid var(--gray-200, #e5e7eb);
            border-radius: .75rem;
            background: white;
            box-shadow: 0 8px 24px rgb(0 0 0 / .12);
        }
        .dark .feed-product-picker-popup {
            border-color: var(--gray-700, #374151);
            background: var(--gray-900, #111827);
        }
        .feed-product-picker-options {
            max-height: min(18rem, 45vh);
            overflow-y: auto;
            padding: .25rem;
        }
        .feed-product-picker-option {
            display: flex;
            width: 100%;
            align-items: center;
            gap: .75rem;
            padding: .5rem .75rem;
            border-radius: .5rem;
            text-align: start;
            cursor: pointer;
        }
        .feed-product-picker-option[data-active="true"] { background: var(--gray-100, #f3f4f6); }
        .dark .feed-product-picker-option[data-active="true"] { background: var(--gray-800, #1f2937); }
        .feed-product-picker-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: .5rem;
            padding: .375rem .75rem;
            border-top: 1px solid var(--gray-200, #e5e7eb);
        }
        .dark .feed-product-picker-footer { border-color: var(--gray-700, #374151); }
        .feed-product-picker-chips {
            display: flex;
            flex-wrap: wrap;
            gap: .375rem;
            margin-top: .5rem;
        }
        .feed-product-picker-chip {
            display: inline-flex;
            align-items: center;
            gap: .375rem;
            max-width: 100%;
            min-width: 0;
            padding: .25rem .375rem .25rem .5rem;
            border-radius: .5rem;
            background: var(--gray-100, #f3f4f6);
        }
        .dark .feed-product-picker-chip { background: var(--gray-800, #1f2937); }
        .feed-product-picker-remove {
            flex: none;
            padding: .125rem;
            border-radius: .25rem;
            cursor: pointer;
        }
        .feed-product-picker-remove:hover { background: var(--gray-200, #e5e7eb); }
        .dark .feed-product-picker-remove:hover { background: var(--gray-700, #374151); }
    </style>
@endonce

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div x-data="{
        selected: $wire.$entangle(@js($getStatePath())),
        single: @js($single),
        listId: @js($getId().'-options'),
        maxSelected: @js(\App\Domain\Feed\Services\FeedConfiguration::MAX_OVERRIDES),
        term: '',
        page: 1,
        rows: [],
        labels: {},
        more: false,
        open: false,
        loading: false,
        failed: false,
        request: 0,
        timer: null,
        active: -1,
        get ids() {
            return this.single ? (this.selected ? [this.selected] : []) : (this.selected ?? []);
        },
        get atLimit() {
            return !this.single && this.ids.length >= this.maxSelected;
        },
        async init() {
            const ids = [...this.ids];
            try {
                for (let offset = 0; offset < ids.length; offset += 20) {
                    const result = await $wire.searchFeedProducts('', 1, ids.slice(offset, offset + 20));
                    for (const row of result.items) this.labels[row.id] = row.title;
                }
            } catch {
                // Stored IDs still identify selected items if the label request fails.
            }
        },
        openPicker() {
            if (!this.open && !this.atLimit) this.search(1);
        },
        close() {
            clearTimeout(this.timer);
            this.request++;
            this.open = false;
            this.active = -1;
        },
        onInput() {
            clearTimeout(this.timer);
            this.request++;
            this.active = -1;
            this.open = true;
            this.loading = true;
            this.failed = false;
            this.timer = setTimeout(() => this.search(1), 250);
        },
        async search(page, position = 'first') {
            clearTimeout(this.timer);
            this.open = true;
            this.loading = true;
            this.failed = false;
            this.active = -1;
            const request = ++this.request;
            try {
                const result = await $wire.searchFeedProducts(this.term.trim(), page);
                if (request !== this.request) return;
                this.rows = result.items;
                this.more = result.more;
                this.page = page;
                this.active = this.rows.length ? (position === 'last' ? this.rows.length - 1 : 0) : -1;
                this.scrollToActive();
            } catch {
                if (request === this.request) this.failed = true;
            } finally {
                if (request === this.request) this.loading = false;
            }
        },
        scrollToActive() {
            this.$nextTick(() => {
                const list = this.$refs.options;
                const option = document.getElementById(this.listId + '-' + this.active);
                if (!option) return;
                const viewport = list.getBoundingClientRect();
                const bounds = option.getBoundingClientRect();
                if (bounds.top < viewport.top) list.scrollTop += bounds.top - viewport.top;
                if (bounds.bottom > viewport.bottom) list.scrollTop += bounds.bottom - viewport.bottom;
            });
        },
        move(direction) {
            if (!this.open) {
                this.openPicker();
                return;
            }
            if (this.loading || this.failed) return;
            const next = this.active + direction;
            if (next >= this.rows.length && this.more) {
                this.search(this.page + 1);
            } else if (next < 0 && this.page > 1) {
                this.search(this.page - 1, 'last');
            } else if (next >= 0 && next < this.rows.length) {
                this.active = next;
                this.scrollToActive();
            }
        },
        confirm() {
            if (!this.open) {
                this.openPicker();
            } else if (!this.loading && !this.failed && this.rows[this.active]) {
                this.choose(this.rows[this.active]);
            }
        },
        isSelected(row) {
            return this.ids.some(id => String(id) === String(row.id));
        },
        choose(row) {
            if (this.atLimit || this.isSelected(row)) return;
            this.labels[row.id] = row.title;
            this.selected = this.single ? row.id : [...this.ids, row.id];
            this.term = '';
            this.close();
        },
        remove(id) {
            this.selected = this.single ? null : this.ids.filter(item => String(item) !== String(id));
        },
    }" x-on:click.outside="close()" x-on:focusout="if (!$el.contains($event.relatedTarget)) close()">
        <div class="feed-product-picker-anchor">
            <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
                <x-filament::input
                    :id="$getId()"
                    type="text"
                    autocomplete="off"
                    role="combobox"
                    aria-autocomplete="list"
                    aria-controls="{{ $getId() }}-options"
                    x-bind:aria-expanded="open.toString()"
                    x-bind:aria-activedescendant="open && active >= 0 && !loading && !failed ? listId + '-' + active : null"
                    x-bind:disabled="atLimit"
                    x-model="term"
                    x-on:focus="openPicker()"
                    x-on:click="openPicker()"
                    x-on:input="onInput()"
                    x-on:keydown.down.prevent="move(1)"
                    x-on:keydown.up.prevent="move(-1)"
                    x-on:keydown.enter.prevent.stop="confirm()"
                    x-on:keydown.escape="if (open) { $event.preventDefault(); $event.stopPropagation(); close(); }"
                    placeholder="Название, ID или артикул"
                />
            </x-filament::input.wrapper>

            <div class="feed-product-picker-popup" x-show="open" x-cloak>
                <p x-show="loading" class="px-3 py-2 text-sm text-gray-500" role="status">Поиск…</p>
                <p x-show="!loading && !failed && !rows.length" class="px-3 py-2 text-sm text-gray-500" role="status">
                    Объявления не найдены
                </p>
                <div x-show="!loading && failed" class="px-3 py-2 text-sm" role="status">
                    Не удалось загрузить результаты.
                    <button type="button" class="font-medium underline" x-on:click="search(page)">Повторить</button>
                </div>

                <div id="{{ $getId() }}-options" x-ref="options" role="listbox" aria-label="Найденные объявления"
                    x-bind:aria-multiselectable="single ? null : 'true'"
                    x-show="!loading && !failed && rows.length" class="feed-product-picker-options">
                    <template x-for="(row, index) in rows" :key="row.id">
                        <button type="button" role="option" tabindex="-1" class="feed-product-picker-option"
                            x-bind:id="listId + '-' + index"
                            x-bind:aria-selected="isSelected(row).toString()"
                            x-bind:data-active="(index === active).toString()"
                            x-on:mouseenter="active = index"
                            x-on:mousedown.prevent
                            x-on:click="choose(row)">
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-sm font-medium" x-text="row.title" x-bind:title="row.title"></span>
                                <span class="block truncate text-xs text-gray-500 dark:text-gray-400" x-text="row.details"></span>
                            </span>
                            <x-filament::icon icon="heroicon-m-check" x-show="isSelected(row)" class="h-4 w-4 shrink-0" />
                        </button>
                    </template>
                </div>

                <div class="feed-product-picker-footer" x-show="!loading && !failed && (page > 1 || more)">
                    <button type="button" class="py-1 text-xs font-medium enabled:hover:underline disabled:opacity-40"
                        x-bind:disabled="page === 1" x-on:mousedown.prevent x-on:click="search(page - 1)">Назад</button>
                    <span class="text-xs text-gray-500" x-text="'Страница ' + page"></span>
                    <button type="button" class="py-1 text-xs font-medium enabled:hover:underline disabled:opacity-40"
                        x-bind:disabled="!more" x-on:mousedown.prevent x-on:click="search(page + 1)">Далее</button>
                </div>
            </div>
        </div>

        <ul class="feed-product-picker-chips" x-show="ids.length" x-cloak>
            <template x-for="id in ids" :key="id">
                <li class="feed-product-picker-chip text-xs">
                    <span class="truncate" x-text="labels[id] ?? '#' + id" x-bind:title="labels[id] ?? '#' + id"></span>
                    <button type="button" class="feed-product-picker-remove"
                        x-bind:aria-label="'Убрать «' + (labels[id] ?? '#' + id) + '»'" x-on:click="remove(id)">
                        <x-filament::icon icon="heroicon-m-x-mark" class="h-4 w-4" />
                    </button>
                </li>
            </template>
        </ul>
        <p x-show="atLimit" x-cloak class="mt-1 text-xs text-gray-500" role="status">Достигнут лимит выбранных объявлений.</p>
    </div>
</x-dynamic-component>
