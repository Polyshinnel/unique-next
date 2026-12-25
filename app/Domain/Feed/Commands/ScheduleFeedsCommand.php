<?php

namespace App\Domain\Feed\Commands;

use App\Domain\Feed\Models\Feed;
use App\Domain\Feed\Services\CatalogChangeLogGenerator;
use App\Domain\Feed\Services\FeedDispatcher;
use Illuminate\Console\Command;

final class ScheduleFeedsCommand extends Command
{
    protected $signature = 'feeds:schedule';

    protected $description = 'Поставить на генерацию фиды, время обновления которых наступило';

    public function handle(FeedDispatcher $dispatcher): int
    {
        Feed::query()->whereNotNull('run_id')->where('run_expires_at', '<=', now())->update(['status' => 'failed', 'run_id' => null, 'run_expires_at' => null, 'last_error' => 'Превышено время ожидания генерации.']);
        Feed::query()->where('is_active', true)->where(function ($query): void {
            $query->whereNotNull('interval_minutes')->orWhere(fn ($query) => $query
                ->where('format', CatalogChangeLogGenerator::FORMAT)->whereNotNull('next_run_at'));
        })->where(function ($query): void {
            $query->whereNull('next_run_at')->orWhere('next_run_at', '<=', now());
        })->orderBy('id')->chunkById(100, function ($feeds) use ($dispatcher): void {
            foreach ($feeds as $feed) {
                $dispatcher->dispatch($feed->id, scheduled: true);
            }
        });

        return self::SUCCESS;
    }
}
