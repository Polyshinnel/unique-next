<?php

namespace App\Domain\Catalog\Models;

use App\Domain\Catalog\Changes\TracksCatalogChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class DismantleStatus extends Model
{
    use TracksCatalogChanges;

    protected $table = 'dismantle_statuses';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'external_id',
        'name',
    ];

    public function dismantlings(): HasMany
    {
        return $this->hasMany(ProductDismantling::class);
    }
}
