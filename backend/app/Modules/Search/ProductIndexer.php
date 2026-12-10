<?php

namespace App\Modules\Search;

use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductAttributeValue;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Catalog\Services\CatalogQuery;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the Meilisearch "products" index in step with the catalog. Only
 * active products are indexed; everything else is removed. The index holds
 * normalized Arabic text for matching, and the fields filters and sorting
 * need. Prices shown to customers are always re-read from the database.
 */
class ProductIndexer
{
    public const INDEX = 'products';

    /** Words people use for the same thing. Normalized, like queries. */
    private const SYNONYMS = [
        'موبايل' => ['هاتف', 'جوال', 'phone', 'mobile'],
        'هاتف' => ['موبايل', 'جوال', 'phone'],
        'جوال' => ['هاتف', 'موبايل'],
        'phone' => ['هاتف', 'موبايل'],
        'لابتوب' => ['حاسوب', 'laptop'],
        'حاسوب' => ['لابتوب', 'كمبيوتر', 'laptop'],
        'laptop' => ['لابتوب', 'حاسوب'],
        'سماعه' => ['سماعات', 'headphones'],
        'سماعات' => ['سماعه', 'headphones'],
        'headphones' => ['سماعات'],
        'طنجره' => ['طناجر'],
        'طناجر' => ['طنجره'],
    ];

    public function __construct(private readonly MeiliClient $meili) {}

    public function configure(): void
    {
        $this->meili->configure(self::INDEX, [
            'searchableAttributes' => ['search_name', 'name_ar', 'name_en', 'search_brand', 'search_category', 'search_extra'],
            'filterableAttributes' => ['category_ids', 'brand_slug', 'store_ids', 'min_price', 'in_stock'],
            'sortableAttributes' => ['min_price', 'published_at', 'popularity'],
            'rankingRules' => ['words', 'typo', 'proximity', 'attribute', 'sort', 'exactness', 'popularity:desc'],
            'displayedAttributes' => ['id', 'slug', 'name_ar', 'name_en'],
            'synonyms' => self::SYNONYMS,
            // Arabic words are short: allow one typo from 4 letters.
            'typoTolerance' => ['minWordSizeForTypos' => ['oneTypo' => 4, 'twoTypos' => 8]],
            'faceting' => ['maxValuesPerFacet' => 50],
            'pagination' => ['maxTotalHits' => 2000],
        ]);
    }

    /** Clears and re-indexes every active product. */
    public function rebuild(): int
    {
        $this->configure();
        $this->meili->clear(self::INDEX);
        $count = 0;
        Product::active()->select('id')->orderBy('id')->chunkById(200, function (Collection $chunk) use (&$count) {
            $count += $this->sync($chunk->pluck('id')->all());
        });

        return $count;
    }

    /**
     * Re-reads the given products: active ones are (re)indexed, the rest
     * removed. Returns how many were indexed.
     *
     * @param  list<int>  $ids
     */
    public function sync(array $ids): int
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return 0;
        }

        $products = CatalogQuery::listing()
            ->whereIn('products.id', $ids)
            ->with(['category', 'brand', 'variants' => fn ($q) => $q->where('is_active', true), 'attributeValues.attribute'])
            ->withCount('favorites')
            ->get()
            ->keyBy('id');

        $stores = CatalogQuery::buyableOffers()
            ->whereIn('pv.product_id', $products->keys())
            ->select('pv.product_id', 'seller_offers.store_id', 'seller_offers.price_minor', 'seller_offers.compare_at_price_minor')
            ->get()
            ->groupBy('product_id');

        $categories = Category::whereIn('id', $products->flatMap(fn (Product $p) => $p->category->lineageIds())->unique())
            ->get(['id', 'name_ar', 'name_en'])
            ->keyBy('id');

        $documents = $products->map(function (Product $p) use ($stores, $categories) {
            $offers = $stores->get($p->id, collect());
            $lineage = $p->category->lineageIds();
            $discount = $offers->map(fn ($o) => $o->compare_at_price_minor ? (int) round(100 * (1 - $o->price_minor / $o->compare_at_price_minor)) : 0)->max() ?? 0;
            $extra = collect([
                ...$p->variants->pluck('sku'),
                ...$p->variants->pluck('title_ar'),
                ...$p->variants->flatMap(fn (ProductVariant $v) => array_values($v->options ?? [])),
                ...$p->attributeValues->filter(fn (ProductAttributeValue $v) => $v->value_text !== null)->pluck('value_text'),
            ])->filter()->unique()->implode(' ');

            return [
                'id' => $p->id,
                'slug' => $p->slug,
                'name_ar' => $p->name_ar,
                'name_en' => $p->name_en,
                'search_name' => ArabicNormalizer::normalize($p->name_ar.' '.$p->name_en),
                'search_brand' => ArabicNormalizer::normalize($p->brand ? $p->brand->name_ar.' '.$p->brand->name_en : ''),
                'search_category' => ArabicNormalizer::normalize(collect($lineage)->map(fn ($id) => ($categories[$id]->name_ar ?? '').' '.($categories[$id]->name_en ?? ''))->implode(' ')),
                'search_extra' => ArabicNormalizer::normalize($extra),
                'brand_slug' => $p->brand?->slug,
                'category_ids' => $lineage,
                'store_ids' => $offers->pluck('store_id')->unique()->values()->all(),
                'min_price' => $p->min_price_minor !== null ? (int) $p->min_price_minor : null,
                'in_stock' => $p->min_price_minor !== null,
                'max_discount' => $discount,
                'published_at' => $p->published_at?->getTimestamp() ?? 0,
                // No sales yet: more stores selling it and more people saving it.
                'popularity' => (int) $p->offers_count * 10 + (int) $p->favorites_count,
            ];
        })->values()->all();

        $this->meili->upsert(self::INDEX, $documents);
        $this->meili->delete(self::INDEX, array_values(array_diff($ids, $products->keys()->all())));

        return count($documents);
    }

    /**
     * Product ids touched by a change to offers of these stores (store or
     * seller suspended, store closed...).
     *
     * @param  list<int>  $storeIds
     * @return list<int>
     */
    public static function productIdsForStores(array $storeIds): array
    {
        return DB::table('seller_offers')
            ->join('product_variants', 'product_variants.id', '=', 'seller_offers.product_variant_id')
            ->whereIn('seller_offers.store_id', $storeIds)
            ->distinct()
            ->pluck('product_variants.product_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
