<?php

namespace App\Modules\Catalog\Services;

use App\Modules\Catalog\Enums\ProductStatus;
use App\Modules\Catalog\Models\Brand;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductImage;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Identity\Models\User;
use App\Modules\Sellers\Enums\StoreAbility;
use App\Modules\Sellers\Models\Store;
use App\Modules\Sellers\Services\StoreAccess;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use App\Shared\Support\ImageUpload;
use App\Shared\Support\Slug;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Sellers proposing canonical products: details, variants, specs, images,
 * then submission for review. A product belongs to the seller business that
 * created it and can be managed from any of its stores (ability
 * products.manage).
 *
 * Editing a product that is already published (or archived) takes it back to
 * draft: it disappears from customers until it is reviewed again. Products
 * under review can't be changed (withdraw first).
 */
class ProductService
{
    public const MAX_IMAGES = 10;

    public const MAX_VARIANTS = 50;

    public const MIN_IMAGE_SIDE = 300;

    public function __construct(
        private readonly StoreAccess $access,
        private readonly SpecService $specs,
        private readonly Audit $audit,
    ) {}

    /**
     * @param  array{category_id: int, brand_id?: ?int, name_ar: string, name_en?: ?string, description_ar?: ?string, description_en?: ?string, attributes?: array<string, mixed>, variants: list<array<string, mixed>>}  $data
     */
    public function create(User $user, Store $store, array $data): Product
    {
        $this->guard($user, $store);
        $this->assertUsableCategory($data['category_id']);
        $this->assertUsableBrand($data['brand_id'] ?? null);

        return DB::transaction(function () use ($user, $store, $data) {
            $product = new Product(collect($data)->only(['category_id', 'brand_id', 'name_ar', 'name_en', 'description_ar', 'description_en'])->all());
            $product->slug = Slug::unique($data['name_en'] ?? '' ?: $data['name_ar'], Product::class, 'product');
            $product->forceFill(['created_by_seller_id' => $store->seller_id, 'status' => ProductStatus::Draft])->save();

            // Validated nested arrays can come back out of order (keys follow
            // the rules that matched first), so restore the order sent.
            $variants = $data['variants'];
            ksort($variants);
            foreach (array_values($variants) as $i => $variant) {
                $this->storeVariant($product, $variant, $i === 0);
            }
            $this->specs->sync($product, $data['attributes'] ?? []);

            $this->audit->record('product.created', $product, ['store_id' => $store->id, 'name_ar' => $product->name_ar], $user);

            return $product;
        });
    }

    /** @param array<string, mixed> $data details and/or attributes */
    public function update(User $user, Store $store, Product $product, array $data): Product
    {
        $this->guard($user, $store, $product);
        if (isset($data['category_id'])) {
            $this->assertUsableCategory($data['category_id']);
        }
        if (array_key_exists('brand_id', $data)) {
            $this->assertUsableBrand($data['brand_id']);
        }

        return DB::transaction(function () use ($user, $product, $data) {
            $this->prepareForEdit($user, $product);
            $product->fill(collect($data)->only(['category_id', 'brand_id', 'name_ar', 'name_en', 'description_ar', 'description_en'])->all());
            $changed = array_keys($product->getDirty());
            $categoryChanged = $product->isDirty('category_id');
            $product->save();
            if ($categoryChanged) {
                $product->unsetRelation('category');
            }
            if (isset($data['attributes']) || $categoryChanged) {
                $this->specs->sync($product, $data['attributes'] ?? [], prune: $categoryChanged);
                if (isset($data['attributes'])) {
                    $changed[] = 'attributes';
                }
            }
            if ($changed !== []) {
                $this->audit->record('product.updated', $product, ['changed' => $changed], $user);
            }

            return $product;
        });
    }

    /** @param array<string, mixed> $data */
    public function addVariant(User $user, Store $store, Product $product, array $data): ProductVariant
    {
        $this->guard($user, $store, $product);
        if ($product->variants()->count() >= self::MAX_VARIANTS) {
            throw new DomainException('too_many_variants', 'وصلت للحد الأقصى من الأنواع لهذا المنتج.', 422);
        }

        return DB::transaction(function () use ($user, $product, $data) {
            $this->prepareForEdit($user, $product);
            $variant = $this->storeVariant($product, $data, false);
            $this->audit->record('product.variant_added', $product, ['variant_id' => $variant->id, 'sku' => $variant->sku], $user);

            return $variant;
        });
    }

