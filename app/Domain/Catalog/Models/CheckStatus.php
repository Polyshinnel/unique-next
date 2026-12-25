<?php

namespace App\Domain\Catalog\Models;

use App\Domain\Catalog\Changes\TracksCatalogChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class CheckStatus extends Model
{
    use TracksCatalogChanges;

    protected $table = 'check_statuses';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'external_id',
        'name',
        'color',
    ];

    public function checks(): HasMany
    {
        return $this->hasMany(ProductCheck::class);
    }
}
