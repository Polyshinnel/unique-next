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

        $resolved = realpath($root);
        if ($resolved === false) {
            throw new RuntimeException('Unable to resolve feed storage.');
        }

        $publicRoots = [public_path(), config('filesystems.disks.public.root'), ...array_values(config('filesystems.links', []))];
        foreach ($publicRoots as $directory) {
            $public = is_string($directory) ? realpath($directory) : false;
            if ($public !== false && ($resolved === $public || str_starts_with($resolved, $public.'/'))) {
                throw new RuntimeException('Feed storage must be outside public directories.');
            }
        }

        return $resolved;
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
