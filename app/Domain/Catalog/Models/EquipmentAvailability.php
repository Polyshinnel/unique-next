<?php

namespace App\Domain\Catalog\Models;

use App\Domain\Catalog\Changes\TracksCatalogChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class EquipmentAvailability extends Model
{
    use TracksCatalogChanges;

    protected $table = 'equipment_availabilities';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'external_id',
        'name',
        'color',
    ];

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
