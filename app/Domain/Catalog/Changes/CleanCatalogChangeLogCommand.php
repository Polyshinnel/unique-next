<?php

namespace App\Domain\Catalog\Changes;

use App\Domain\Feed\Models\Feed;
use App\Domain\Feed\Services\CatalogChangeLogGenerator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class CleanCatalogChangeLogCommand extends Command
{
    protected $signature = 'catalog:clean-change-log';

    protected $description = 'Удалить устаревшие события каталога и запланировать обновление Change Log';

    public function handle(): int
    {
        $cutoff = now('UTC')->subDays(CatalogChangeLog::RETENTION_DAYS)->format('Y-m-d H:i:s.u');
        $events = DB::table('catalog_change_events')->where('created_at', '<', $cutoff);
        $deleted = 0;
        while (true) {
            $ids = (clone $events)->orderBy('created_at')->orderBy('id')->limit(1000)->pluck('id');
            if ($ids->isEmpty()) {
                break;
            }
            $deleted += DB::transaction(function () use ($ids, $deleted): int {
                $count = DB::table('catalog_change_events')->whereIn('id', $ids)->delete();
                if ($count > 0 && $deleted === 0) {
                    Feed::query()->where('format', CatalogChangeLogGenerator::FORMAT)
                        ->where('is_active', true)->whereNotNull('file_path')
                        ->update(['next_run_at' => now()]);
                }

                return $count;
            });
        }

        $this->info("Удалено событий: $deleted");

        return self::SUCCESS;
    }
}
