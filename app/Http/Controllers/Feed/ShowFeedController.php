<?php

namespace App\Http\Controllers\Feed;

use App\Domain\Feed\Models\Feed;
use App\Domain\Feed\Services\FeedFormats;
use App\Domain\Feed\Services\FeedStorage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class ShowFeedController
{
    public function __invoke(string $token, FeedStorage $storage, FeedFormats $formats): BinaryFileResponse
    {
        abort_unless((bool) preg_match('/\A[a-f0-9]{64}\z/D', $token), 404);
        $feed = Feed::query()->where('token', $token)->where('is_active', true)->whereNotNull('file_path')->firstOrFail();
        $path = $storage->path($feed->file_path);
        abort_unless(is_file($path), 404);

        return response()->file($path, ['Content-Type' => $formats->resolve(pathinfo($feed->file_path, PATHINFO_EXTENSION))->contentType(), 'X-Robots-Tag' => 'noindex', 'X-Content-Type-Options' => 'nosniff']);
    }
}
