<?php

namespace App\Modules\Catalog\Services;

use App\Modules\Catalog\Models\Brand;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\ProductAttribute;
use App\Modules\Identity\Models\User;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use App\Shared\Support\ImageUpload;
use App\Shared\Support\Slug;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Marketplace staff shaping the catalog: categories, brands, specs (permission catalog.manage). */
class CatalogAdminService
{
    public function __construct(private readonly Audit $audit) {}

    // ------------------------------------------------------------ categories

    /** @param array<string, mixed> $data */
    public function createCategory(User $admin, array $data): Category
    {
        return DB::transaction(function () use ($admin, $data) {
            $category = new Category($data);
            $category->slug = $data['slug'] ?? Slug::unique($data['name_en'] ?: $data['name_ar'], Category::class, 'category');
            $category->save();
            $this->audit->record('category.created', $category, ['name_ar' => $category->name_ar], $admin);

            return $category->refresh();
        });
    }

    /** @param array<string, mixed> $data */
    public function updateCategory(User $admin, Category $category, array $data): Category
    {
        return DB::transaction(function () use ($admin, $category, $data) {
            $category->fill($data);
            $changed = array_keys($category->getDirty());
            try {
                $category->save();
            } catch (\InvalidArgumentException) {
                throw ValidationException::withMessages(['parent_id' => 'لا يمكن نقل القسم إلى داخل نفسه أو أحد أقسامه الفرعية.']);
            }
            if ($changed !== []) {
                $this->audit->record('category.updated', $category, ['changed' => $changed], $admin);
            }

            return $category->refresh();
        });
    }

    /** Only empty leaves can be deleted; anything else is deactivated instead. */
    public function deleteCategory(User $admin, Category $category): void
    {
        if ($category->children()->exists()) {
            throw new DomainException('category_has_children', 'القسم فيه أقسام فرعية. انقلها أو احذفها أولاً، أو أوقف القسم بدل حذفه.', 409);
        }
        if ($category->products()->withTrashed()->exists()) {
            throw new DomainException('category_has_products', 'القسم فيه منتجات. أوقف القسم بدل حذفه.', 409);
        }

        DB::transaction(function () use ($admin, $category) {
            $category->delete();
            $this->audit->record('category.deleted', $category, ['name_ar' => $category->name_ar], $admin);
        });
        ImageUpload::delete($category->image_path);
    }

    public function setCategoryImage(User $admin, Category $category, UploadedFile $file): Category
    {
        $stored = ImageUpload::store($file, "categories/{$category->id}");
        $old = $category->image_path;
        $category->forceFill(['image_path' => $stored['path']])->save();
        ImageUpload::delete($old);
        $this->audit->record('category.image_updated', $category, [], $admin);

        return $category;
    }

    // ---------------------------------------------------------------- brands

    /** @param array<string, mixed> $data */
    public function createBrand(User $admin, array $data): Brand
    {
        $brand = new Brand($data);
        $brand->slug = $data['slug'] ?? Slug::unique($data['name_en'] ?: $data['name_ar'], Brand::class, 'brand');
        $brand->save();
        $this->audit->record('brand.created', $brand, ['name_ar' => $brand->name_ar], $admin);

        return $brand->refresh();
    }

    /** @param array<string, mixed> $data */
    public function updateBrand(User $admin, Brand $brand, array $data): Brand
    {
        $brand->fill($data);
        $changed = array_keys($brand->getDirty());
        $brand->save();
        if ($changed !== []) {
            $this->audit->record('brand.updated', $brand, ['changed' => $changed], $admin);
        }

        return $brand;
    }

    public function deleteBrand(User $admin, Brand $brand): void
    {
        if ($brand->products()->withTrashed()->exists()) {
            throw new DomainException('brand_has_products', 'للعلامة منتجات. أوقفها بدل حذفها.', 409);
        }
        $brand->delete();
        ImageUpload::delete($brand->logo_path);
        $this->audit->record('brand.deleted', $brand, ['name_ar' => $brand->name_ar], $admin);
    }

    public function setBrandLogo(User $admin, Brand $brand, UploadedFile $file): Brand
    {
        $stored = ImageUpload::store($file, "brands/{$brand->id}");
        $old = $brand->logo_path;
        $brand->forceFill(['logo_path' => $stored['path']])->save();
        ImageUpload::delete($old);
        $this->audit->record('brand.logo_updated', $brand, [], $admin);

        return $brand;
    }

    // ------------------------------------------------------------ attributes

    /** @param array<string, mixed> $data */
    public function createAttribute(User $admin, Category $category, array $data): ProductAttribute
    {
        $this->assertCodeFree($category, $data['code']);
        $attribute = $category->hasMany(ProductAttribute::class)->create($data);
        $this->audit->record('attribute.created', $attribute, ['category_id' => $category->id, 'code' => $attribute->code], $admin);

        return $attribute->refresh();
    }

    /**
     * The type and code are fixed once created: existing product values were
     * stored for them. Everything else (names, unit, options, flags) may change.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateAttribute(User $admin, ProductAttribute $attribute, array $data): ProductAttribute
    {
        unset($data['code'], $data['type']);
        $attribute->fill($data);
        $changed = array_keys($attribute->getDirty());
        $attribute->save();
        if ($changed !== []) {
            $this->audit->record('attribute.updated', $attribute, ['changed' => $changed], $admin);
        }

        return $attribute;
    }

    public function deleteAttribute(User $admin, ProductAttribute $attribute): void
    {
        if ($attribute->values()->exists()) {
            throw new DomainException('attribute_in_use', 'لهذه المواصفة قيم في منتجات موجودة، ولا يمكن حذفها.', 409);
        }
        $attribute->delete();
        $this->audit->record('attribute.deleted', $attribute, ['code' => $attribute->code], $admin);
    }

    /** Codes are unique along the category's line (ancestors, itself, descendants, global). */
    private function assertCodeFree(Category $category, string $code): void
    {
        $ancestors = array_map('intval', array_filter(explode('/', $category->path)));
        $descendants = Category::subtreeOf($category)->pluck('id')->all();
        $taken = ProductAttribute::where('code', $code)
            ->where(fn ($q) => $q->whereNull('category_id')->orWhereIn('category_id', array_unique([...$ancestors, ...$descendants])))
            ->exists();
        if ($taken) {
            throw ValidationException::withMessages(['code' => 'هذا الرمز مستخدم لمواصفة في نفس القسم أو أحد أقسامه.']);
        }
    }
}
