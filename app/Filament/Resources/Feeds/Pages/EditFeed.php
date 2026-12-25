<?php

namespace App\Filament\Resources\Feeds\Pages;

use App\Domain\Feed\Services\FeedConfiguration;
use App\Filament\Resources\Feeds\FeedResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

final class EditFeed extends EditRecord
{
    use InteractsWithFeedBuilder;

    protected static string $resource = FeedResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['settings']['root'] ??= FeedConfiguration::legacyRoot();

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
