<?php

namespace App\Domain\Feed\Services;

use App\Domain\Feed\Contracts\FeedGenerator;
use App\Domain\Feed\Models\Feed;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use XMLReader;
use XMLWriter;

final class XmlFeedGenerator implements FeedGenerator
{
    public function __construct(
        private readonly FeedConfiguration $configuration,
        private readonly FeedXmlRender $renderer,
        private readonly FeedAssortment $assortment,
    ) {}

    public function generate(Feed $feed, string $path): int
    {
        $this->configuration->validate($feed->toArray());

        $xml = new XMLWriter;
        if (! $xml->openUri($path)) {
            throw new RuntimeException('Unable to open feed file.');
        }

        return $this->renderer->render($feed, $xml)['count'];
    }

    public function preview(Feed $feed, int $sample = 3, ?int $productId = null): array
    {
        $this->configuration->validate($feed->toArray());
        $filters = $feed->filters ?? [];
        $count = $this->assortment->query($filters)->count();
        $selected = $this->assortment->selected($filters);
        if ($productId === null) {
            $ids = $selected->limit(min($filters['limit'] ?? PHP_INT_MAX, max(1, min($sample, 10))))
                ->pluck('products.id')->all();
        } else {
            $ids = DB::query()
                ->fromSub($selected->select('products.id'), 'selected_products')
                ->where('id', $productId)->pluck('id')->all();
            if ($ids === []) {
                throw new FeedRenderException('Объявление не входит в итоговый ассортимент.');
            }
        }

        $xml = new XMLWriter;
        $xml->openMemory();

        return [
            ...$this->renderer->render($feed, $xml, $ids),
            'matching' => $count,
            'selected' => min($count, $filters['limit'] ?? PHP_INT_MAX),
        ];
    }

    public function validate(string $path): void
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $reader = new XMLReader;
            if (! $reader->open($path, null, LIBXML_NONET)) {
                throw new RuntimeException('Unable to validate feed XML.');
            }
            while ($reader->read()) {
            }
            $reader->close();
            if (libxml_get_errors()) {
                throw new RuntimeException('Invalid feed XML.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    public function contentType(): string
    {
        return 'application/xml; charset=UTF-8';
    }
}
