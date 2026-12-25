<?php

namespace App\Domain\Feed\Services;

use App\Domain\Catalog\Actions\ResolveCatalogProductHrefAction;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Support\CategoryTreeBuilder;
use App\Domain\Contact\Models\Contact;
use Carbon\CarbonInterface;
use DOMDocument;
use DOMXPath;
use Generator;

final class FeedSources
{
    public const COLLECTIONS = [
        'products' => 'Объявления',
        'categories' => 'Категории',
        'photos' => 'Фотографии',
        'videos' => 'Видео',
        'characteristics' => 'Характеристики',
    ];

    private const PRODUCT_FIELDS = [
        'product.id' => 'ID объявления',
        'product.name' => 'Название',
        'product.title' => 'Публичный заголовок',
        'product.sku' => 'Артикул',
        'product.url' => 'Ссылка на объявление',
        'product.description' => 'Описание',
        'product.main_characteristics' => 'Основные характеристики (публичный текст)',
        'product.published_at' => 'Дата публикации',
        'product.status' => 'Статус объявления',
        'product.state' => 'Состояние оборудования',
        'product.availability' => 'Наличие оборудования',
        'product.price' => 'Публичная цена продажи',
        'product.price_visible' => 'Цена опубликована',
        'product.vendor' => 'Производитель',
        'product.model' => 'Модель',
        'product.country' => 'Страна производства',
    ];

    private const CATEGORY_FIELDS = [
        'category.id' => 'ID категории',
        'category.parent_id' => 'ID родительской категории',
        'category.name' => 'Название категории',
        'category.title' => 'Заголовок категории',
        'category.description' => 'Описание категории',
        'category.url' => 'Ссылка на категорию',
    ];

    private const ITEM_FIELDS = [
        'photos' => ['photo.url' => 'URL фотографии', 'photo.main' => 'Основная фотография'],
        'videos' => ['video.url' => 'URL видео'],
        'characteristics' => ['characteristic.name' => 'Название характеристики', 'characteristic.value' => 'Значение характеристики'],
    ];

    private ?Contact $company = null;

    private bool $loadedCompany = false;

    private ?Product $characteristicsProduct = null;

    private array $characteristics = [];

    public function __construct(
        private readonly CategoryTreeBuilder $categories,
        private readonly ResolveCatalogProductHrefAction $productHref,
    ) {}

    public static function options(array $context = []): array
    {
        $options = [
            'Константы' => ['constant' => 'Константа'],
            'Системные значения' => ['system.date' => 'Дата генерации', 'system.url' => 'Публичный адрес сайта'],
            'Компания' => [
                'company.address' => 'Адрес компании',
                'company.phone' => 'Телефон компании',
                'company.email' => 'Email компании',
                'company.inn' => 'ИНН компании',
                'company.ogrn' => 'ОГРН компании',
            ],
        ];

        if (in_array('products', $context, true)) {
            $options['Объявление и оборудование'] = self::PRODUCT_FIELDS;
        }
        if (array_intersect(['products', 'categories'], $context)) {
            $options['Категория'] = self::CATEGORY_FIELDS;
        }
        foreach (array_intersect(array_keys(self::ITEM_FIELDS), $context) as $collection) {
            $options[self::COLLECTIONS[$collection]] = self::ITEM_FIELDS[$collection];
        }

        return $options;
    }

    public static function collections(array $context): array
    {
        if (in_array('products', $context, true)) {
            return array_intersect_key(self::COLLECTIONS, array_flip(['photos', 'videos', 'characteristics']));
        }

        return $context === [] ? array_intersect_key(self::COLLECTIONS, array_flip(['products', 'categories'])) : [];
    }

