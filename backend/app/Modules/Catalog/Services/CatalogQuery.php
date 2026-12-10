<?php

namespace App\Modules\Catalog\Services;

use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\SellerOffer;
use App\Modules\Sellers\Models\Store;
use Illuminate\Database\Eloquent\Builder;

/**
 * What customers may see, in one place:
 * - a product is visible when it is active;
 * - an offer is visible when it is active, on an active variant, and its
 *   store is visible (active store of an approved seller);
 * - an offer is buyable when it is visible and has stock available.
 */
class CatalogQuery
{
    /** @return Builder<SellerOffer> */
    public static function visibleOffers(): Builder
    {
        return SellerOffer::query()
            ->active()
            ->whereIn('seller_offers.store_id', Store::visible()->select('stores.id'))
            ->whereHas('variant', fn ($q) => $q->where('is_active', true));
    }

    /**
     * Active products, with min_price_minor / min_price_compare_minor /
     * offers_count over buyable offers, first image and brand.
     *
     * @return Builder<Product>
     */
    /**
     * Offers a customer can buy right now, joined to their variant as `pv`
     * (so callers can read pv.product_id).
     *
     * @return Builder<SellerOffer>
     */
    public static function buyableOffers(): Builder
    {
        return SellerOffer::query()
            ->join('product_variants as pv', 'pv.id', '=', 'seller_offers.product_variant_id')
            ->where('pv.is_active', true)
            ->where('seller_offers.status', 'active')
            ->whereIn('seller_offers.store_id', Store::visible()->select('stores.id'))
            ->whereRaw('(select coalesce(sum(i.quantity - i.reserved), 0) from inventory i where i.seller_offer_id = seller_offers.id) > 0');
    }

    public static function listing(?Category $category = null): Builder
    {
        $buyable = fn () => self::buyableOffers()->whereColumn('pv.product_id', 'products.id');

        return Product::query()
            ->active()
            ->select('products.*')
            ->addSelect([
                'min_price_minor' => $buyable()->selectRaw('min(seller_offers.price_minor)'),
                'min_price_compare_minor' => $buyable()->orderBy('seller_offers.price_minor')->limit(1)->select('seller_offers.compare_at_price_minor'),
                'offers_count' => $buyable()->selectRaw('count(*)'),
            ])
            ->when($category, fn ($q) => $q->whereIn('category_id', Category::subtreeOf($category)->where('is_active', true)->select('id')))
            ->with(['brand', 'images']);
    }
}
