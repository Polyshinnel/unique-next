<?php

namespace App\Filament\Resources\Feeds\Tables;

use App\Domain\Feed\Models\Feed;
use App\Domain\Feed\Services\FeedDispatcher;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;

final class FeedsTable
{
    public static function configure(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('Название')->searchable(),
            TextColumn::make('identifier')->label('Идентификатор')->searchable(),
            TextColumn::make('format')->label('Формат'),
            ToggleColumn::make('is_active')->label('Активен'),
            TextColumn::make('status')->label('Состояние')->formatStateUsing(fn (string $state): string => match ($state) {
                'never_generated' => 'Ещё не сформирован', 'queued' => 'Ожидает генерации', 'generating' => 'Генерируется', 'ready' => 'Готов', 'failed' => 'Ошибка генерации', default => $state,
            }),
            TextColumn::make('item_count')->label('Объявлений')->placeholder('—'),
            TextColumn::make('last_success_at')->label('Последний успех')->dateTime()->placeholder('—'),
            TextColumn::make('last_error')->label('Последняя ошибка')->wrap()->placeholder('—'),
            TextColumn::make('public_url')->label('URL готового фида')->copyable()->placeholder('Нет доступного файла')->wrap(),
        ])->recordActions([
            Action::make('generate')->label('Сформировать')->visible(fn (Feed $record): bool => $record->is_active)->action(function (Feed $record): void {
                $queued = app(FeedDispatcher::class)->dispatch($record->id);
                Notification::make()->title($queued ? 'Генерация поставлена в очередь' : 'Генерация уже ожидается или фид отключён')->send();
            }),
            EditAction::make(),
            DeleteAction::make(),
        ]);
    }
}
