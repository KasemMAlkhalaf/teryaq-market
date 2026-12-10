<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Modules\Catalog\Enums\AttributeType;
use App\Modules\Catalog\Http\Resources\AttributeResource;
use App\Modules\Catalog\Http\Resources\BrandResource;
use App\Modules\Catalog\Http\Resources\CategoryResource;
use App\Modules\Catalog\Models\Brand;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\ProductAttribute;
use App\Modules\Catalog\Services\CatalogAdminService;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;

/** /admin/categories, /admin/brands, /admin/attributes (permission catalog.manage). */
class AdminCatalogController
{
    public function __construct(private readonly CatalogAdminService $catalog) {}

    // ------------------------------------------------------------ categories

    /** Every category, inactive ones too, in tree order (by path). */
    public function categories(): JsonResponse
    {
        return ApiResponse::ok(CategoryResource::collection(
            Category::orderBy('path')->get()->sortBy(fn (Category $c) => [$c->depth === 0 ? $c->sort_order : 0, $c->path])->values(),
        ));
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $data = $request->validate($this->categoryRules(true));

        return ApiResponse::created(new CategoryResource($this->catalog->createCategory($request->user(), $data)));
    }

    public function updateCategory(Request $request, Category $category): JsonResponse
    {
        $data = $request->validate($this->categoryRules(false, $category));

        return ApiResponse::ok(new CategoryResource($this->catalog->updateCategory($request->user(), $category, $data)));
    }

    public function destroyCategory(Request $request, Category $category): JsonResponse
    {
        $this->catalog->deleteCategory($request->user(), $category);

        return ApiResponse::noContent();
    }

    public function categoryImage(Request $request, Category $category): JsonResponse
    {
        $request->validate(['image' => ['required', File::image()->max(config('market.uploads.image_max_kb'))]]);

        return ApiResponse::ok(new CategoryResource($this->catalog->setCategoryImage($request->user(), $category, $request->file('image'))));
    }

    // ---------------------------------------------------------------- brands

    public function brands(): JsonResponse
    {
        return ApiResponse::ok(BrandResource::collection(Brand::orderBy('sort_order')->orderBy('name_ar')->get()));
    }

    public function storeBrand(Request $request): JsonResponse
    {
        $data = $request->validate($this->brandRules(true));

        return ApiResponse::created(new BrandResource($this->catalog->createBrand($request->user(), $data)));
    }

    public function updateBrand(Request $request, Brand $brand): JsonResponse
    {
        $data = $request->validate($this->brandRules(false, $brand));

        return ApiResponse::ok(new BrandResource($this->catalog->updateBrand($request->user(), $brand, $data)));
    }

    public function destroyBrand(Request $request, Brand $brand): JsonResponse
    {
        $this->catalog->deleteBrand($request->user(), $brand);

        return ApiResponse::noContent();
    }

    public function brandLogo(Request $request, Brand $brand): JsonResponse
    {
        $request->validate(['image' => ['required', File::image()->max(config('market.uploads.image_max_kb'))]]);

        return ApiResponse::ok(new BrandResource($this->catalog->setBrandLogo($request->user(), $brand, $request->file('image'))));
    }

    // ------------------------------------------------------------ attributes

    /** The specs products in this category get: its own and inherited ones. */
    public function attributes(Category $category): JsonResponse
    {
        return ApiResponse::ok(AttributeResource::collection(ProductAttribute::forCategory($category)->get()));
    }

    public function storeAttribute(Request $request, Category $category): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:60', 'regex:/^[a-z][a-z0-9_]*$/'],
            'type' => ['required', Rule::enum(AttributeType::class)],
            ...$this->attributeRules(),
            'options' => ['nullable', 'required_if:type,option', 'array', 'min:1', 'max:100'],
        ], ['code.regex' => 'الرمز بالإنجليزية الصغيرة والأرقام و _ فقط (مثال: battery_mah).']);

        return ApiResponse::created(new AttributeResource($this->catalog->createAttribute($request->user(), $category, $data)));
    }

    public function updateAttribute(Request $request, ProductAttribute $attribute): JsonResponse
    {
        $data = $request->validate([
            ...collect($this->attributeRules())->map(fn ($r) => ['sometimes', ...$r])->all(),
            'options' => ['sometimes', 'nullable', 'array', 'max:100'],
        ]);

        return ApiResponse::ok(new AttributeResource($this->catalog->updateAttribute($request->user(), $attribute, $data)));
    }

    public function destroyAttribute(Request $request, ProductAttribute $attribute): JsonResponse
    {
        $this->catalog->deleteAttribute($request->user(), $attribute);

        return ApiResponse::noContent();
    }

    // ----------------------------------------------------------------- rules

    /** @return array<string, mixed> */
    private function categoryRules(bool $create, ?Category $category = null): array
    {
        $required = $create ? 'required' : 'sometimes';

        return [
            'parent_id' => ['sometimes', 'nullable', 'integer', Rule::exists('categories', 'id'), ...($category ? [Rule::notIn([$category->id])] : [])],
            'name_ar' => [$required, 'string', 'max:120'],
            'name_en' => [$required, 'string', 'max:120'],
            'slug' => ['sometimes', 'string', 'max:140', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('categories', 'slug')->ignore($category?->id)],
            'icon' => ['sometimes', 'nullable', 'string', 'max:60'],
            'sort_order' => ['sometimes', 'integer', 'min:-1000', 'max:100000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, mixed> */
    private function brandRules(bool $create, ?Brand $brand = null): array
    {
        $required = $create ? 'required' : 'sometimes';

        return [
            'name_ar' => [$required, 'string', 'max:120'],
            'name_en' => [$required, 'string', 'max:120'],
            'slug' => ['sometimes', 'string', 'max:140', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('brands', 'slug')->ignore($brand?->id)],
            'sort_order' => ['sometimes', 'integer', 'min:-1000', 'max:100000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, list<mixed>> */
    private function attributeRules(): array
    {
        return [
            'name_ar' => ['required', 'string', 'max:120'],
            'name_en' => ['required', 'string', 'max:120'],
            'unit' => ['nullable', 'string', 'max:20'],
            'options.*' => ['string', 'max:100'],
            'is_filterable' => ['boolean'],
            'is_comparable' => ['boolean'],
            'is_required' => ['boolean'],
            'better' => ['nullable', 'in:higher,lower'],
            'sort_order' => ['integer', 'min:-1000', 'max:100000'],
        ];
    }
}
