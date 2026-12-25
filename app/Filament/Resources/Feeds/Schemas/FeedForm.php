<?php

namespace App\Filament\Resources\Feeds\Schemas;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

final class FeedForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('Название')->required()->maxLength(255),
            TextInput::make('identifier')->label('Идентификатор')->required()->maxLength(255)->alphaDash()->unique(ignoreRecord: true),
            Select::make('format')->label('Формат')->options(['xml' => 'XML'])->default('xml')->required(),
            Toggle::make('is_active')->label('Активен')->default(true),
            TextInput::make('interval_minutes')->label('Интервал обновления, минут')->integer()->minValue(1)->nullable()->helperText('Оставьте пустым, чтобы отключить автоматическое обновление.'),
        ]);
    }
}