    public function value(string $source, array $context, CarbonInterface $date): mixed
    {
        $product = $context['products'] ?? null;
        $category = str_starts_with($source, 'category.') ? ($context['categories'] ?? $product?->category) : null;
        $photo = $context['photos'] ?? null;
        $characteristic = $context['characteristics'] ?? [];
        $publicPrice = in_array($source, ['product.price', 'product.price_visible'], true)
            && $product?->show_price && $product->productStatus?->name === 'В продаже';

        return match ($source) {
            'system.date' => $date,
            'system.url' => $this->url('/'),
            'company.address' => $this->company()?->address,
            'company.phone' => $this->company()?->phone,
            'company.email' => $this->company()?->email,
            'company.inn' => $this->company()?->inn,
            'company.ogrn' => $this->company()?->ogrn,
            'product.id' => $product?->id,
            'product.name' => $product?->name,
            'product.title' => $product?->title ?: $product?->name,
            'product.sku' => $product?->sku,
            'product.url' => $product ? $this->url($this->productHref->execute($product)) : null,
            'product.description' => $product?->description,
            'product.main_characteristics' => $product?->mainCharacteristics?->content,
            'product.published_at' => $product?->published_at,
            'product.status' => $product?->productStatus?->name,
            'product.state' => $product?->equipmentState?->name,
            'product.availability' => $product?->equipmentAvailability?->name,
            'product.price' => $publicPrice ? $product->price : null,
            'product.price_visible' => $publicPrice && $product->price !== null,
            'product.vendor' => $this->characteristic($product, ['производитель', 'бренд', 'изготовитель', 'производитель / бренд']),
            'product.model' => $this->characteristic($product, ['модель', 'модель станка']),
            'product.country' => $this->characteristic($product, ['страна производства', 'страна-производитель', 'страна производитель']),
            'category.id' => $category?->id,
            'category.parent_id' => $category?->parent_id,
            'category.name' => $category?->name,
            'category.title' => $category?->title ?: $category?->name,
            'category.description' => $category?->description,
            'category.url' => $category ? $this->url($this->categories->href($category)) : null,
            'photo.url' => $photo instanceof ProductImage ? $this->photoUrl($photo) : $this->mediaUrl($photo),
            'photo.main' => $photo instanceof ProductImage ? $photo->is_main : true,
            'video.url' => $context['videos'] ?? null,
            'characteristic.name' => $characteristic['name'] ?? null,
            'characteristic.value' => $characteristic['value'] ?? null,
            default => null,
        };
    }

    public static function relations(array $node): array
    {
        $relations = match ($node['repeat'] ?? null) {
            'photos' => ['images'],
            'characteristics' => ['mainCharacteristics', 'technicalCharacteristics'],
            default => [],
        };

        $bindings = [$node['value'] ?? [], ...array_column($node['attributes'] ?? [], 'value')];
        foreach ($bindings as $binding) {
            $relations = [...$relations, ...match ($binding['source'] ?? null) {
                'product.status', 'product.price', 'product.price_visible' => ['productStatus'],
                'product.state' => ['equipmentState'],
                'product.availability' => ['equipmentAvailability'],
                'product.main_characteristics' => ['mainCharacteristics'],
                'product.vendor', 'product.model', 'product.country' => ['mainCharacteristics', 'technicalCharacteristics'],
                'product.url', 'category.id', 'category.parent_id', 'category.name', 'category.title',
                'category.description', 'category.url' => ['category'],
                default => [],
            }];
        }

        foreach ($node['children'] ?? [] as $child) {
            $relations = [...$relations, ...self::relations($child)];
        }

        return array_unique($relations);
    }

    public function productItems(string $collection, Product $product): iterable
    {
        return match ($collection) {
            'photos' => $this->photos($product),
            'videos' => $this->videos($product),
            'characteristics' => $this->characteristics($product),
        };
    }

    private function company(): ?Contact
    {
        if (! $this->loadedCompany) {
            $this->company = Contact::query()->oldest('id')->first();
            $this->loadedCompany = true;
        }

        return $this->company;
    }

    private function url(string $path): string
    {
        return rtrim((string) config('app.url'), '/').'/'.ltrim($path, '/');
    }

    public function mediaUrl(?string $path): ?string
    {
        if (blank($path)) {
            return null;
        }
        if (preg_match('~^https?://~i', $path)) {
            return $path;
        }
        if (str_starts_with($path, '//') || preg_match('~[:\\\\\x00-\x1f]|(?:^|/)\.\.(?:/|$)~', $path)) {
            return null;
        }

        return $this->url(str_starts_with($path, '/') ? $path : '/storage/'.$path);
    }

