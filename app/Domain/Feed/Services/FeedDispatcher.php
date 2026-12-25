<?php

namespace App\Domain\Feed\Services;

use App\Domain\Feed\Jobs\GenerateFeedJob;
use App\Domain\Feed\Models\Feed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class FeedDispatcher
{
    public function dispatch(int $id, bool $scheduled = false): bool
    {
        $run = DB::transaction(function () use ($id, $scheduled): ?string {
            $feed = Feed::query()->lockForUpdate()->find($id);
            if (! $feed || ! $feed->is_active || ($feed->run_id && $feed->run_expires_at?->isFuture())) {
                return null;
            }
            $cleanupRefresh = $feed->format === CatalogChangeLogGenerator::FORMAT && $feed->next_run_at !== null;
            if ($scheduled && ((! $feed->interval_minutes && ! $cleanupRefresh) || $feed->next_run_at?->isFuture())) {
                return null;
            }
            $run = (string) Str::uuid();
            $feed->forceFill([
                'run_id' => $run,
                'run_expires_at' => now()->addSeconds((int) config('feeds.run_lifetime')),
                'status' => 'queued',
                'last_error' => null,
                'next_run_at' => $feed->interval_minutes ? now()->addMinutes($feed->interval_minutes) : null,
            ])->save();

            return $run;
        });
        if (! $run) {
            return false;
        }
        try {
            GenerateFeedJob::dispatch($id, $run);
        } catch (Throwable $exception) {
            Feed::query()->whereKey($id)->where('run_id', $run)->update(['run_id' => null, 'run_expires_at' => null, 'status' => 'failed', 'last_error' => 'Не удалось поставить задание в очередь.']);
            throw $exception;
        }

        return true;
    }
}
