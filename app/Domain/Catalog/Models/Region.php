<?php

namespace App\Domain\Catalog\Models;

use App\Domain\Catalog\Changes\TracksCatalogChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

final class Region extends Model
{
    use TracksCatalogChanges;

    protected $table = 'regions';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'external_id',
        'name',
    ];

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'product_region');
    }
}
