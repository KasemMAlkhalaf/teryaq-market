<?php

namespace Tests\Feature\Sellers;

use App\Modules\Identity\Enums\RoleName;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Sellers\Enums\SellerStatus;
use App\Modules\Sellers\Models\Store;
use App\Shared\Audit\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StoreManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_approved_seller_creates_a_store_with_a_main_warehouse(): void
    {
        [$owner] = $this->approvedSeller(withStore: false);

        $response = $this->postJson('/api/v1/seller/stores', [
            'name' => 'متجر الياسمين',
            'city' => 'حمص',
            'phone' => '0944 555 666',
            'description' => '<script>alert(1)</script>عطور وهدايا',
            'lat' => 34.73,
            'lng' => 36.71,
        ], $this->asUser($owner))
            ->assertCreated()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.phone', '+963944555666')
            ->assertJsonPath('data.description', 'alert(1)عطور وهدايا')
            ->assertJsonPath('data.my_role', 'owner');

        $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', $response->json('data.slug'));
        $this->assertTrue(Warehouse::where('store_id', $response->json('data.id'))->exists());

        // Outside Syria is refused.
        $this->postJson('/api/v1/seller/stores', ['name' => 'ثاني', 'city' => 'حمص', 'lat' => 48.85, 'lng' => 2.35], $this->asUser($owner))
            ->assertStatus(422);
    }

    public function test_only_approved_sellers_open_stores_and_within_the_limit(): void
    {
        [$owner, $seller] = $this->approvedSeller(withStore: false);
        config(['market.sellers.max_stores' => 2]);

        $this->postJson('/api/v1/seller/stores', ['name' => 'أول', 'city' => 'دمشق'], $this->asUser($owner))->assertCreated();
        $this->postJson('/api/v1/seller/stores', ['name' => 'أول', 'city' => 'دمشق'], $this->asUser($owner))
            ->assertCreated(); // same name: slug gets a suffix
        $this->postJson('/api/v1/seller/stores', ['name' => 'ثالث', 'city' => 'دمشق'], $this->asUser($owner))
            ->assertStatus(422)->assertJsonPath('error.code', 'store_limit');
        $this->assertSame(2, Store::distinct('slug')->count('slug'));

        $seller->forceFill(['status' => SellerStatus::Suspended])->save();
        config(['market.sellers.max_stores' => 5]);
        $this->postJson('/api/v1/seller/stores', ['name' => 'رابع', 'city' => 'دمشق'], $this->asUser($owner))
            ->assertForbidden()->assertJsonPath('error.code', 'seller_not_approved');
    }

    public function test_sellers_cannot_see_or_touch_each_others_stores(): void
    {
        [$ownerA, , $storeA] = $this->approvedSeller(name: 'متجر أ');
        [$ownerB, , $storeB] = $this->approvedSeller(name: 'متجر ب');

        $this->getJson('/api/v1/seller/stores', $this->asUser($ownerA))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $storeA->id);

        // 404, not 403: other stores' ids can't be probed.
        $this->getJson("/api/v1/seller/stores/{$storeB->id}", $this->asUser($ownerA))->assertNotFound();
        $this->patchJson("/api/v1/seller/stores/{$storeB->id}", ['name' => 'مخترق'], $this->asUser($ownerA))->assertNotFound();
        $this->getJson("/api/v1/seller/stores/{$storeB->id}/members", $this->asUser($ownerA))->assertNotFound();
        $this->postJson("/api/v1/seller/stores/{$storeB->id}/members", ['phone' => $ownerA->phone, 'role' => 'manager'], $this->asUser($ownerA))->assertNotFound();

        $this->assertSame('متجر ب', $storeB->fresh()->name);
    }

    public function test_owners_edit_and_close_their_store_and_staff_suspension_wins(): void
    {
        [$owner, , $store] = $this->approvedSeller();
        $admin = $this->userWithRole(RoleName::Admin);

        $this->patchJson("/api/v1/seller/stores/{$store->id}", ['return_policy' => 'إرجاع خلال 14 يوماً'], $this->asUser($owner))
            ->assertOk()->assertJsonPath('data.return_policy', 'إرجاع خلال 14 يوماً');
        $this->postJson("/api/v1/seller/stores/{$store->id}/status", ['status' => 'inactive'], $this->asUser($owner))
            ->assertOk()->assertJsonPath('data.status', 'inactive');
        $this->postJson("/api/v1/seller/stores/{$store->id}/status", ['status' => 'inactive'], $this->asUser($owner))->assertStatus(409);
        $this->postJson("/api/v1/seller/stores/{$store->id}/status", ['status' => 'suspended'], $this->asUser($owner))->assertStatus(422);

        $this->postJson("/api/v1/admin/stores/{$store->id}/suspend", ['reason' => 'منتجات مخالفة'], $this->asUser($admin))
            ->assertOk()->assertJsonPath('data.status', 'suspended');
        $this->patchJson("/api/v1/seller/stores/{$store->id}", ['name' => 'جديد'], $this->asUser($owner))
            ->assertForbidden()->assertJsonPath('error.code', 'store_suspended');
        $this->postJson("/api/v1/seller/stores/{$store->id}/status", ['status' => 'active'], $this->asUser($owner))->assertForbidden();
        // Still readable, with the reason.
        $this->getJson("/api/v1/seller/stores/{$store->id}", $this->asUser($owner))
            ->assertOk()->assertJsonPath('data.suspension_reason', 'منتجات مخالفة');

        $this->postJson("/api/v1/admin/stores/{$store->id}/reinstate", [], $this->asUser($admin))
            ->assertOk()->assertJsonPath('data.status', 'active');

        $this->assertSame(
            ['store.updated', 'store.status_changed', 'store.suspended', 'store.reinstated'],
            AuditLog::orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_customers_only_see_active_stores_of_approved_sellers(): void
    {
        [, $seller, $store] = $this->approvedSeller();
        $this->assertTrue(Store::visible()->whereKey($store->id)->exists());

        $seller->forceFill(['status' => SellerStatus::Suspended])->save();
        $this->assertFalse(Store::visible()->whereKey($store->id)->exists());
        $this->assertSame('active', $store->fresh()->status->value, 'the store keeps its own status');
    }

    public function test_logo_upload_goes_to_the_public_bucket_and_replaces_the_old_one(): void
    {
        Storage::fake('media');
        [$owner, , $store] = $this->approvedSeller();
        $headers = [...$this->asUser($owner), 'Accept' => 'application/json'];

        $first = $this->post("/api/v1/seller/stores/{$store->id}/logo", ['image' => UploadedFile::fake()->image('logo.png', 400, 400)], $headers)
            ->assertOk()->json('data.logo_url');
        $firstPath = $store->fresh()->logo_path;
        Storage::disk('media')->assertExists($firstPath);
        $this->assertStringContainsString($firstPath, $first);

        $this->post("/api/v1/seller/stores/{$store->id}/logo", ['image' => UploadedFile::fake()->image('logo2.webp')], $headers)->assertOk();
        Storage::disk('media')->assertMissing($firstPath);

        $this->post("/api/v1/seller/stores/{$store->id}/logo", ['image' => UploadedFile::fake()->create('logo.pdf', 10, 'application/pdf')], $headers)
            ->assertStatus(422);
    }

    public function test_admins_list_stores_with_the_right_permission(): void
    {
        $this->approvedSeller(name: 'متجر أ');
        $this->getJson('/api/v1/admin/stores', $this->asUser($this->userWithRole(RoleName::Support)))->assertForbidden();
        $this->getJson('/api/v1/admin/stores?search=متجر', $this->asUser($this->userWithRole(RoleName::Admin)))
            ->assertOk()->assertJsonCount(1, 'data');
    }
}
