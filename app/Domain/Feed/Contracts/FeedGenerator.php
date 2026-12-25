<?php

namespace App\Domain\Feed\Contracts;

use App\Domain\Feed\Models\Feed;

interface FeedGenerator
{
    public function generate(Feed $feed, string $path): int;

    public function validate(string $path): void;

    public function contentType(): string;
}
