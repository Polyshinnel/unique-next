<?php

namespace App\Domain\Feed\Services;

use App\Domain\Feed\Contracts\FeedGenerator;
use InvalidArgumentException;

final class FeedFormats
{
    public const FIXED_LABELS = [
        MaxFullFeedGenerator::FORMAT => 'Max Full Feed (JSON)',
        CatalogChangeLogGenerator::FORMAT => 'Catalog Change Log (JSON)',
    ];

    public static function isFixed(?string $format): bool
    {
        return isset(self::FIXED_LABELS[$format]);
    }

    public function resolve(string $format): FeedGenerator
    {
        $class = config('feeds.formats.'.$format);
        if (! is_string($class) || ! is_a($class, FeedGenerator::class, true)) {
            throw new InvalidArgumentException('Unsupported feed format.');
        }

        return app($class);
    }
}
