<?php

namespace App\Modules\Search;

use App\Modules\Catalog\Models\Brand;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Favorite;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductAttributeValue;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Catalog\Models\SellerOffer;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Sellers\Models\Seller;
use App\Modules\Sellers\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Collects which products a request changed (a price, stock, a store being
 * suspended...) and re-indexes them once, after the response is sent. Search
 * being down never breaks a write: failures are logged, and
 * `php artisan search:reindex` rebuilds everything.
 */
class PendingSearchSync
{
    /** @var array<int, true> */
    private array $products = [];

    /** @var array<int, true> */
    private array $stores = [];

    public function __construct(private readonly ProductIndexer $indexer) {}

    /** Wires model events to this collector. Called once at boot. */
    public static function listen(): void
    {
        $sync = fn () => app(self::class);
        $variantProduct = fn (?int $variantId) => $variantId ? (int) DB::table('product_variants')->where('id', $variantId)->value('product_id') : null;

        foreach (['saved', 'deleted'] as $event) {
            Product::$event(fn (Product $p) => $sync()->product($p->id));
            ProductVariant::$event(fn (ProductVariant $v) => $sync()->product($v->product_id));
            ProductAttributeValue::$event(fn (ProductAttributeValue $v) => $sync()->product($v->product_id));
            SellerOffer::$event(fn (SellerOffer $o) => $sync()->product($variantProduct($o->product_variant_id)));
            InventoryItem::$event(fn (InventoryItem $i) => $sync()->product($variantProduct(
                (int) DB::table('seller_offers')->where('id', $i->seller_offer_id)->value('product_variant_id'),
            )));
        }
        Favorite::created(fn (Favorite $f) => $sync()->product($f->product_id));
        Favorite::deleted(fn (Favorite $f) => $sync()->product($f->product_id));

        Store::saved(function (Store $s) use ($sync) {
            if ($s->wasChanged(['status', 'name']) || $s->wasRecentlyCreated) {
                $sync()->store($s->id);
            }
        });
        Seller::saved(function (Seller $s) use ($sync) {
            if ($s->wasChanged('status')) {
                $s->stores()->pluck('id')->each(fn ($id) => $sync()->store((int) $id));
            }
        });
        Brand::saved(function (Brand $b) use ($sync) {
            if ($b->wasChanged(['name_ar', 'name_en', 'slug', 'is_active'])) {
                $b->products()->pluck('id')->each(fn ($id) => $sync()->product((int) $id));
            }
        });
        Category::saved(function (Category $c) use ($sync) {
            if ($c->wasChanged(['name_ar', 'name_en', 'is_active', 'parent_id', 'path'])) {
                Product::whereIn('category_id', Category::subtreeOf($c)->select('id'))->pluck('id')->each(fn ($id) => $sync()->product((int) $id));
            }
        });
    }

    public function product(?int $id): void
    {
        if ($id) {
            $this->products[$id] = true;
        }
    }

    public function store(int $id): void
    {
        $this->stores[$id] = true;
    }

    public function isEmpty(): bool
    {
        return $this->products === [] && $this->stores === [];
    }

    public function flush(): void
    {
        if ($this->isEmpty() || ! config('services.meilisearch.sync')) {
            $this->products = $this->stores = [];

            return;
        }

        $ids = array_keys($this->products);
        if ($this->stores !== []) {
            $ids = [...$ids, ...ProductIndexer::productIdsForStores(array_keys($this->stores))];
        }
        $this->products = $this->stores = [];

        try {
            foreach (array_chunk(array_values(array_unique($ids)), 200) as $chunk) {
                $this->indexer->sync($chunk);
            }
        } catch (Throwable $e) {
            Log::warning('[search] index sync failed; run php artisan search:reindex', ['error' => $e->getMessage(), 'products' => count($ids)]);
        }
    }
}
