<?php

namespace App\Http\Controllers\Feed;

use App\Domain\Feed\Models\Feed;
use App\Domain\Feed\Services\FeedFormats;
use App\Domain\Feed\Services\FeedStorage;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

final class ShowFeedController
{
    public function __invoke(Request $request, string $token, FeedStorage $storage, FeedFormats $formats): Response
    {
        try {
            $feed = Feed::query()->where('token', $token)->where('is_active', true)->whereNotNull('file_path')->first();
        } catch (QueryException) {
            Log::error('Feed access lookup failed.');
            abort(503);
        }
        abort_unless($feed, 404);

        $protectedJson = FeedFormats::isFixed($feed->format);
        abort_if($protectedJson && app()->isProduction() && ! $request->isSecure(), 404);

        if ($protectedJson) {
            $username = (string) config('feeds.basic_auth.username');
            $password = (string) config('feeds.basic_auth.password');
            abort_if($username === '' || $password === '', 403);

            if (! hash_equals($username, (string) $request->getUser())
                || ! hash_equals($password, (string) $request->getPassword())) {
                return response('Unauthorized', 401, ['WWW-Authenticate' => 'Basic realm="Feeds"']);
            }
        }

        $path = $storage->path($feed->file_path);
        abort_unless(is_file($path) && ! is_link($path), 404);

        $format = $protectedJson ? $feed->format : pathinfo($feed->file_path, PATHINFO_EXTENSION);
        $response = response()->file($path, [
            'Content-Type' => $formats->resolve($format)->contentType(),
            'X-Robots-Tag' => $protectedJson ? 'noindex, nofollow' : 'noindex',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        if ($protectedJson) {
            $response->headers->set('Cache-Control', 'private, no-store');
            $response->headers->set('Referrer-Policy', 'no-referrer');
            $response->headers->remove('Last-Modified');
            $response->setEtag($feed->file_path);
            $response->isNotModified($request);
        }

        return $response;
    }
}
