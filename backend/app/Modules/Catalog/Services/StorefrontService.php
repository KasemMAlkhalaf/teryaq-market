<?php

namespace App\Modules\Catalog\Services;

use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Favorite;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductAttribute;
use App\Modules\Catalog\Models\ProductAttributeValue;
use App\Modules\Identity\Models\User;
use App\Modules\Sellers\Models\Store;
use App\Shared\Support\ImageUpload;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** The customer-facing pages built from the catalog: home, similar products, comparison. */
class StorefrontService
{
    public const COMPARE_MAX = 4;

    /** @return array<string, mixed> */
    public function home(?User $user): array
    {
        $inStock = fn () => CatalogQuery::listing()->whereIn('products.id', CatalogQuery::buyableOffers()->select('pv.product_id'));

        $discounted = $inStock()
            ->addSelect(['best_discount' => CatalogQuery::buyableOffers()
                ->whereColumn('pv.product_id', 'products.id')
                ->whereNotNull('seller_offers.compare_at_price_minor')
                ->selectRaw('max(round(100 * (1 - seller_offers.price_minor::numeric / seller_offers.compare_at_price_minor)))')])
            ->whereIn('products.id', CatalogQuery::buyableOffers()->whereNotNull('seller_offers.compare_at_price_minor')->select('pv.product_id'))
            ->orderByDesc('best_discount')
            ->limit(10)
            ->get();

        return [
            'banners' => config('market.home.banners'),
            'categories' => Category::where('is_active', true)->whereNull('parent_id')->orderBy('sort_order')->get(['id', 'slug', 'name_ar', 'name_en', 'icon', 'image_path'])
                ->map(fn (Category $c) => ['id' => $c->id, 'slug' => $c->slug, 'name_ar' => $c->name_ar, 'name_en' => $c->name_en, 'icon' => $c->icon, 'image_url' => ImageUpload::url($c->image_path)]),
            'daily_offers' => $discounted,
            'featured' => $inStock()->orderByDesc('published_at')->orderByDesc('products.id')->limit(10)->get(),
            'popular_stores' => $this->popularStores(),
            'recommended' => $this->recommended($user),
        ];
    }

    /** @return Collection<int, Product> same category (then its parent's), closest in price */
    public function similar(Product $product, int $limit = 8): Collection
    {
        $category = $product->category;
        $scope = $category->parent ?? $category;
        $price = CatalogQuery::listing()->whereKey($product->id)->first()?->min_price_minor;

        return CatalogQuery::listing($scope)
            ->whereKeyNot($product->id)
            ->when($price, fn ($q) => $q->orderByRaw('products.category_id = ? desc', [$category->id])
                ->orderByRaw('abs(coalesce((select min(so.price_minor) from seller_offers so join product_variants v on v.id = so.product_variant_id where v.product_id = products.id and so.deleted_at is null), 0) - ?) asc', [$price]))
            ->orderByDesc('published_at')
            ->limit($limit)
            ->get();
    }

