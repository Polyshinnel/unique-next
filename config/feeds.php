<?php

use App\Domain\Feed\Services\XmlFeedGenerator;

return [
    'path' => env('FEEDS_PATH', storage_path('app/feeds')),
    'queue' => 'feeds',
    'formats' => ['xml' => XmlFeedGenerator::class, 'yml' => XmlFeedGenerator::class],
    'run_lifetime' => 14400,
];
