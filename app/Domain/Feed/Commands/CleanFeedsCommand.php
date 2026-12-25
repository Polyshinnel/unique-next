<?php

namespace App\Domain\Feed\Commands;

use App\Domain\Feed\Models\Feed;
use App\Domain\Feed\Services\FeedStorage;
use Illuminate\Console\Command;

final class CleanFeedsCommand extends Command
{
    protected $signature = 'feeds:clean';

    protected $description = 'Удалить устаревшие и временные файлы фидов';

    public function handle(FeedStorage $storage): int
    {
        foreach (new \FilesystemIterator($storage->root(), \FilesystemIterator::SKIP_DOTS) as $file) {
            $name = $file->getFilename();
            if (! $file->isFile() || ! preg_match('/\A(?:tmp-[a-zA-Z0-9]+|feed-[a-f0-9-]+\.(?:xml|yml|json|csv))\z/D', $name) || $file->getMTime() > now()->subDay()->timestamp) {
                continue;
            }
            if (! Feed::query()->where('file_path', $name)->exists()) {
                unlink($file->getPathname());
            }
        }

        return self::SUCCESS;
    }
}
