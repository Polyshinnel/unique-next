<?php

namespace App\Domain\Feed\Services;

use App\Domain\Catalog\Actions\ResolveCatalogProductHrefAction;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Support\CatalogQuery;
use App\Domain\Catalog\Support\CategoryTreeBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class MaxFullProduct
{
    public function __construct(
        private readonly CategoryTreeBuilder $categories,
        private readonly FeedSources $sources,
        private readonly CatalogQuery $catalog,
    ) {}

    public function query(): Builder
    {
        return Product::query()->with([
            'category', 'productStatus', 'equipmentAvailability', 'equipmentState', 'region',
            'regions' => fn ($relation) => $relation->orderBy('regions.id'),
            'tags' => fn ($relation) => $relation->orderBy('tags.id'),
            'images' => fn ($relation) => $relation->orderBy('product_images.id'),
            'mainCharacteristics', 'mainInfo', 'complectation', 'technicalCharacteristics', 'additionalInfo',
            'check.status', 'dismantling.status', 'loading.status',
        ]);
    }

    public function records(Collection $products): iterable
    {
        if ($products->isEmpty()) {
            return;
        }
        $ids = $products->pluck('id')->all();
        $publicCards = $this->catalog->detailQuery()->whereKey($ids)->pluck('products.id')->flip();
        $publicList = $this->catalog->baseQuery()->whereKey($ids)->pluck('products.id')->flip();
        foreach ($products as $product) {
            yield $this->export($product, $publicCards->has($product->id), $publicList->has($product->id));
        }
    }

    public function export(Product $product, bool $isPublic, bool $isInPublicCatalog): array
    {
        $status = $product->productStatus?->name;
        $amount = $isPublic && $product->show_price && $status === 'В продаже' && $product->price !== null
            ? (float) $product->price : null;
        $category = $product->category;
        $regions = $product->regions;
        if ($regions->isEmpty() && $product->region !== null) {
            $regions = collect([$product->region]);
        }

        $contentBlocks = [];
        foreach ([
            ['main_characteristics', 'Основные характеристики', $product->mainCharacteristics?->content],
            ['main_info', 'Основная информация', $product->mainInfo?->content],
            ['complectation', 'Комплектация', $product->complectation?->content],
            ['technical_characteristics', 'Технические характеристики', $product->technicalCharacteristics?->content],
            ['additional_info', 'Дополнительная информация', $product->additionalInfo?->content],
        ] as [$type, $title, $html]) {
            if (filled($html)) {
                $contentBlocks[] = ['type' => $type, 'title' => $title, 'content_html' => $html];
            }
        }

        $characteristics = [];
        foreach ($this->sources->structuredCharacteristics($product) as $item) {
            preg_match('~,[\s\x{00A0}]*(мм|см|м|м²|м³|км|мкм|кг|г|т|кН|Н|Вт|кВт|В|А|бар|МПа|Гц|об/мин|мм/мин|м/мин|град|°|шт\.?)$~uiD', $item['name'], $unit);
            $characteristics[] = [...$item, 'unit' => $unit[1] ?? null];
        }

        $photos = [];
        $videos = [];
        $cover = $this->publicUrl($this->sources->mediaUrl($product->og_image));
        $mainPhoto = null;
        foreach ($product->images as $media) {
            $url = $this->publicUrl($this->sources->photoUrl($media));
            if ($url === null) {
                continue;
            }

            if (str_starts_with(strtolower($media->mime_type ?? ''), 'video/')) {
                $videos[$url] = ['url' => $url];
            } else {
                $photos[] = [
                    'url' => $url,
                    'sort_order' => $media->sort_order,
                    'is_main' => $media->is_main,
                    'mime_type' => $media->mime_type,
                    'size_bytes' => $media->file_size,
                ];
                if ($media->is_main) {
                    $mainPhoto ??= $url;
                }
            }
        }
        if ($photos === [] && $cover !== null) {
            $photos[] = ['url' => $cover, 'sort_order' => null, 'is_main' => null, 'mime_type' => null, 'size_bytes' => null];
        }

        foreach ($this->sources->videos($product, includeVideoElements: true) as $link) {
            $url = $this->publicUrl($link, videoLink: true);
            if ($url !== null) {
                $videos[$url] = ['url' => $url];
            }
        }

        return [
            'id' => (int) $product->getKey(),
            'sku' => $product->sku,
            'name' => $product->title ?? $product->name,
            'url' => $isPublic
                ? $this->publicUrl(rtrim((string) config('app.url'), '/').(new ResolveCatalogProductHrefAction($this->categories))->execute($product))
                : null,
            'category' => $category ? [
                'id' => (int) $category->getKey(),
                'name' => $category->name,
                'path' => $this->categories->path($category),
                'title' => $category->title ?? $category->name,
                'url' => rtrim((string) config('app.url'), '/').$this->categories->href($category),
                'ancestors' => array_map(
                    fn (array $ancestor): array => ['id' => $ancestor['id'], 'name' => $ancestor['name']],
                    $this->categories->breadcrumbs($category),
                ),
            ] : null,
            'price' => ['amount' => $amount, 'currency' => 'RUB', 'on_request' => $amount === null],
            'is_public' => $isPublic,
            'is_in_public_catalog' => $isInPublicCatalog,
            'listing_status' => $status,
            'equipment_status' => $product->panel_equipment_status,
            'availability' => $product->equipmentAvailability?->name,
            'condition' => $product->equipmentState?->name,
            'p_class' => preg_match('/\AP[1-5]\z/', $product->partnership_level ?? '') ? $product->partnership_level : null,
            'm_class' => preg_match('/\AM[1-5]\z/', $product->margin_level ?? '') ? $product->margin_level : null,
            'l_class' => preg_match('/\AL[1-5]\z/', $product->liquidity_level ?? '') ? $product->liquidity_level : null,
            'description' => $product->description,
            'locations' => $regions->pluck('name')->all(),
            'tags' => $product->tags->pluck('name')->all(),
            'characteristics' => $characteristics,
            'photos' => $photos,
            'videos' => array_values($videos),
            'created_at' => $product->created_at?->toIso8601String(),
            'published_at' => $product->published_at?->toIso8601String(),
            'updated_at' => $product->updated_at?->toIso8601String(),
            'content_blocks' => $contentBlocks,
            'service_conditions' => [
                'check' => $this->serviceCondition($product->check?->status?->name, $product->check?->comment),
                'dismantling' => $this->serviceCondition($product->dismantling?->status?->name, $product->dismantling?->comment),
                'loading' => $this->serviceCondition($product->loading?->status?->name, $product->loading?->comment),
            ],
            'cover_image_url' => $mainPhoto ?? $cover,
            'location_details' => $regions->map(fn ($region): array => ['id' => (int) $region->id, 'name' => $region->name])->all(),
            'availability_id' => $product->equipmentAvailability?->id,
            'condition_id' => $product->equipmentState?->id,
        ];
    }

    private function serviceCondition(?string $status, ?string $comment): ?array
    {
        $comment = filled($comment) ? $comment : null;

        return $status === null && $comment === null ? null : ['status' => $status, 'comment' => $comment];
    }

    private function publicUrl(?string $url, bool $videoLink = false): ?string
    {
        $parts = $url === null ? false : parse_url($url);
        if (! $parts || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $public = explode('#', explode('?', $url, 2)[0], 2)[0];
        if ($videoLink && in_array(strtolower($parts['host']), ['youtube.com', 'www.youtube.com'], true)) {
            parse_str($parts['query'] ?? '', $query);
            if (is_string($query['v'] ?? null) && preg_match('/\A[A-Za-z0-9_-]{11}\z/', $query['v'])) {
                $public .= '?v='.$query['v'];
            }
        }

        return $public;
    }
}
