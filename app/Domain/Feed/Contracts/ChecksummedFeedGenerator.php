<?php

namespace App\Domain\Feed\Contracts;

interface ChecksummedFeedGenerator extends FeedGenerator
{
    public function contentChecksum(string $path): string;
}
