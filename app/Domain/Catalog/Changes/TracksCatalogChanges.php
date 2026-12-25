<?php

namespace App\Domain\Catalog\Changes;

use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\CheckStatus;
use App\Domain\Catalog\Models\DismantleStatus;
use App\Domain\Catalog\Models\EquipmentAvailability;
use App\Domain\Catalog\Models\EquipmentState;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductStatus;
use App\Domain\Catalog\Models\Region;
use App\Domain\Catalog\Models\ShipmentStatus;
use App\Domain\Catalog\Models\Tag;
use App\Domain\Catalog\Support\CategoryTreeBuilder;

trait TracksCatalogChanges
{
    public function save(array $options = [])
    {
        if (! $this instanceof Product && (! $this->exists || ! $this->isDirty(
            $this instanceof Category ? ['name', 'slug', 'parent_id', 'title'] : 'name',
        ))) {
            return parent::save($options);
        }

        $log = app(CatalogChangeLog::class);

        return $log->transaction(function () use ($log, $options) {
            $creating = ! $this->exists;
            if (! $creating) {
                $this->captureCatalogProducts($log);
            }

            $saved = parent::save($options);
            if ($creating && $saved && $this instanceof Product) {
                $log->captureCreation($this->id);
            }

            return $saved;
        });
    }

    public function delete()
    {
        if (! $this->exists) {
            return parent::delete();
        }

        $log = app(CatalogChangeLog::class);

        return $log->transaction(function () use ($log) {
            $this->captureCatalogProducts($log);

            return parent::delete();
        });
    }

    private function captureCatalogProducts(CatalogChangeLog $log): void
    {
        $id = $this->getKey();
        if ($this instanceof Product) {
            $log->captureProduct($id);

            return;
        }

        $products = Product::query();
        $affected = match (true) {
            $this instanceof Category => $products->whereIn('category_id', [
                $id, ...app(CategoryTreeBuilder::class)->descendantIds($id),
            ]),
            $this instanceof ProductStatus => $products->where('product_status_id', $id),
            $this instanceof EquipmentAvailability => $products->where('equipment_availability_id', $id),
            $this instanceof EquipmentState => $products->where('equipment_state_id', $id),
            $this instanceof Region => $products->where(fn ($query) => $query
                ->where('region_id', $id)->orWhereHas('regions', fn ($regions) => $regions->whereKey($id))),
            $this instanceof Tag => $products->whereHas('tags', fn ($tags) => $tags->whereKey($id)),
            $this instanceof CheckStatus => $products->whereHas('check', fn ($query) => $query->where('check_status_id', $id)),
            $this instanceof DismantleStatus => $products->whereHas('dismantling', fn ($query) => $query->where('dismantle_status_id', $id)),
            $this instanceof ShipmentStatus => $products->whereHas('loading', fn ($query) => $query->where('shipment_status_id', $id)),
        };

        $log->capture($affected);
    }
}
