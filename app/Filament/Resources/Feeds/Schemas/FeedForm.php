<?php

namespace App\Filament\Resources\Feeds\Schemas;

use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\EquipmentAvailability;
use App\Domain\Catalog\Models\EquipmentState;
use App\Domain\Catalog\Models\ProductStatus;
use App\Domain\Feed\Models\Feed;
use App\Domain\Feed\Services\CatalogChangeLogGenerator;
use App\Domain\Feed\Services\FeedConfiguration;
use App\Domain\Feed\Services\FeedFormats;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;

final class FeedForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('Настройки фида')->columnSpanFull()->tabs([
                Tab::make('Основное')->columns(2)->schema([
                    TextInput::make('name')->label('Название')->required()->maxLength(255),
                    TextInput::make('identifier')->label('Идентификатор')->required()->maxLength(255)->alphaDash()->unique(ignoreRecord: true),
                    Select::make('format')->label('Формат')
                        ->options(fn (?Feed $record): array => match (true) {
                            $record === null => ['xml' => 'XML', 'yml' => 'YML', ...FeedFormats::FIXED_LABELS],
                            FeedFormats::isFixed($record->format) => [$record->format => FeedFormats::FIXED_LABELS[$record->format]],
                            default => ['xml' => 'XML', 'yml' => 'YML'],
                        })
                        ->default('xml')->required()->live(),
                    Toggle::make('is_active')->label('Активен')->default(true),
                    TextInput::make('interval_minutes')->label('Интервал обновления, минут')->integer()->minValue(1)->nullable()
                        ->helperText(fn (Get $get): string => $get('format') === CatalogChangeLogGenerator::FORMAT
                            ? 'Оставьте пустым для ручного запуска. Журнал также обновляется после очистки истории.'
                            : 'Оставьте пустым, чтобы отключить автоматическое обновление.'),
                ]),
                Tab::make('Ассортимент')->hidden(fn (Get $get) => FeedFormats::isFixed($get('format')))->schema(self::assortment()),
                Tab::make('Структура')->hidden(fn (Get $get) => FeedFormats::isFixed($get('format')))->schema(self::structure()),
                Tab::make('Поля и значения')->hidden(fn (Get $get) => FeedFormats::isFixed($get('format')))->schema(self::mappings()),
                Tab::make('Предпросмотр')->hidden(fn (Get $get) => FeedFormats::isFixed($get('format')))->schema([
                    Group::make([
                        self::productPicker('preview_product', 'Объявление для проверки')->dehydrated(false),
                        TextInput::make('preview_sample')->label('Объявлений в примере')->integer()->minValue(1)->maxValue(10)->default(3)->dehydrated(false),
                    ])->columns(2),
                    View::make('filament.feeds.preview'),
                ]),
            ]),
        ]);
    }

    private static function assortment(): array
    {
        return [
            CheckboxList::make('filters.partnership')->label('Уровни партнёрства')
                ->options(array_combine(['P1', 'P2', 'P3', 'P4', 'P5'], ['P1', 'P2', 'P3', 'P4', 'P5']))
                ->columns(5)->bulkToggleable(),
            Field::make('filters.matrix')->label('Маржа / ликвидность')->default([])->view('filament.feeds.matrix'),
            Group::make([
                Select::make('filters.states')->label('Состояние оборудования')->multiple()->searchable()
                    ->options(fn () => EquipmentState::query()->orderBy('name')->pluck('name', 'id')->all()),
                Select::make('filters.availability')->label('Наличие оборудования')->multiple()->searchable()
                    ->options(fn () => EquipmentAvailability::query()->orderBy('name')->pluck('name', 'id')->all()),
                Select::make('filters.product_statuses')->label('Статусы объявлений')->multiple()->searchable()
                    ->options(fn (Get $get) => self::productStatusOptions($get('filters.product_statuses') ?? [])),
                Select::make('filters.activation')->label('Ручная активация в Panel')
                    ->options(['any' => 'Любая', 'yes' => 'Да', 'no' => 'Нет', 'unset' => 'Не задана'])->default('any')->selectablePlaceholder(false),
                Select::make('filters.categories')->label('Категории каталога')->multiple()->searchable()
                    ->options(fn () => Category::query()->orderBy('name')->pluck('name', 'id')->all()),
                Toggle::make('filters.category_descendants')->label('Учитывать подкатегории'),
                TextInput::make('filters.limit')->label('Максимум объявлений')->integer()->minValue(1)->maxValue(2147483647)
                    ->helperText('Лимит применяется после сортировки по ID по возрастанию.'),
            ])->columns(2),
            Section::make('Индивидуальный отбор')
                ->description('Исключение имеет приоритет. Включение обходит общие фильтры для объявлений из публичного каталога.')
                ->schema([
                    self::productPicker('filters.include', 'Включить объявления'),
                    self::productPicker('filters.exclude', 'Исключить объявления'),
                ])->columns(2),
            View::make('filament.feeds.count'),
        ];
    }

    private static function productStatusOptions(array $selected): array
    {
        $options = [];
        $selected = array_map('strval', $selected);
        foreach (ProductStatus::query()->orderBy('name')->pluck('name', 'id') as $id => $name) {
            $portableKey = 'name:'.$name;
            $key = in_array($portableKey, $selected, true) && ! in_array((string) $id, $selected, true)
                ? $portableKey
                : $id;
            $options[$key] = $name;
        }
        foreach ($selected as $key) {
            if (str_starts_with($key, 'name:')) {
                $options[$key] ??= substr($key, 5);
            }
        }

        return $options;
    }

    private static function structure(): array
    {
        return [
            Group::make([
                Toggle::make('settings.declaration')->label('Декларация XML 1.0 UTF-8')->default(true),
                Select::make('settings.doctype.mode')->label('DOCTYPE')
                    ->options(['none' => 'Без DOCTYPE', 'system' => 'SYSTEM', 'public' => 'PUBLIC'])
                    ->default('none')->live()->selectablePlaceholder(false),
                TextInput::make('settings.doctype.system')->label('Системный идентификатор')->placeholder('shops.dtd')
                    ->visible(fn (Get $get) => in_array($get('settings.doctype.mode'), ['system', 'public'], true))->required(),
                TextInput::make('settings.doctype.public')->label('Публичный идентификатор')
                    ->visible(fn (Get $get) => $get('settings.doctype.mode') === 'public')->required(),
            ])->columns(2),
            Field::make('settings.root')->label('Дерево XML')->default(FeedConfiguration::legacyRoot())
                ->view('filament.feeds.structure'),
        ];
    }

    private static function mappings(): array
    {
        return [
            Repeater::make('mapping.tables')->label('Таблицы соответствий')
                ->helperText('Назначайте таблицу в настройках текста или атрибута на вкладке «Структура». Для категорий одну таблицу можно применить к id, parentId и categoryId.')
                ->addActionLabel('Добавить таблицу')->defaultItems(0)->maxItems(50)
                ->itemLabel(fn (array $state) => $state['key'] ?? null)->collapsed()
                ->schema([
                    TextInput::make('key')->label('Ключ таблицы')->required()->alphaDash()->maxLength(64)->live(onBlur: true),
                    Select::make('unmatched')->label('Если соответствия нет')->options(FeedConfiguration::UNMATCHED)->default('keep')->live(),
                    Textarea::make('default')->label('Значение по умолчанию')->maxLength(65535)
                        ->visible(fn (Get $get) => $get('unmatched') === 'default'),
                    Repeater::make('entries')->label('Соответствия')->addActionLabel('Добавить соответствие')->defaultItems(0)->maxItems(500)
                        ->schema([
                            TextInput::make('from')->label('Исходное значение')->required()->maxLength(255),
                            TextInput::make('to')->label('Значение в фиде')->maxLength(65535)
                                ->helperText('Пустое поле передаст пустое значение.'),
                        ])->columns(2),
                ]),
        ];
    }

    private static function productPicker(string $name, string $label): Field
    {
        return Field::make($name)->label($label)->default($name === 'preview_product' ? null : [])
            ->view('filament.feeds.product-picker')->viewData(['single' => $name === 'preview_product']);
    }
}
