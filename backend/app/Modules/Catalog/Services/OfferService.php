<?php

namespace App\Modules\Catalog\Services;

use App\Modules\Catalog\Enums\OfferStatus;
use App\Modules\Catalog\Enums\ProductStatus;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Catalog\Models\SellerOffer;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Sellers\Enums\StoreAbility;
use App\Modules\Sellers\Models\Store;
use App\Modules\Sellers\Services\StoreAccess;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A store's offers: price and terms for one variant (products.manage), and
 * the stock behind it (inventory.manage). Stock lives in the store's main
 * warehouse for now; several warehouses per store come with shipping.
 */
class OfferService
{
    public function __construct(
        private readonly StoreAccess $access,
        private readonly Audit $audit,
    ) {}

    /** @param array<string, mixed> $data terms, plus optional quantity */
    public function create(User $user, Store $store, array $data): SellerOffer
    {
        $membership = $this->access->authorize($user, $store, StoreAbility::ManageProducts);
        $this->access->assertWritable($store);
        if (isset($data['quantity']) && ! $membership['role']->can(StoreAbility::ManageInventory, $membership['permissions'])) {
            throw new DomainException('inventory_not_allowed', 'ليس لديك صلاحية تعديل المخزون.', 403);
        }

        $variant = ProductVariant::with('product')->findOrFail($data['product_variant_id']);
        $product = $variant->product;
        $ownDraft = $product->created_by_seller_id === $store->seller_id && $product->status !== ProductStatus::Archived;
        if (! $variant->is_active || ! ($product->status === ProductStatus::Active || $ownDraft)) {
            throw ValidationException::withMessages(['product_variant_id' => 'هذا المنتج غير متاح لإضافة عروض عليه.']);
        }
        $this->assertPrices($data);

        return DB::transaction(function () use ($user, $store, $variant, $data) {
            $offer = SellerOffer::withTrashed()->where('store_id', $store->id)->where('product_variant_id', $variant->id)->lockForUpdate()->first();
            if ($offer && ! $offer->trashed()) {
                throw new DomainException('offer_exists', 'لمتجرك عرض على هذا النوع مسبقاً. عدّله بدل إضافة عرض جديد.', 409, ['offer_id' => $offer->id]);
            }

            $offer ??= new SellerOffer;
            $offer->fill([
                ...collect($data)->only(['seller_sku', 'price_minor', 'compare_at_price_minor', 'condition', 'warranty_months', 'warranty_note', 'handling_days'])->all(),
                'product_variant_id' => $variant->id,
                'currency' => config('market.currency'),
            ]);
            $offer->store()->associate($store);
            $offer->forceFill(['status' => OfferStatus::Active, 'deleted_at' => null])->save();

            $this->stockRow($store, $offer, lock: true)->forceFill([
                'quantity' => (int) ($data['quantity'] ?? 0),
                'low_stock_threshold' => (int) ($data['low_stock_threshold'] ?? 3),
            ])->save();

            $this->audit->record('offer.created', $offer, [
                'store_id' => $store->id,
                'variant_id' => $variant->id,
                'price_minor' => $offer->price_minor,
                'quantity' => (int) ($data['quantity'] ?? 0),
            ], $user);

            return $offer;
        });
    }

    /** @param array<string, mixed> $data */
    public function update(User $user, Store $store, SellerOffer $offer, array $data): SellerOffer
    {
        $this->guard($user, $store, $offer, StoreAbility::ManageProducts);
        $this->assertPrices([
            'price_minor' => $data['price_minor'] ?? $offer->price_minor,
            'compare_at_price_minor' => array_key_exists('compare_at_price_minor', $data) ? $data['compare_at_price_minor'] : $offer->compare_at_price_minor,
        ]);

        $before = $offer->only(['price_minor', 'compare_at_price_minor']);
        $offer->fill(collect($data)->only(['seller_sku', 'price_minor', 'compare_at_price_minor', 'condition', 'warranty_months', 'warranty_note', 'handling_days'])->all());
        $changed = array_keys($offer->getDirty());
        $offer->save();

        if ($changed !== []) {
            $properties = ['changed' => $changed];
            if (array_intersect($changed, ['price_minor', 'compare_at_price_minor'])) {
                $properties['from'] = $before;
                $properties['to'] = $offer->only(['price_minor', 'compare_at_price_minor']);
            }
            $this->audit->record('offer.updated', $offer, $properties, $user);
        }

        return $offer;
    }

