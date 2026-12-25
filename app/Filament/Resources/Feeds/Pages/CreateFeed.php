<?php

namespace App\Filament\Resources\Feeds\Pages;

use App\Filament\Resources\Feeds\FeedResource;
use Filament\Resources\Pages\CreateRecord;

final class CreateFeed extends CreateRecord
{
    use InteractsWithFeedBuilder;

    protected static string $resource = FeedResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return $this->validateFeedConfiguration($data);
    }
}