    public function photoUrl(ProductImage $photo): ?string
    {
        return $this->mediaUrl($photo->file_path ?: $photo->file_url);
    }

    private function photos(Product $product): Generator
    {
        $found = false;
        foreach ($product->images->sortBy([['sort_order', 'asc'], ['id', 'asc']]) as $photo) {
            if ($this->photoUrl($photo) !== null) {
                $found = true;
                yield $photo;
            }
        }
        if (! $found && $this->mediaUrl($product->og_image) !== null) {
            yield $product->og_image;
        }
    }

    public function videos(Product $product, bool $includeVideoElements = false): array
    {
        $links = [];
        $selector = '//iframe[@src] | //video[@src] | //video/source[@src] | //a[@href]';
        foreach ($this->html($product->description)?->query($selector) ?: [] as $node) {
            $link = $node->getAttribute($node->nodeName === 'a' ? 'href' : 'src');
            $host = strtolower((string) parse_url($link, PHP_URL_HOST));
            if (preg_match('~^https?://~i', $link) && in_array($host, ['youtube.com', 'www.youtube.com', 'youtu.be', 'rutube.ru', 'vkvideo.ru', 'www.vkvideo.ru'], true)) {
                $links[$link] = $link;
            } elseif ($includeVideoElements && in_array($node->nodeName, ['video', 'source'], true)) {
                $url = $this->mediaUrl($link);
                if ($url !== null) {
                    $links[$url] = $url;
                }
            }
        }

        return array_values($links);
    }

    private function characteristic(?Product $product, array $names): ?string
    {
        if ($product !== null) {
            foreach ($this->characteristics($product) as $item) {
                if (in_array(mb_strtolower($item['name']), $names, true)) {
                    return $item['value'];
                }
            }
        }

        return null;
    }

    private function characteristics(Product $product): array
    {
        if ($this->characteristicsProduct === $product) {
            return $this->characteristics;
        }

        $this->characteristicsProduct = $product;

        return $this->characteristics = $this->readCharacteristics($product, structuredOnly: false);
    }

    /** @return list<array{name: string, value: string}> */
    public function structuredCharacteristics(Product $product): array
    {
        return $this->readCharacteristics($product, structuredOnly: true);
    }

    private function readCharacteristics(Product $product, bool $structuredOnly): array
    {
        $items = [];
        $selector = $structuredOnly
            ? '//tr | //li[not(ancestor::td) and not(ancestor::th) and not(.//li)] | //p[not(ancestor::td) and not(ancestor::th) and not(ancestor::li)]'
            : '//tr | //li | //p[not(ancestor::td) and not(ancestor::li)]';
        foreach ([$product->mainCharacteristics?->content, $product->technicalCharacteristics?->content] as $content) {
            foreach ($this->html($content)?->query($selector) ?: [] as $row) {
                if ($row->nodeName === 'tr') {
                    $cells = (new DOMXPath($row->ownerDocument))->query('./th | ./td', $row);
                    if ($cells->length !== 2 || $cells->item(1)->nodeName !== 'td') {
                        continue;
                    }
                    $parts = [$cells->item(0)->textContent, $cells->item(1)->textContent];
                } elseif ($structuredOnly) {
                    $parts = preg_split('/\t+/u', trim($row->textContent), 2);
                } else {
                    $parts = preg_split('/\s*[:：]\s*/u', trim($row->textContent), 2);
                }

                if (count($parts) === 2 && trim($parts[0]) !== '' && trim($parts[1]) !== '') {
                    $name = trim($parts[0]);
                    $item = ['name' => $name, 'value' => trim($parts[1])];
                    if ($structuredOnly) {
                        $items[] = $item;
                    } else {
                        $items[mb_strtolower($name)] ??= $item;
                    }
                }
            }
        }

        return array_values($items);
    }

    private function html(?string $content): ?DOMXPath
    {
        if (blank($content)) {
            return null;
        }

        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.mb_scrub($content), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }
}
