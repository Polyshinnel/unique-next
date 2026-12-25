<?php

use App\Domain\Feed\Services\CatalogChangeLogGenerator;
use App\Domain\Feed\Services\MaxFullFeedGenerator;
use App\Domain\Feed\Services\XmlFeedGenerator;

return [
    'path' => env('FEEDS_PATH', storage_path('app/feeds')),
    'queue' => 'feeds',
    'formats' => ['xml' => XmlFeedGenerator::class, 'yml' => XmlFeedGenerator::class, MaxFullFeedGenerator::FORMAT => MaxFullFeedGenerator::class, CatalogChangeLogGenerator::FORMAT => CatalogChangeLogGenerator::class],
    'run_lifetime' => 14400,
];
