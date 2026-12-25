<?php

namespace App\Domain\Catalog\Changes;

use App\Domain\Catalog\Models\Product;
use App\Domain\Feed\Services\MaxFullProduct;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use LogicException;

final class CatalogChangeLog
{
    public const RETENTION_DAYS = 90;

    private const VALUE_FIELDS = [
        'sku', 'name', 'category', 'price', 'margin_class', 'liquidity_class',
        'listing_status', 'equipment_status', 'availability', 'condition',
        'is_public', 'is_in_public_catalog', 'url', 'availability_id', 'condition_id',
    ];

    private const HASH_FIELDS = [
        'description', 'content_blocks', 'characteristics', 'photos', 'videos',
        'cover_image_url', 'tags', 'locations', 'location_details', 'service_conditions',
        'published_at',
    ];

    private ?array $before = null;

    public function transaction(callable $operation): mixed
    {
        if ($this->before !== null) {
            return $operation();
        }

        return DB::transaction(function () use ($operation): mixed {
            // Hold the writer lock through commit so event IDs follow commit order.
            $state = self::stateQuery();
            if ($state->lockForUpdate()->first() === null) {
                throw new LogicException('Catalog change log state is missing.');
            }

            $this->before = [];
            try {
                $result = $operation();
                $this->record();

                return $result;
            } finally {
                $this->before = null;
            }
        });
    }

    public static function stateQuery(): QueryBuilder
    {
        return DB::table('catalog_change_log_state')->where('id', 1);
    }

    public function capture(Builder $products): void
    {
        $export = app(MaxFullProduct::class);
        $export->query()
            ->whereIn('products.id', (clone $products)->select('products.id'))
            ->chunkById(250, function ($batch) use ($export): void {
                $batch = $batch->reject(fn (Product $product): bool => array_key_exists($product->id, $this->before));
                foreach ($export->records($batch) as $record) {
                    $this->before[$record['id']] = $this->normalize($record);
                }
            });
    }

    public function captureProduct(int $id): void
    {
        if (array_key_exists($id, $this->before)) {
            return;
        }

        $this->capture(Product::query()->whereKey($id));
        $this->before[$id] ??= null;
    }

    public function captureCreation(int $id): void
    {
        if (! array_key_exists($id, $this->before)) {
            $this->before[$id] = null;
        }
    }

    private function record(): void
    {
        if ($this->before === []) {
            return;
        }

        $export = app(MaxFullProduct::class);
        $lastId = null;
        $ids = array_keys($this->before);
        sort($ids, SORT_NUMERIC);
        foreach (array_chunk($ids, 250) as $batch) {
            $after = [];
            foreach ($export->records($export->query()->whereKey($batch)->get()) as $record) {
                $after[$record['id']] = $this->normalize($record);
            }

            foreach ($batch as $id) {
                $lastId = $this->recordProduct($id, $this->before[$id], $after[$id] ?? null) ?? $lastId;
            }
        }
        if ($lastId !== null) {
            self::stateQuery()->update(['last_event_id' => $lastId]);
        }
    }

    private function normalize(array $record): array
    {
        $values = array_intersect_key($record, array_flip(self::VALUE_FIELDS));
        if ($record['category'] !== null) {
            $values['category'] = array_intersect_key($record['category'], array_flip(['id', 'name']));
        }

        foreach (['tags', 'locations', 'location_details'] as $field) {
            usort($record[$field], fn ($left, $right): int => self::json($left) <=> self::json($right));
        }
        $record['photos'] = array_map(
            fn (array $photo): array => ['url' => $photo['url'], 'is_main' => $photo['is_main'] ?? false],
            $record['photos'],
        );
        $hashes = [];
        foreach (self::HASH_FIELDS as $field) {
            $hashes[$field] = hash('sha256', self::json($record[$field]));
        }
        // Category metadata can change while the compact id/name pair stays the same.
        $hashes['category'] = hash('sha256', self::json($record['category']));

        return ['values' => $values, 'hashes' => $hashes];
    }

    private function recordProduct(int $id, ?array $before, ?array $after): ?int
    {
        if ($before === $after) {
            return null;
        }

        $changes = [];
        $changed = [];
        foreach (self::VALUE_FIELDS as $field) {
            $old = $before['values'][$field] ?? null;
            $new = $after['values'][$field] ?? null;
            if ($old !== $new || $before === null || $after === null) {
                $changes[$field] = ['old' => $old, 'new' => $new];
                $changed[] = $field;
            }
        }
        foreach ([...self::HASH_FIELDS, 'category'] as $field) {
            if (($before['hashes'][$field] ?? null) !== ($after['hashes'][$field] ?? null)
                && ! in_array($field, $changed, true)) {
                $changed[] = $field;
            }
        }

        $type = match (true) {
            $before === null => CatalogChangeType::Created,
            $after === null => CatalogChangeType::Deleted,
            $before['values']['is_in_public_catalog'] !== $after['values']['is_in_public_catalog'] => $after['values']['is_in_public_catalog'] ? CatalogChangeType::Published : CatalogChangeType::Hidden,
            $before['values']['is_public'] !== $after['values']['is_public'] => $after['values']['is_public'] ? CatalogChangeType::Published : CatalogChangeType::Hidden,
            default => CatalogChangeType::Updated,
        };

        return DB::table('catalog_change_events')->insertGetId([
            'product_id' => $id,
            'sku' => ($after ?? $before)['values']['sku'],
            'event_type' => $type->value,
            'changes' => self::json((object) $changes),
            'changed_fields' => self::json($changed),
            'created_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
