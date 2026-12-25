<?php

namespace App\Filament\Resources\Feeds\Tables;

use App\Domain\Feed\Models\Feed;
use App\Domain\Feed\Services\FeedDispatcher;
use App\Domain\Feed\Services\FeedFormats;
use App\Domain\Feed\Services\FeedStorage;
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
            TextColumn::make('item_count')->label('Записей')->placeholder('—'),
            TextColumn::make('file_size')->label('Размер файла')->state(function (Feed $record): ?string {
                if (! $record->file_path || ! FeedFormats::isFixed($record->format)) {
                    return null;
                }
                $path = app(FeedStorage::class)->path($record->file_path);
                $size = is_file($path) ? filesize($path) : false;

                return $size === false ? null : number_format($size, 0, ',', ' ').' Б';
            })->placeholder('—')->toggleable(),
            TextColumn::make('last_attempt_at')->label('Последняя попытка')->dateTime()->placeholder('—')->toggleable(),
            TextColumn::make('last_success_at')->label('Последний успех')->dateTime()->placeholder('—'),
            TextColumn::make('last_error')->label('Последняя ошибка')->wrap()->placeholder('—'),
            TextColumn::make('public_url')->label('URL готового фида')->copyable()->placeholder('Нет доступного файла')->wrap(),
        ])->recordActions([
            Action::make('generate')->label('Сформировать')->visible(fn (Feed $record): bool => $record->is_active)->action(function (Feed $record): void {
                $queued = app(FeedDispatcher::class)->dispatch($record->id);
                Notification::make()->title($queued ? 'Генерация поставлена в очередь' : 'Генерация уже ожидается или фид отключён')->send();
            }),
            Action::make('rotateToken')->label('Перевыпустить ссылку')
                ->visible(fn (Feed $record): bool => FeedFormats::isFixed($record->format))
                ->requiresConfirmation()
                ->modalDescription('Прежняя ссылка сразу перестанет открываться.')
                ->action(function (Feed $record): void {
                    $record->rotateToken();
                    Notification::make()->title('Ссылка перевыпущена')->success()->send();
                }),
            EditAction::make(),
            DeleteAction::make(),
        ]);
    }
}
