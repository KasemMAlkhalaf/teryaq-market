<?php

namespace Tests\Feature\Catalog;

use App\Modules\Catalog\Models\Product;
use App\Modules\Identity\Enums\RoleName;
use App\Shared\Audit\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SellerProductTest extends TestCase
{
    use CatalogTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media');
        $this->makeCatalog();
    }

    public function test_a_seller_publishes_a_product_with_images_and_variants(): void
    {
        [$owner, , $store] = $this->approvedSeller();
        $admin = $this->userWithRole(RoleName::Admin);
        $base = "/api/v1/seller/stores/{$store->id}/products";

        // 1. Draft with two variants and typed specs.
        $product = $this->postJson($base, $this->productPayload(), $this->asUser($owner))
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.slug', 'nova-x9')
            ->assertJsonCount(2, 'data.variants')
            ->assertJsonPath('data.variants.0.is_default', true)
            ->assertJsonPath('data.variants.1.sku', 'NOVA-X9-256')
            ->assertJsonPath('data.option_names', ['storage', 'color'])
            ->assertJsonPath('data.category.breadcrumb.0.slug', 'electronics')
            ->json('data');

        $specs = collect($product['specs'])->keyBy('code');
        $this->assertSame(8, $specs['ram']['value']);
        $this->assertTrue($specs['nfc']['value']);
        $this->assertSame('سوريا', $specs['origin']['value']);

        // 2. Not visible to customers, and can't be submitted without a photo.
        $this->getJson('/api/v1/catalog/products/nova-x9')->assertNotFound();
        $this->postJson("$base/{$product['id']}/submit", [], $this->asUser($owner))
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'product_incomplete')
            ->assertJsonStructure(['error' => ['details' => ['images']]]);

        // 3. Photos: stored on the public bucket, with their size.
        $headers = [...$this->asUser($owner), 'Accept' => 'application/json'];
        $this->post("$base/{$product['id']}/images", ['image' => $this->photo('small.jpg', 120)], $headers)
            ->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['image']]]);
        $images = $this->post("$base/{$product['id']}/images", ['image' => $this->photo('front.jpg')], $headers)->assertCreated()->json('data.images');
        $this->post("$base/{$product['id']}/images", ['image' => $this->photo('back.png')], $headers)->assertCreated();
        $this->assertSame(600, $images[0]['width']);
        Storage::disk('media')->assertExists(Product::find($product['id'])->images()->first()->path);

        // 4. Submit, then the admin approves: now public, with breadcrumb and images.
        $this->postJson("$base/{$product['id']}/submit", [], $this->asUser($owner))->assertOk()->assertJsonPath('data.status', 'pending_review');
        $this->patchJson("$base/{$product['id']}", ['name_ar' => 'تغيير'], $this->asUser($owner))
            ->assertStatus(409)->assertJsonPath('error.code', 'product_in_review');
        $this->getJson('/api/v1/admin/products?status=pending_review', $this->asUser($admin))
            ->assertOk()->assertJsonCount(1, 'data');
        $this->postJson("/api/v1/admin/products/{$product['id']}/approve", [], $this->asUser($admin))
            ->assertOk()->assertJsonPath('data.status', 'active');

        $this->getJson('/api/v1/catalog/products/nova-x9')
            ->assertOk()
            ->assertJsonCount(2, 'data.images')
            ->assertJsonPath('data.brand.slug', 'nova')
            ->assertJsonMissingPath('data.rejection_reason')
            ->assertJsonPath('data.variants.0.offers', []);

        // 5. Editing a published product takes it back to draft (re-review).
        $this->patchJson("$base/{$product['id']}", ['description_ar' => 'وصف جديد'], $this->asUser($owner))
            ->assertOk()->assertJsonPath('data.status', 'draft');
        $this->getJson('/api/v1/catalog/products/nova-x9')->assertNotFound();

        $this->assertSame(
            ['product.created', 'product.image_added', 'product.image_added', 'product.submitted', 'product.approved', 'product.reopened', 'product.updated'],
            AuditLog::where('subject_type', 'product')->orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_specs_are_checked_against_their_category(): void
    {
        [$owner, , $store] = $this->approvedSeller();

        $this->postJson("/api/v1/seller/stores/{$store->id}/products", $this->productPayload([
            'attributes' => ['ram' => 'كثير', 'nfc' => 'ربما', 'origin' => 'المريخ', 'colour_depth' => 5],
        ]), $this->asUser($owner))
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['attributes.ram', 'attributes.nfc', 'attributes.origin', 'attributes.colour_depth']]]);
        $this->assertSame(0, Product::count(), 'nothing is half-created');

        $this->postJson("/api/v1/seller/stores/{$store->id}/products", $this->productPayload(['variants' => []]), $this->asUser($owner))
            ->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['variants']]]);
    }

    public function test_required_specs_must_be_filled_before_review(): void
    {
        [$owner, , $store] = $this->approvedSeller();
        $base = "/api/v1/seller/stores/{$store->id}/products";
        $id = $this->postJson($base, $this->productPayload(['attributes' => []]), $this->asUser($owner))->assertCreated()->json('data.id');
        $this->post("$base/$id/images", ['image' => $this->photo()], [...$this->asUser($owner), 'Accept' => 'application/json'])->assertCreated();

        $this->postJson("$base/$id/submit", [], $this->asUser($owner))
            ->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['attributes.ram']]]);

        $this->patchJson($base."/$id", ['attributes' => ['ram' => 12]], $this->asUser($owner))->assertOk();
        $this->postJson("$base/$id/submit", [], $this->asUser($owner))->assertOk();
    }

    public function test_rejection_with_a_reason_then_fix_and_resubmit(): void
    {
        [$owner, , $store] = $this->approvedSeller();
        $admin = $this->userWithRole(RoleName::Admin);
        $base = "/api/v1/seller/stores/{$store->id}/products";
        $id = $this->postJson($base, $this->productPayload(), $this->asUser($owner))->json('data.id');
        $this->post("$base/$id/images", ['image' => $this->photo()], [...$this->asUser($owner), 'Accept' => 'application/json']);
        $this->postJson("$base/$id/submit", [], $this->asUser($owner))->assertOk();

        $this->postJson("/api/v1/admin/products/$id/reject", [], $this->asUser($admin))->assertStatus(422);
        $this->postJson("/api/v1/admin/products/$id/reject", ['reason' => 'الصور غير واضحة'], $this->asUser($admin))
            ->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->getJson("$base/$id", $this->asUser($owner))->assertJsonPath('data.rejection_reason', 'الصور غير واضحة');

        $this->postJson("/api/v1/admin/products/$id/approve", [], $this->asUser($admin))
            ->assertStatus(409)->assertJsonPath('error.code', 'invalid_transition');
        $this->postJson("$base/$id/submit", [], $this->asUser($owner))->assertOk()->assertJsonPath('data.status', 'pending_review');
        $this->postJson("$base/$id/withdraw", [], $this->asUser($owner))->assertOk()->assertJsonPath('data.status', 'draft');
    }

    public function test_products_belong_to_their_seller_and_need_the_right_store_permission(): void
    {
        [$ownerA, , $storeA] = $this->approvedSeller(name: 'أ');
        [$ownerB, , $storeB] = $this->approvedSeller(name: 'ب');
        $id = $this->postJson("/api/v1/seller/stores/{$storeA->id}/products", $this->productPayload(), $this->asUser($ownerA))->json('data.id');

        // Another seller, through their own store: not found.
        $this->getJson("/api/v1/seller/stores/{$storeB->id}/products/$id", $this->asUser($ownerB))->assertNotFound();
        $this->patchJson("/api/v1/seller/stores/{$storeB->id}/products/$id", ['name_ar' => 'سرقة'], $this->asUser($ownerB))->assertNotFound();

        // Staff without products.manage can look but not change.
        $clerk = $this->userWithRole(RoleName::Seller);
        $storeA->members()->attach($clerk->id, ['role' => 'staff', 'permissions' => '["orders.process"]']);
        $this->getJson("/api/v1/seller/stores/{$storeA->id}/products/$id", $this->asUser($clerk))->assertOk();
        $this->patchJson("/api/v1/seller/stores/{$storeA->id}/products/$id", ['name_ar' => 'تغيير'], $this->asUser($clerk))->assertForbidden();

        // Variants: the default can't be removed or switched off.
        $variants = Product::find($id)->variants;
        $this->deleteJson("/api/v1/seller/stores/{$storeA->id}/products/$id/variants/{$variants[0]->id}", [], $this->asUser($ownerA))
            ->assertStatus(409)->assertJsonPath('error.code', 'default_variant');
        $this->patchJson("/api/v1/seller/stores/{$storeA->id}/products/$id/variants/{$variants[1]->id}", ['is_default' => true], $this->asUser($ownerA))
            ->assertOk()->assertJsonPath('data.variants.0.id', $variants[1]->id);
        $this->deleteJson("/api/v1/seller/stores/{$storeA->id}/products/$id/variants/{$variants[0]->id}", [], $this->asUser($ownerA))
            ->assertOk()->assertJsonCount(1, 'data.variants');
    }

    public function test_moderation_is_for_moderators(): void
    {
        [$owner, , $store] = $this->approvedSeller();
        $id = $this->postJson("/api/v1/seller/stores/{$store->id}/products", $this->productPayload(), $this->asUser($owner))->json('data.id');

        $this->postJson("/api/v1/admin/products/$id/approve", [], $this->asUser($owner))->assertForbidden();
        $this->postJson("/api/v1/admin/products/$id/approve", [], $this->asUser($this->userWithRole(RoleName::Support)))->assertForbidden();
    }
}