    public function setStatus(User $user, Store $store, SellerOffer $offer, OfferStatus $status): SellerOffer
    {
        $this->guard($user, $store, $offer, StoreAbility::ManageProducts);
        if ($offer->status === OfferStatus::Blocked) {
            throw new DomainException('offer_blocked', 'العرض محظور من إدارة ترياق ماركت.', 403);
        }
        if ($status === OfferStatus::Blocked || $offer->status === $status) {
            throw new DomainException('invalid_transition', 'حالة العرض هي «'.$offer->status->label().'» مسبقاً.', 409);
        }

        $from = $offer->status;
        $offer->forceFill(['status' => $status])->save();
        $this->audit->record('offer.status_changed', $offer, ['from' => $from->value, 'to' => $status->value], $user);

        return $offer;
    }

    /**
     * Sets the units on hand. Can't go below what's already reserved by
     * orders in progress; the database refuses it too.
     */
    public function setStock(User $user, Store $store, SellerOffer $offer, int $quantity, ?int $threshold = null): InventoryItem
    {
        $this->guard($user, $store, $offer, StoreAbility::ManageInventory);

        return DB::transaction(function () use ($user, $store, $offer, $quantity, $threshold) {
            $row = $this->stockRow($store, $offer, lock: true);
            if ($quantity < $row->reserved) {
                throw ValidationException::withMessages(['quantity' => "لا يمكن أن تكون الكمية أقل من المحجوز لطلبات قائمة ({$row->reserved})."]);
            }
            $from = $row->quantity;
            $row->forceFill([
                'quantity' => $quantity,
                'low_stock_threshold' => $threshold ?? $row->low_stock_threshold,
            ])->save();
            $this->audit->record('inventory.adjusted', $offer, ['warehouse_id' => $row->warehouse_id, 'from' => $from, 'to' => $quantity], $user);

            return $row;
        });
    }

    public function delete(User $user, Store $store, SellerOffer $offer): void
    {
        $this->guard($user, $store, $offer, StoreAbility::ManageProducts);
        if ($offer->inventory()->where('reserved', '>', 0)->exists()) {
            throw new DomainException('offer_has_reservations', 'على هذا العرض طلبات قيد التنفيذ. أوقفه مؤقتاً بدل حذفه.', 409);
        }

        DB::transaction(function () use ($user, $offer) {
            $offer->delete();
            $this->audit->record('offer.deleted', $offer, [], $user);
        });
    }

    /** The offer, if it belongs to the store; 404 otherwise. */
    public function owned(Store $store, SellerOffer $offer): SellerOffer
    {
        if ($offer->store_id !== $store->id) {
            throw (new ModelNotFoundException)->setModel(SellerOffer::class, [$offer->id]);
        }

        return $offer;
    }

    private function guard(User $user, Store $store, SellerOffer $offer, StoreAbility $ability): void
    {
        $this->access->authorize($user, $store, $ability);
        $this->access->assertWritable($store);
        $this->owned($store, $offer);
    }

    /** The offer's stock row in the store's main (first active) warehouse, created if needed. */
    private function stockRow(Store $store, SellerOffer $offer, bool $lock = false): InventoryItem
    {
        $warehouse = $store->warehouses()->where('is_active', true)->orderBy('id')->first()
            ?? Warehouse::create([
                'store_id' => $store->id,
                'code' => 'ST'.$store->id.'-MAIN',
                'name' => 'المستودع الرئيسي',
                'city' => $store->city,
                'address' => $store->address,
            ]);

        $query = InventoryItem::where('seller_offer_id', $offer->id)->where('warehouse_id', $warehouse->id);
        $row = $lock ? $query->lockForUpdate()->first() : $query->first();

        return $row ?? InventoryItem::create(['seller_offer_id' => $offer->id, 'warehouse_id' => $warehouse->id, 'quantity' => 0]);
    }

    /** @param array<string, mixed> $data */
    private function assertPrices(array $data): void
    {
        $price = $data['price_minor'] ?? null;
        $was = $data['compare_at_price_minor'] ?? null;
        if ($was !== null && $price !== null && $was <= $price) {
            throw ValidationException::withMessages(['compare_at_price_minor' => 'السعر قبل الخصم يجب أن يكون أعلى من السعر الحالي.']);
        }
    }
}
