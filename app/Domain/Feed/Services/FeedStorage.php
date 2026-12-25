<?php

namespace App\Domain\Feed\Services;

use RuntimeException;

final class FeedStorage
{
    public function root(): string
    {
        $root = rtrim((string) config('feeds.path'), '/');
        if (! is_dir($root) && ! mkdir($root, 0770, true) && ! is_dir($root)) {
            throw new RuntimeException('Unable to create feed storage.');
        }

        return $root;
    }

    public function path(string $name): string
    {
        if (! preg_match('/\A(?:tmp|feed)-[a-f0-9-]+\.(?:tmp|xml|yml|json|csv)\z/D', $name)) {
            throw new RuntimeException('Invalid feed file path.');
        }

        return $this->root().'/'.$name;
    }

    public function temporary(): string
    {
        $path = tempnam($this->root(), 'tmp-');
        if ($path === false) {
            throw new RuntimeException('Unable to create temporary feed.');
        }

        return $path;
    }
}
