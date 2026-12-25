<?php

namespace App\Domain\Feed\Services;

use App\Domain\Catalog\Support\CatalogQuery;
use App\Domain\Feed\Contracts\FeedGenerator;
use App\Domain\Feed\Models\Feed;
use RuntimeException;
use XMLReader;
use XMLWriter;

final class XmlFeedGenerator implements FeedGenerator
{
    public function generate(Feed $feed, string $path): int
    {
        $xml = new XMLWriter;
        if (! $xml->openUri($path)) {
            throw new RuntimeException('Unable to open feed file.');
        }
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('products');
        $count = 0;
        foreach (app(CatalogQuery::class)->baseQuery()->select(['products.id', 'products.name'])->lazyById(500, 'products.id', 'id') as $product) {
            $xml->startElement('product');
            $xml->writeElement('id', (string) $product->id);
            $xml->writeElement('name', (string) $product->name);
            $xml->endElement();
            $count++;
        }
        $xml->endElement();
        $xml->endDocument();
        $xml->flush();

        return $count;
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
