<?php

namespace Tests\Feature\Catalog;

use App\Modules\Catalog\Models\Brand;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\ProductAttribute;
use Illuminate\Http\UploadedFile;

/** A small catalog to sell into: electronics > phones, with RAM required. */
trait CatalogTestHelpers
{
    protected Category $phones;

    protected Brand $brand;

    protected function makeCatalog(): void
    {
        $root = Category::create(['name_ar' => 'إلكترونيات', 'name_en' => 'Electronics', 'slug' => 'electronics']);
        $this->phones = Category::create(['name_ar' => 'هواتف', 'name_en' => 'Phones', 'slug' => 'phones', 'parent_id' => $root->id]);
        $this->brand = Brand::create(['name_ar' => 'نوفا', 'name_en' => 'Nova', 'slug' => 'nova']);
        ProductAttribute::create(['category_id' => $this->phones->id, 'code' => 'ram', 'name_ar' => 'الذاكرة', 'name_en' => 'RAM', 'type' => 'number', 'unit' => 'GB', 'is_required' => true]);
        ProductAttribute::create(['category_id' => $this->phones->id, 'code' => 'nfc', 'name_ar' => 'NFC', 'name_en' => 'NFC', 'type' => 'boolean']);
        ProductAttribute::create(['category_id' => $root->id, 'code' => 'origin', 'name_ar' => 'بلد المنشأ', 'name_en' => 'Origin', 'type' => 'option', 'options' => ['سوريا', 'أخرى']]);
    }

    /** @return array<string, mixed> */
    protected function productPayload(array $overrides = []): array
    {
        return [
            'category_id' => $this->phones->id,
            'brand_id' => $this->brand->id,
            'name_ar' => 'هاتف نوفا X9',
            'name_en' => 'Nova X9',
            'description_ar' => 'هاتف تجريبي للاختبار.',
            'attributes' => ['ram' => 8, 'nfc' => true, 'origin' => 'سوريا'],
            'variants' => [
                ['title_ar' => '128GB · أسود', 'options' => ['storage' => '128GB', 'color' => 'أسود']],
                ['sku' => 'nova-x9-256', 'title_ar' => '256GB · أزرق', 'options' => ['storage' => '256GB', 'color' => 'أزرق']],
            ],
            ...$overrides,
        ];
    }

    protected function photo(string $name = 'photo.jpg', int $size = 600): UploadedFile
    {
        return UploadedFile::fake()->image($name, $size, $size);
    }
}