    /** @param array<string, mixed> $data */
    public function updateVariant(User $user, Store $store, Product $product, ProductVariant $variant, array $data): ProductVariant
    {
        $this->guard($user, $store, $product);
        $this->assertVariantOf($product, $variant);

        return DB::transaction(function () use ($user, $product, $variant, $data) {
            $this->prepareForEdit($user, $product);
            if (($data['is_default'] ?? false) === true && ! $variant->is_default) {
                $product->variants()->where('is_default', true)->update(['is_default' => false]);
            }
            if (($data['is_active'] ?? true) === false && ($data['is_default'] ?? $variant->is_default)) {
                throw ValidationException::withMessages(['is_active' => 'لا يمكن إيقاف النوع الأساسي. اختر نوعاً أساسياً آخر أولاً.']);
            }
            $variant->fill(collect($data)->only(['title_ar', 'title_en', 'options', 'barcode', 'weight_grams', 'is_default', 'is_active'])->all());
            $changed = array_keys($variant->getDirty());
            $variant->save();
            if ($changed !== []) {
                $this->audit->record('product.variant_updated', $product, ['variant_id' => $variant->id, 'changed' => $changed], $user);
            }

            return $variant;
        });
    }

    public function deleteVariant(User $user, Store $store, Product $product, ProductVariant $variant): void
    {
        $this->guard($user, $store, $product);
        $this->assertVariantOf($product, $variant);
        if ($variant->is_default) {
            throw new DomainException('default_variant', 'لا يمكن حذف النوع الأساسي.', 409);
        }
        if ($variant->offers()->withTrashed()->exists()) {
            throw new DomainException('variant_has_offers', 'لهذا النوع عروض من متاجر. أوقفه بدل حذفه.', 409);
        }

        DB::transaction(function () use ($user, $product, $variant) {
            $this->prepareForEdit($user, $product);
            $variant->delete();
            $this->audit->record('product.variant_deleted', $product, ['variant_id' => $variant->id, 'sku' => $variant->sku], $user);
        });
    }

    public function addImage(User $user, Store $store, Product $product, UploadedFile $file, ?int $variantId = null, ?string $alt = null): ProductImage
    {
        $this->guard($user, $store, $product);
        if ($variantId !== null && ! $product->variants()->whereKey($variantId)->exists()) {
            throw ValidationException::withMessages(['product_variant_id' => 'هذا النوع لا يتبع المنتج.']);
        }
        if ($product->images()->count() >= self::MAX_IMAGES) {
            throw new DomainException('too_many_images', 'الحد الأقصى '.self::MAX_IMAGES.' صور للمنتج.', 422);
        }

        $stored = ImageUpload::store($file, "products/{$product->id}", 'image', self::MIN_IMAGE_SIDE);

        try {
            return DB::transaction(function () use ($user, $product, $stored, $variantId, $alt) {
                $this->prepareForEdit($user, $product);
                $image = $product->images()->create([
                    'product_variant_id' => $variantId,
                    'disk' => ImageUpload::DISK,
                    'path' => $stored['path'],
                    'width' => $stored['width'],
                    'height' => $stored['height'],
                    'alt_ar' => $alt,
                    'sort_order' => (int) $product->images()->max('sort_order') + 1,
                ]);
                $this->audit->record('product.image_added', $product, ['image_id' => $image->id], $user);

                return $image;
            });
        } catch (\Throwable $e) {
            ImageUpload::delete($stored['path']);
            throw $e;
        }
    }

    public function deleteImage(User $user, Store $store, Product $product, ProductImage $image): void
    {
        $this->guard($user, $store, $product);
        if ($image->product_id !== $product->id) {
            throw (new ModelNotFoundException)->setModel(ProductImage::class);
        }

        DB::transaction(function () use ($user, $product, $image) {
            $this->prepareForEdit($user, $product);
            $image->delete();
            $this->audit->record('product.image_removed', $product, ['image_id' => $image->id], $user);
        });
        ImageUpload::delete($image->path);
    }

    /** @param list<int> $ids every image id of the product, in the new order */
    public function reorderImages(User $user, Store $store, Product $product, array $ids): void
    {
        $this->guard($user, $store, $product);
        $current = $product->images()->pluck('id')->sort()->values()->all();
        $given = collect($ids)->map(fn ($id) => (int) $id)->sort()->values()->all();
        if ($current !== $given) {
            throw ValidationException::withMessages(['ids' => 'أرسل كل صور المنتج مرة واحدة بالترتيب الجديد.']);
        }

        // Order doesn't change what customers are told, so no re-review.
        DB::transaction(function () use ($product, $ids) {
            foreach (array_values($ids) as $i => $id) {
                $product->images()->whereKey($id)->update(['sort_order' => $i]);
            }
        });
    }

