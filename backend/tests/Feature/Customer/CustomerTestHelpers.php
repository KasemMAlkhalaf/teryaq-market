<?php

namespace Tests\Feature\Customer;

use App\Modules\Catalog\Enums\OfferStatus;
use App\Modules\Catalog\Enums\ProductStatus;
use App\Modules\Catalog\Models\Brand;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductAttribute;
use App\Modules\Catalog\Models\SellerOffer;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Sellers\Models\Store;

/**
 * A small shop: electronics > phones and kitchen, two brands, two stores,
 * and published products with offers and stock.
 */
trait CustomerTestHelpers
{
    protected Category $electronics;

    protected Category $phones;

    protected Category $kitchen;

    protected Store $storeA;

    protected Store $storeB;

    protected function makeShop(): void
    {
        $this->electronics = Category::create(['name_ar' => 'إلكترونيات', 'name_en' => 'Electronics', 'slug' => 'electronics']);
        $this->phones = Category::create(['name_ar' => 'هواتف', 'name_en' => 'Phones', 'slug' => 'phones', 'parent_id' => $this->electronics->id]);
        $this->kitchen = Category::create(['name_ar' => 'المطبخ', 'name_en' => 'Kitchen', 'slug' => 'kitchen']);
        Brand::create(['name_ar' => 'نوفا', 'name_en' => 'Nova', 'slug' => 'nova']);
        Brand::create(['name_ar' => 'قاسيون', 'name_en' => 'Qasioun', 'slug' => 'qasioun']);
        ProductAttribute::create(['category_id' => $this->phones->id, 'code' => 'ram', 'name_ar' => 'الذاكرة', 'name_en' => 'RAM', 'type' => 'number', 'unit' => 'GB', 'better' => 'higher']);
        ProductAttribute::create(['category_id' => $this->phones->id, 'code' => 'battery', 'name_ar' => 'البطارية', 'name_en' => 'Battery', 'type' => 'number', 'unit' => 'mAh', 'better' => 'higher']);
        ProductAttribute::create(['category_id' => $this->phones->id, 'code' => 'processor', 'name_ar' => 'المعالج', 'name_en' => 'CPU', 'type' => 'text']);

        [, , $this->storeA] = $this->approvedSeller(name: 'متجر الأمل');
        [, , $this->storeB] = $this->approvedSeller(name: 'متجر النور');
        foreach ([$this->storeA, $this->storeB] as $store) {
            Warehouse::create(['store_id' => $store->id, 'code' => 'W'.$store->id, 'name' => 'رئيسي', 'city' => 'دمشق']);
        }
    }

    /**
     * @param  array<string, array{0: int, 1: ?int, 2: int}>  $offers  store key (a|b) => [price, was, stock]
     * @param  array<string, mixed>  $specs
     */
    protected function publish(string $slug, string $nameAr, ?string $nameEn, Category $category, ?string $brand, array $offers, array $specs = []): Product
    {
        $product = new Product([
            'category_id' => $category->id,
            'brand_id' => $brand ? Brand::where('slug', $brand)->value('id') : null,
            'name_ar' => $nameAr,
            'name_en' => $nameEn,
            'slug' => $slug,
            'description_ar' => 'وصف',
        ]);
        $product->forceFill(['status' => ProductStatus::Active, 'published_at' => now()])->save();
        $variant = $product->variants()->create(['sku' => strtoupper($slug), 'title_ar' => 'أساسي', 'is_default' => true]);

        foreach ($specs as $code => $value) {
            $attribute = ProductAttribute::where('code', $code)->firstOrFail();
            $product->attributeValues()->create([
                'product_attribute_id' => $attribute->id,
                'value_number' => is_numeric($value) ? $value : null,
                'value_text' => is_string($value) && ! is_numeric($value) ? $value : null,
            ]);
        }

        foreach ($offers as $key => [$price, $was, $stock]) {
            $store = $key === 'a' ? $this->storeA : $this->storeB;
            $offer = new SellerOffer(['product_variant_id' => $variant->id, 'price_minor' => $price, 'compare_at_price_minor' => $was, 'warranty_months' => 12]);
            $offer->store()->associate($store);
            $offer->forceFill(['status' => OfferStatus::Active])->save();
            InventoryItem::create(['seller_offer_id' => $offer->id, 'warehouse_id' => $store->warehouses()->first()->id, 'quantity' => $stock]);
        }

        return $product;
    }

    protected function offerOf(Product $product, Store $store): SellerOffer
    {
        return SellerOffer::where('store_id', $store->id)->whereIn('product_variant_id', $product->variants()->pluck('id'))->firstOrFail();
    }
}
