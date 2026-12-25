<?php

namespace App\Domain\Catalog\Models;

use App\Domain\Catalog\Changes\TracksCatalogChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

final class Tag extends Model
{
    use TracksCatalogChanges;

    protected $table = 'tags';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
    ];

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'product_tag');
    }
}
