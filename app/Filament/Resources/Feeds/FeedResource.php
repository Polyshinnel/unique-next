<?php

namespace App\Filament\Resources\Feeds;

use App\Domain\Feed\Models\Feed;
use App\Filament\Resources\Feeds\Pages\CreateFeed;
use App\Filament\Resources\Feeds\Pages\EditFeed;
use App\Filament\Resources\Feeds\Pages\ListFeeds;
use App\Filament\Resources\Feeds\Schemas\FeedForm;
use App\Filament\Resources\Feeds\Tables\FeedsTable;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use UnitEnum;

final class FeedResource extends Resource
{
    protected static ?string $model = Feed::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-rss';

    protected static string|UnitEnum|null $navigationGroup = 'Маркетинг';

    protected static ?string $navigationLabel = 'Товарные фиды';

    protected static ?string $modelLabel = 'Товарный фид';

    protected static ?string $pluralModelLabel = 'Товарные фиды';

    public static function form(Schema $schema): Schema
    {
        return FeedForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return FeedsTable::configure($table);
    }

    public static function getPages(): array
    {
        return ['index' => ListFeeds::route('/'), 'create' => CreateFeed::route('/create'), 'edit' => EditFeed::route('/{record}/edit')];
    }
}
