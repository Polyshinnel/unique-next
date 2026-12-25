<?php

namespace App\Domain\Catalog\Changes;

enum CatalogChangeType: int
{
    case Created = 1;
    case Published = 2;
    case Updated = 3;
    case Hidden = 4;
    case Deleted = 5;

    public function label(): string
    {
        return strtolower($this->name);
    }
}
