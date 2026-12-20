<?php

namespace App\Domain\Catalog\Import\Support;

use App\Domain\Catalog\Import\Data\AdvertisementData;
use InvalidArgumentException;

final class MarketingClassification
{
    /** @return array<string, ?string> */
    public static function attributes(AdvertisementData $advertisement): array
    {
        foreach (['partnership_level' => 'P', 'margin_level' => 'M', 'liquidity_level' => 'L'] as $field => $prefix) {
            if (! array_key_exists($field, $advertisement->marketingClassification)) {
                continue;
            }

            $value = $advertisement->marketingClassification[$field];

            if ($value !== null && ! preg_match('/^'.$prefix.'[1-5]$/D', $value)) {
                throw new InvalidArgumentException(sprintf('Invalid %s [%s].', $field, $value));
            }
        }

        return $advertisement->marketingClassification;
    }
}
