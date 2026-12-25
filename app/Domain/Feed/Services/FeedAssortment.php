<?php

namespace App\Domain\Feed\Services;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Support\CatalogQuery;
use App\Domain\Catalog\Support\CategoryTreeBuilder;
use Illuminate\Database\Eloquent\Builder;

final class FeedAssortment
{
    public function __construct(private readonly CatalogQuery $catalog) {}

    public function query(array $filters): Builder
    {
        $query = $this->catalog->baseQuery();
        if ($filters['exclude'] ?? []) {
            $query->whereNotIn('products.id', $filters['exclude']);
        }

        return $query->where(function (Builder $selection) use ($filters): void {
            $selection->where(function (Builder $general) use ($filters): void {
                $general->whereRaw('1 = 1');
                if (($filters['category_descendants'] ?? false) && ($filters['categories'] ?? [])) {
                    $tree = app(CategoryTreeBuilder::class);
                    $filters['categories'] = array_unique(array_merge(
                        $filters['categories'],
                        ...array_map(fn ($id) => $tree->descendantIds((int) $id), $filters['categories']),
                    ));
                }

                foreach ([
                    'partnership' => 'partnership_level',
                    'states' => 'equipment_state_id',
                    'availability' => 'equipment_availability_id',
                    'categories' => 'category_id',
                ] as $key => $column) {
                    if ($filters[$key] ?? []) {
                        $general->whereIn('products.'.$column, $filters[$key]);
                    }
                }

                if ($filters['product_statuses'] ?? []) {
                    $this->applyProductStatuses($general, $filters['product_statuses']);
                }

                match ($filters['activation'] ?? 'any') {
                    'yes' => $general->where('products.panel_manually_activated', true),
                    'no' => $general->where('products.panel_manually_activated', false),
                    'unset' => $general->whereNull('products.panel_manually_activated'),
                    default => null,
                };

                if ($filters['matrix'] ?? []) {
                    $general->where(function (Builder $pairs) use ($filters): void {
                        foreach ($filters['matrix'] as $pair) {
                            [$margin, $liquidity] = explode(':', $pair);
                            $pairs->orWhere(fn (Builder $item) => $item
                                ->where('products.margin_level', $margin)
                                ->where('products.liquidity_level', $liquidity));
                        }
                    });
                }
            });

            if ($filters['include'] ?? []) {
                $selection->orWhereIn('products.id', $filters['include']);
            }
        });
    }

    public function selected(array $filters): Builder
    {
        $query = $this->query($filters)->orderBy('products.id');

        if (isset($filters['limit'])) {
            $query->limit($filters['limit']);
        }

        return $query;
    }

    private function applyProductStatuses(Builder $query, array $statuses): void
    {
        $ids = [];
        $names = [];
        foreach ($statuses as $status) {
            if (str_starts_with((string) $status, 'name:')) {
                $names[] = substr($status, 5);
            } else {
                $ids[] = $status;
            }
        }

        $query->where(function (Builder $statuses) use ($ids, $names): void {
            if ($ids !== []) {
                $statuses->whereIn('products.product_status_id', $ids);
            }
            if ($names !== []) {
                $statuses->orWhereHas('productStatus', fn (Builder $status) => $status->whereIn('name', $names));
            }
        });
    }

    public function search(string $term, int $page, array $onlyIds = []): array
    {
        $term = mb_substr(trim($term), 0, 150);
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
        $query = $this->catalog->baseQuery()->orderBy('products.id');
        if ($onlyIds !== []) {
            $query->whereKey($onlyIds);
        }
        if ($term !== '') {
            $query->where(function (Builder $query) use ($term, $like): void {
                $query->whereRaw("products.name LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("products.title LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("products.sku LIKE ? ESCAPE '!'", [$like]);
                if (ctype_digit($term) && strlen($term) < 19) {
                    $query->orWhere('products.id', $term)->orWhere('products.external_id', $term);
                }
            });
        }

        $results = $query->simplePaginate(20, ['products.id', 'external_id', 'title', 'name', 'sku'], 'page', max(1, min($page, 100000)));

        return [
            'items' => $results->getCollection()->map(fn (Product $product) => [
                'id' => $product->id,
                'title' => $product->title ?: $product->name,
                'details' => '#'.$product->id.($product->sku ? ' · '.$product->sku : '')
                    .($product->external_id ? ' · Panel #'.$product->external_id : ''),
            ])->all(),
            'more' => $results->hasMorePages(),
        ];
    }
}
