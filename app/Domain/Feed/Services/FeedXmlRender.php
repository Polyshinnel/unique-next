<?php

namespace App\Domain\Feed\Services;

use App\Domain\Catalog\Models\Category;
use App\Domain\Feed\Models\Feed;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use XMLWriter;

final class FeedXmlRender
{
    private array $tables = [];

    private array $errors = [];

    private string $previewXml = '';

    private int $itemCount = 0;

    private CarbonInterface $date;

    private ?array $previewIds = null;

    private array $filters = [];

    private array $relations = [];

    public function __construct(
        private readonly FeedAssortment $assortment,
        private readonly FeedSources $sources,
        private readonly FeedValue $values,
    ) {}

    public function render(Feed $feed, XMLWriter $xml, ?array $previewIds = null): array
    {
        $this->tables = [];
        $this->errors = [];
        $this->previewXml = '';
        $this->itemCount = 0;
        $this->date = now();
        $this->filters = $feed->filters ?? [];
        $this->previewIds = $previewIds;

        foreach ($feed->mapping['tables'] ?? [] as $table) {
            $table['values'] = [];
            foreach ($table['entries'] ?? [] as $entry) {
                $table['values'][$entry['from']] = $entry['to'] ?? '';
            }
            $this->tables[$table['key']] = $table;
        }

        $root = $feed->settings['root'] ?? FeedConfiguration::legacyRoot();
        $this->relations = FeedSources::relations($root);
        if ($feed->settings['declaration'] ?? true) {
            $xml->startDocument('1.0', 'UTF-8');
        }
        $doctype = $feed->settings['doctype'] ?? [];
        if (in_array($doctype['mode'] ?? 'none', ['public', 'system'], true)) {
            $xml->writeDtd($root['name'], $doctype['mode'] === 'public' ? $doctype['public'] : null, $doctype['system']);
        }

        $this->node($xml, $root, [], '/'.$root['name'], true);
        $xml->endDocument();
        if ($previewIds === null) {
            $xml->flush();
        } else {
            $this->collectPreview($xml);
        }

        return ['count' => $this->itemCount, 'xml' => $this->previewXml, 'errors' => $this->errors];
    }

    private function node(XMLWriter $xml, array $node, array $context, string $path, bool $isRoot = false): bool
    {
        $binding = $node['value'] ?? [];
        $hasSource = filled($binding['source'] ?? null);
        $text = $hasSource ? $this->value($binding, $context, $path) : null;

        if ($hasSource && $text === null && ! $isRoot) {
            return false;
        }

        $xml->startElement($node['name']);
        foreach ($node['attributes'] ?? [] as $attribute) {
            $value = $this->value($attribute['value'], $context, $path.'/@'.$attribute['name']);
            if ($value !== null) {
                $xml->writeAttribute($attribute['name'], $value);
            }
        }
        if ($text !== null) {
            if (($binding['html'] ?? 'keep') === 'cdata') {
                $parts = explode(']]>', $text);
                $last = array_key_last($parts);
                foreach ($parts as $index => $part) {
                    $xml->writeCdata(($index > 0 ? '>' : '').$part.($index !== $last ? ']]' : ''));
                }
            } else {
                $xml->text($text);
            }
        }

        foreach ($node['children'] ?? [] as $child) {
            $childPath = $path.'/'.$child['name'];
            $repeat = $child['repeat'] ?? null;
            if (blank($repeat)) {
                $this->node($xml, $child, $context, $childPath);

                continue;
            }

            $visited = 0;
            $written = 0;
            $limit = $child['limit'] ?? PHP_INT_MAX;
            foreach ($this->items($repeat, $context) as $item) {
                if ($visited++ >= $limit) {
                    break;
                }
                $written += (int) $this->node($xml, $child, [...$context, $repeat => $item], $childPath);
            }
            if ($repeat === 'products') {
                $this->itemCount = max($this->itemCount, $written);
            }
        }

        $xml->endElement();
        if ($this->previewIds !== null) {
            $this->collectPreview($xml);
        }

        return true;
    }

    private function collectPreview(XMLWriter $xml): void
    {
        $this->previewXml .= $xml->outputMemory();
        if (strlen($this->previewXml) > 2 * 1024 * 1024) {
            throw new FeedRenderException('Предпросмотр превышает 2 МБ. Уменьшите число объявлений или лимит коллекции.');
        }
    }

    private function value(array $binding, array $context, string $path): ?string
    {
        try {
            return $this->values->resolve($binding, $context, $this->tables, $this->date);
        } catch (FeedRenderException $exception) {
            $id = $context['products']->id ?? null;
            $message = $path.($id ? ' (объявление #'.$id.')' : '').' — '.$exception->getMessage();
            if ($this->previewIds === null) {
                throw new FeedRenderException($message, previous: $exception);
            }
            if (count($this->errors) < 100) {
                $this->errors[] = $message;
            }

            return null;
        }
    }

    private function items(string $collection, array $context): iterable
    {
        return match ($collection) {
            'products' => $this->products(),
            'categories' => $this->categories(),
            default => $this->sources->productItems($collection, $context['products']),
        };
    }

    private function products(): iterable
    {
        $rows = $this->productQuery()->with($this->relations)->lazyById(250, 'products.id', 'id');

        return $rows->take($this->filters['limit'] ?? PHP_INT_MAX);
    }

    private function productQuery(): Builder
    {
        if ($this->previewIds !== null) {
            return $this->assortment->query($this->filters)->whereKey($this->previewIds);
        }

        return $this->assortment->selected($this->filters);
    }

    private function categories(): iterable
    {
        $selected = $this->productQuery()->select('products.category_id');
        $ids = DB::query()->fromSub($selected, 'feed_products')->whereNotNull('category_id')->distinct()->pluck('category_id');
        if ($ids->isEmpty()) {
            return [];
        }

        $categories = Category::query()->orderBy('id')->get()->keyBy('id');
        $included = [];
        foreach ($ids as $id) {
            while ($id !== null && ! isset($included[$id]) && isset($categories[$id])) {
                $included[$id] = $categories[$id];
                $id = $categories[$id]->parent_id;
            }
        }
        ksort($included, SORT_NUMERIC);

        return $included;
    }
}
