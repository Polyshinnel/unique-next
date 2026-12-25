<?php

namespace App\Filament\Resources\Feeds\Pages;

use App\Domain\Feed\Services\FeedConfiguration;
use App\Domain\Feed\Services\FeedFormats;
use App\Filament\Resources\Feeds\FeedResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;

final class EditFeed extends EditRecord
{
    use InteractsWithFeedBuilder;

    protected static string $resource = FeedResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        if (! FeedFormats::isFixed($data['format'])) {
            $data['settings']['root'] ??= FeedConfiguration::legacyRoot();
        }

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return $this->validateFeedConfiguration($data);
    }

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }
}