    /** Draft/rejected (or archived) -> pending review, once the product is complete. */
    public function submit(User $user, Store $store, Product $product): Product
    {
        $this->guard($user, $store, $product);
        if (! $product->status->canBecome(ProductStatus::PendingReview) || $product->status === ProductStatus::Active) {
            throw $this->invalid($product->status, ProductStatus::PendingReview);
        }

        $problems = [];
        if (! $product->images()->exists()) {
            $problems['images'] = 'أضف صورة واحدة على الأقل.';
        }
        if (! $product->variants()->where('is_active', true)->exists()) {
            $problems['variants'] = 'يجب أن يكون للمنتج نوع واحد فعّال على الأقل.';
        }
        if (! $product->description_ar) {
            $problems['description_ar'] = 'أضف وصفاً بالعربية.';
        }
        foreach ($this->specs->missingRequired($product) as $attribute) {
            $problems['attributes.'.$attribute->code] = "مواصفة «{$attribute->name_ar}» مطلوبة.";
        }
        if ($problems !== []) {
            throw new DomainException('product_incomplete', 'المنتج غير مكتمل بعد.', 422, $problems);
        }

        $from = $product->status;
        $product->forceFill(['status' => ProductStatus::PendingReview, 'submitted_at' => now()])->save();
        $this->audit->record('product.submitted', $product, ['from' => $from->value], $user);

        return $product;
    }

    /** Pending review -> draft, so the seller can change it again. */
    public function withdraw(User $user, Store $store, Product $product): Product
    {
        $this->guard($user, $store, $product);
        if ($product->status !== ProductStatus::PendingReview) {
            throw $this->invalid($product->status, ProductStatus::Draft);
        }
        $product->forceFill(['status' => ProductStatus::Draft, 'submitted_at' => null])->save();
        $this->audit->record('product.withdrawn', $product, [], $user);

        return $product;
    }

    public function archive(User $user, Store $store, Product $product): Product
    {
        $this->guard($user, $store, $product);
        if (! $product->status->canBecome(ProductStatus::Archived)) {
            throw $this->invalid($product->status, ProductStatus::Archived);
        }
        $from = $product->status;
        $product->forceFill(['status' => ProductStatus::Archived])->save();
        $this->audit->record('product.archived', $product, ['from' => $from->value], $user);

        return $product;
    }

    /** The product, if the store's seller created it; 404 otherwise (no probing). */
    public function owned(Store $store, Product $product): Product
    {
        if ($product->created_by_seller_id !== $store->seller_id) {
            throw (new ModelNotFoundException)->setModel(Product::class, [$product->id]);
        }

        return $product;
    }

    private function guard(User $user, Store $store, ?Product $product = null): void
    {
        $this->access->authorize($user, $store, StoreAbility::ManageProducts);
        $this->access->assertWritable($store);
        if ($product) {
            $this->owned($store, $product);
        }
    }

    /** Published/archived products go back to draft when changed; products in review are locked. */
    private function prepareForEdit(User $user, Product $product): void
    {
        $product->refresh();
        if ($product->status === ProductStatus::PendingReview) {
            throw new DomainException('product_in_review', 'المنتج قيد المراجعة. اسحبه من المراجعة لتعديله.', 409);
        }
        if (in_array($product->status, [ProductStatus::Active, ProductStatus::Archived], true)) {
            $from = $product->status;
            $product->forceFill(['status' => ProductStatus::Draft])->save();
            $this->audit->record('product.reopened', $product, ['from' => $from->value], $user);
        }
    }

    /** @param array<string, mixed> $data */
    private function storeVariant(Product $product, array $data, bool $default): ProductVariant
    {
        $variant = new ProductVariant(collect($data)->only(['title_ar', 'title_en', 'options', 'barcode', 'weight_grams'])->all());
        $variant->sku = isset($data['sku']) && $data['sku'] !== ''
            ? Str::upper($data['sku'])
            : 'TM'.$product->id.'-'.Str::upper(Str::random(6));
        $variant->is_default = $default;
        $variant->is_active = true;
        if (ProductVariant::where('sku', $variant->sku)->exists()) {
            throw ValidationException::withMessages(['sku' => "رمز SKU «{$variant->sku}» مستخدم مسبقاً."]);
        }
        $product->variants()->save($variant);

        return $variant;
    }

    private function assertVariantOf(Product $product, ProductVariant $variant): void
    {
        if ($variant->product_id !== $product->id) {
            throw (new ModelNotFoundException)->setModel(ProductVariant::class);
        }
    }

    private function assertUsableCategory(int $id): void
    {
        if (! Category::whereKey($id)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['category_id' => 'القسم غير موجود أو غير مفعّل.']);
        }
    }

    private function assertUsableBrand(?int $id): void
    {
        if ($id !== null && ! Brand::whereKey($id)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['brand_id' => 'العلامة التجارية غير موجودة أو غير مفعّلة.']);
        }
    }

    private function invalid(ProductStatus $from, ProductStatus $to): DomainException
    {
        return new DomainException('invalid_transition', "لا يمكن نقل المنتج من «{$from->label()}» إلى «{$to->label()}».", 409, ['from' => $from->value, 'to' => $to->value]);
    }
}
