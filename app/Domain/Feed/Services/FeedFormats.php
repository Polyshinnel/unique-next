<?php

namespace App\Domain\Feed\Services;

use App\Domain\Feed\Contracts\FeedGenerator;
use InvalidArgumentException;

final class FeedFormats
{
    public function resolve(string $format): FeedGenerator
    {
        $class = config('feeds.formats.'.$format);
        if (! is_string($class) || ! is_a($class, FeedGenerator::class, true)) {
            throw new InvalidArgumentException('Unsupported feed format.');
        }

        return app($class);
    }
}
