<?php

namespace App\Modules\Checkout\Services;

use App\Modules\Search\ArabicNormalizer;
use App\Modules\Sellers\Models\Store;

/**
 * Delivery price and estimate per store, until delivery zones arrive in
 * Phase 7: one price within the store's city, another between cities, free
 * above a threshold. Values in config/market.php (delivery).
 */
class DeliveryQuote
{
    /** @return array{shipping_minor: int, days: int, same_city: bool} */
    public function forStore(Store $store, string $city, int $subtotal, int $handlingDays): array
    {
        $config = config('market.delivery');
        $same = ArabicNormalizer::normalize($store->city) === ArabicNormalizer::normalize($city);
        $price = $same ? $config['same_city_minor'] : $config['other_city_minor'];
        if ($config['free_over_minor'] !== null && $subtotal >= $config['free_over_minor']) {
            $price = 0;
        }

        return [
            'shipping_minor' => $price,
            'days' => $handlingDays + ($same ? $config['same_city_days'] : $config['other_city_days']),
            'same_city' => $same,
        ];
    }
}
