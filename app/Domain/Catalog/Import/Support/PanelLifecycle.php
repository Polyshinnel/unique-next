<?php

namespace App\Domain\Catalog\Import\Support;

use App\Domain\Catalog\Import\Data\AdvertisementData;

final class PanelLifecycle
{
    /** @return array<string, bool|string|null> */
    public static function attributes(AdvertisementData $advertisement): array
    {
        if ($advertisement->equipmentStatus === null) {
            return [];
        }

        return [
            'panel_equipment_status' => $advertisement->equipmentStatus,
        ];
    }
}
