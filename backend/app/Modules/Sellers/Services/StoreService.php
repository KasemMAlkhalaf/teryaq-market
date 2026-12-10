<?php

namespace App\Modules\Sellers\Services;

use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Sellers\Enums\SellerStatus;
use App\Modules\Sellers\Enums\StoreAbility;
use App\Modules\Sellers\Enums\StoreRole;
use App\Modules\Sellers\Enums\StoreStatus;
use App\Modules\Sellers\Models\Seller;
use App\Modules\Sellers\Models\Store;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use App\Shared\Support\FileSniffer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Creating and running stores: details, open/closed, logo and banner, staff suspension. */
class StoreService
{
    public const MEDIA_DISK = 'media';

    public function __construct(
        private readonly StoreAccess $access,
        private readonly Audit $audit,
    ) {}

    /**
     * An approved seller opens a store. It goes live at once (the seller is
     * already verified), with the seller as owner and a main warehouse.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(User $user, array $data): Store
    {
        return DB::transaction(function () use ($user, $data) {
            $seller = Seller::where('owner_id', $user->id)->lockForUpdate()->first();
            if (! $seller || $seller->status !== SellerStatus::Approved) {
                throw new DomainException('seller_not_approved', 'يجب أن يُقبل طلبك كبائع قبل إنشاء متجر.', 403);
            }
            $max = (int) config('market.sellers.max_stores');
            if ($seller->stores()->count() >= $max) {
                throw new DomainException('store_limit', "الحد الأقصى {$max} متاجر لكل بائع.", 422);
            }

            $store = new Store($data);
            $store->slug = $this->uniqueSlug($data['name']);
            $store->seller()->associate($seller);
            $store->forceFill(['status' => StoreStatus::Active])->save();
            $store->members()->attach($user->id, ['role' => StoreRole::Owner->value]);

            Warehouse::create([
                'store_id' => $store->id,
                'code' => 'ST'.$store->id.'-MAIN',
                'name' => 'المستودع الرئيسي',
                'city' => $store->city,
                'address' => $store->address,
            ]);

            $this->audit->record('store.created', $store, ['seller_id' => $seller->id, 'name' => $store->name], $user);

            return $store;
        });
    }

    /** @param array<string, mixed> $data */
    public function update(User $user, Store $store, array $data): Store
    {
        $this->access->authorize($user, $store, StoreAbility::EditStore);
        $this->access->assertWritable($store);

        $store->fill($data);
        $changed = array_keys($store->getDirty());
        if ($changed !== []) {
            $store->save();
            $this->audit->record('store.updated', $store, ['changed' => $changed], $user);
        }

        return $store;
    }

    /** The seller's own open/closed switch. */
    public function setStatus(User $user, Store $store, StoreStatus $next): Store
    {
        $this->access->authorize($user, $store, StoreAbility::EditStore);
        $this->access->assertWritable($store);
        if (! $store->status->sellerCanBecome($next)) {
            throw new DomainException('invalid_transition', 'حالة المتجر هي «'.$store->status->label().'» مسبقاً.', 409);
        }

        $from = $store->status;
        $store->forceFill(['status' => $next])->save();
        $this->audit->record('store.status_changed', $store, ['from' => $from->value, 'to' => $next->value], $user);

        return $store;
    }

    /** [$kind] is logo or banner. Public bucket; the old image is deleted. */
    public function setImage(User $user, Store $store, string $kind, UploadedFile $file): Store
    {
        $this->access->authorize($user, $store, StoreAbility::EditStore);
        $this->access->assertWritable($store);

        $column = $kind.'_path';
        $old = $store->{$column};
        [, $extension] = FileSniffer::assert($file, FileSniffer::IMAGES, 'image', 'الصورة يجب أن تكون JPG أو PNG أو WEBP.');
        $path = "stores/{$store->id}/{$kind}-".Str::uuid()->toString().'.'.$extension;
        Storage::disk(self::MEDIA_DISK)->putFileAs(dirname($path), $file, basename($path), ['visibility' => 'public']);

        $store->forceFill([$column => $path])->save();
        if ($old) {
            Storage::disk(self::MEDIA_DISK)->delete($old);
        }
        $this->audit->record("store.{$kind}_updated", $store, [], $user);

        return $store;
    }

    public function suspend(User $admin, Store $store, string $reason): Store
    {
        if ($store->status === StoreStatus::Suspended) {
            throw new DomainException('already_suspended', 'المتجر موقوف مسبقاً.', 409);
        }

        $from = $store->status;
        $store->forceFill(['status' => StoreStatus::Suspended, 'suspension_reason' => $reason])->save();
        $this->audit->record('store.suspended', $store, ['from' => $from->value, 'reason' => $reason], $admin);

        return $store;
    }

    /** Back to active; the seller can close it again themselves. */
    public function reinstate(User $admin, Store $store): Store
    {
        if ($store->status !== StoreStatus::Suspended) {
            throw new DomainException('not_suspended', 'المتجر غير موقوف.', 409);
        }

        $store->forceFill(['status' => StoreStatus::Active, 'suspension_reason' => null])->save();
        $this->audit->record('store.reinstated', $store, [], $admin);

        return $store;
    }

    /**
     * A URL-safe slug from the store name (Arabic is transliterated), made
     * unique with a short random suffix. Slugs never change afterwards, so
     * shared links keep working.
     */
    private function uniqueSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name), 60, '') ?: 'store';
        $slug = $base;
        while (Store::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.Str::lower(Str::random(5));
        }

        return $slug;
    }
}