    /**
     * Side by side: general rows (price, brand, warranty, availability) and
     * the specs their categories define as comparable. For each row, which
     * columns are best and whether the products differ.
     *
     * @param  list<string>  $slugs
     * @return array{products: Collection<int, Product>, rows: list<array<string, mixed>>}
     */
    public function compare(array $slugs): array
    {
        $slugs = array_values(array_unique($slugs));
        $found = CatalogQuery::listing()->whereIn('products.slug', $slugs)
            ->with(['category', 'attributeValues.attribute'])
            ->get()->keyBy('slug');
        $products = collect($slugs)->map(fn ($s) => $found->get($s))->filter()->values();
        if ($products->count() < 2) {
            throw ValidationException::withMessages(['products' => 'اختر منتجين منشورين على الأقل للمقارنة.']);
        }

        $warranty = CatalogQuery::visibleOffers()
            ->join('product_variants as pv', 'pv.id', '=', 'seller_offers.product_variant_id')
            ->whereIn('pv.product_id', $products->pluck('id'))
            ->groupBy('pv.product_id')
            ->selectRaw('pv.product_id, max(seller_offers.warranty_months) as months')
            ->pluck('months', 'product_id');

        $rows = [
            $this->row('price', 'السعر', null, $products->map(fn ($p) => $p->min_price_minor !== null ? (int) $p->min_price_minor : null)->all(), 'lower', 'money'),
            $this->row('brand', 'العلامة التجارية', null, $products->map(fn ($p) => $p->brand?->name_ar)->all()),
            $this->row('warranty', 'أطول كفالة', 'شهر', $products->map(fn ($p) => isset($warranty[$p->id]) ? (int) $warranty[$p->id] : null)->all(), 'higher', 'number'),
            $this->row('stores', 'عدد المتاجر', null, $products->map(fn ($p) => (int) $p->offers_count)->all(), 'higher', 'number'),
            $this->row('in_stock', 'التوفر', null, $products->map(fn ($p) => $p->min_price_minor !== null)->all(), null, 'boolean'),
        ];

        // Specs: the comparable attributes of every category involved, by code.
        $attributes = $products->flatMap(fn (Product $p) => ProductAttribute::forCategory($p->category)->where('is_comparable', true)->get())
            ->unique('code')
            ->sortBy('sort_order')
            ->values();
        foreach ($attributes as $attribute) {
            $values = $products->map(function (Product $p) use ($attribute) {
                $value = $p->attributeValues->first(fn (ProductAttributeValue $v) => $v->attribute?->code === $attribute->code);

                return $value?->value();
            })->all();
            if (count(array_filter($values, fn ($v) => $v !== null)) === 0) {
                continue;
            }
            $rows[] = $this->row('spec.'.$attribute->code, $attribute->name_ar, $attribute->unit, $values, $attribute->better, $attribute->type->value, 'specs');
        }

        return ['products' => $products, 'rows' => $rows];
    }

    /** @return list<array<string, mixed>> */
    private function popularStores(): array
    {
        return Store::visible()
            ->withCount(['offers' => fn ($q) => $q->where('status', 'active')])
            ->orderByDesc('offers_count')
            ->orderByDesc('rating_avg')
            ->limit(8)
            ->get()
            ->map(fn (Store $s) => [
                'id' => $s->id,
                'slug' => $s->slug,
                'name' => $s->name,
                'city' => $s->city,
                'logo_url' => ImageUpload::url($s->logo_path),
                'rating_avg' => $s->rating_avg,
                'offers_count' => $s->offers_count,
            ])->all();
    }

    /** From the categories the customer saved things in; otherwise what most stores sell. */
    private function recommended(?User $user): Collection
    {
        $query = CatalogQuery::listing()->whereIn('products.id', CatalogQuery::buyableOffers()->select('pv.product_id'));
        if ($user) {
            $saved = Favorite::where('user_id', $user->id)->pluck('product_id');
            $categories = Product::whereIn('id', $saved)->pluck('category_id')->unique();
            if ($categories->isNotEmpty()) {
                $picked = (clone $query)->whereIn('category_id', $categories)->whereNotIn('products.id', $saved)
                    ->orderByDesc('offers_count')->limit(10)->get();
                if ($picked->count() >= 4) {
                    return $picked;
                }
            }
        }

        return $query->orderByDesc('offers_count')->orderByDesc('published_at')->limit(10)->get();
    }

    /**
     * @param  list<mixed>  $values
     * @return array<string, mixed>
     */
    private function row(string $key, string $label, ?string $unit, array $values, ?string $better = null, string $type = 'text', string $group = 'general'): array
    {
        $present = array_filter($values, fn ($v) => $v !== null);
        $best = [];
        if ($better && count($present) > 1 && count(array_filter($present, 'is_numeric')) === count($present)) {
            $target = $better === 'higher' ? max($present) : min($present);
            if (count(array_unique(array_map('strval', $present))) > 1) {
                $best = array_keys(array_filter($values, fn ($v) => $v !== null && (float) $v === (float) $target));
            }
        }

        return [
            'key' => $key,
            'label_ar' => $label,
            'unit' => $unit,
            'type' => $type,
            'group' => $group,
            'values' => $values,
            'best' => array_values($best),
            'differs' => count(array_unique(array_map(fn ($v) => json_encode($v), $values))) > 1,
        ];
    }
}
