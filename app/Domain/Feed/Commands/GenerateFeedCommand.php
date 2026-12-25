<?php

namespace App\Domain\Feed\Commands;

use App\Domain\Feed\Models\Feed;
use App\Domain\Feed\Services\FeedDispatcher;
use Illuminate\Console\Command;

final class GenerateFeedCommand extends Command
{
    protected $signature = 'feeds:generate {feed : Идентификатор фида}';

    protected $description = 'Поставить генерацию фида в очередь';

    public function handle(FeedDispatcher $dispatcher): int
    {
        $feed = Feed::query()->where('identifier', $this->argument('feed'))->first();
        if (! $feed || ! $dispatcher->dispatch($feed->id)) {
            $this->error('Фид не найден, отключён или уже ожидает генерацию.');

            return self::FAILURE;
        }
        $this->info('Генерация поставлена в очередь.');

        return self::SUCCESS;
    }
}
