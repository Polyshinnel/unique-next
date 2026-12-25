<?php

namespace App\Domain\Feed\Jobs;

use App\Domain\Feed\Contracts\ChecksummedFeedGenerator;
use App\Domain\Feed\Models\Feed;
use App\Domain\Feed\Services\FeedFormats;
use App\Domain\Feed\Services\FeedStorage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class GenerateFeedJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $tries = 3;

    public function __construct(public int $feedId, public string $runId)
    {
        $this->onConnection('redis-feeds')->onQueue(config('feeds.queue'));
    }

    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('feed-'.$this->feedId))->releaseAfter(60)->expireAfter(1900)];
    }

    public function handle(FeedFormats $formats, FeedStorage $storage): void
    {
        $feed = DB::transaction(function (): ?Feed {
            $feed = Feed::query()->lockForUpdate()->find($this->feedId);
            if (! $feed || ! $feed->is_active || $feed->run_id !== $this->runId || ! $feed->run_expires_at?->isFuture()) {
                return null;
            }
            $feed->forceFill(['status' => 'generating', 'last_attempt_at' => now()])->save();

            return $feed;
        });
        if (! $feed) {
            return;
        }
        $temporary = null;
        try {
            $generator = $formats->resolve($feed->format);
            $temporary = $storage->temporary();
            $count = $generator->generate($feed, $temporary);
            if ($generator instanceof ChecksummedFeedGenerator) {
                $checksum = $generator->contentChecksum($temporary);
            } else {
                $generator->validate($temporary);
                $checksum = hash_file('sha256', $temporary);
            }
            if ($checksum === false) {
                throw new RuntimeException('Unable to checksum feed.');
            }
            DB::transaction(function () use ($feed, $storage, $temporary, $checksum, $count): void {
                $current = Feed::query()->lockForUpdate()->find($this->feedId);
                if (! $current || $current->run_id !== $this->runId) {
                    return;
                }
                if (! $current->is_active || $current->config_version !== $feed->config_version || ! $current->run_expires_at?->isFuture()) {
                    $current->forceFill(['run_id' => null, 'run_expires_at' => null, 'status' => 'failed', 'last_error' => 'Конфигурация изменилась или время запуска истекло.'])->save();

                    return;
                }
                $existing = $current->file_path && is_file($storage->path($current->file_path));
                if ($current->checksum !== $checksum || ! $existing) {
                    $extension = FeedFormats::isFixed($feed->format) ? 'json' : $feed->format;
                    $name = 'feed-'.Str::uuid().'.'.$extension;
                    if (! rename($temporary, $storage->path($name))) {
                        throw new RuntimeException('Unable to publish feed file.');
                    }
                    $current->file_path = $name;
                }
                $current->forceFill(['checksum' => $checksum, 'item_count' => $count, 'last_success_at' => now(), 'last_error' => null, 'status' => 'ready', 'run_id' => null, 'run_expires_at' => null])->save();
            });
        } catch (Throwable $exception) {
            Log::error('Feed generation failed', ['feed_id' => $this->feedId, 'run_id' => $this->runId, 'error' => $exception->getMessage()]);
            Feed::query()->whereKey($this->feedId)->where('run_id', $this->runId)->update(['status' => 'queued', 'last_error' => mb_substr($exception->getMessage(), 0, 2000)]);
            throw $exception;
        } finally {
            if ($temporary && is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    public function failed(?Throwable $exception): void
    {
        Feed::query()->whereKey($this->feedId)->where('run_id', $this->runId)->update(['status' => 'failed', 'run_id' => null, 'run_expires_at' => null, 'last_error' => mb_substr($exception?->getMessage() ?? 'Ошибка генерации.', 0, 2000)]);
    }
}
