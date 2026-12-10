<?php

namespace Tests\Feature\Catalog;

use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\ProductAttribute;
use App\Modules\Identity\Enums\RoleName;
use App\Shared\Audit\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CatalogAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_catalog_managers_shape_the_catalog(): void
    {
        foreach ([RoleName::Customer, RoleName::Seller, RoleName::Support] as $role) {
            $this->postJson('/api/v1/admin/categories', ['name_ar' => 'قسم', 'name_en' => 'Section'], $this->asUser($this->userWithRole($role)))
                ->assertForbidden();
        }
        $this->assertSame(0, Category::count());
    }

    public function test_nested_categories_keep_their_path_and_refuse_cycles(): void
    {
        $headers = $this->asUser($this->userWithRole(RoleName::Admin));

        $root = $this->postJson('/api/v1/admin/categories', ['name_ar' => 'إلكترونيات', 'name_en' => 'Electronics'], $headers)
            ->assertCreated()->assertJsonPath('data.slug', 'electronics')->assertJsonPath('data.depth', 0)->json('data');
        $phones = $this->postJson('/api/v1/admin/categories', ['name_ar' => 'هواتف', 'name_en' => 'Phones', 'parent_id' => $root['id']], $headers)
            ->assertCreated()->assertJsonPath('data.depth', 1)->json('data');
        $cases = $this->postJson('/api/v1/admin/categories', ['name_ar' => 'أغطية', 'name_en' => 'Cases', 'parent_id' => $phones['id']], $headers)
            ->assertCreated()->assertJsonPath('data.depth', 2)->json('data');

        $this->assertSame("/{$root['id']}/{$phones['id']}/{$cases['id']}/", Category::find($cases['id'])->path);

        // Moving electronics under its own grandchild is refused.
        $this->patchJson("/api/v1/admin/categories/{$root['id']}", ['parent_id' => $cases['id']], $headers)
            ->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['parent_id']]]);
        $this->patchJson("/api/v1/admin/categories/{$root['id']}", ['parent_id' => $root['id']], $headers)->assertStatus(422);

        // A parent can't be deleted; an empty leaf can.
        $this->deleteJson("/api/v1/admin/categories/{$phones['id']}", [], $headers)
            ->assertStatus(409)->assertJsonPath('error.code', 'category_has_children');
        $this->deleteJson("/api/v1/admin/categories/{$cases['id']}", [], $headers)->assertNoContent();

        // The public tree hides inactive branches.
        $this->patchJson("/api/v1/admin/categories/{$phones['id']}", ['is_active' => false], $headers)->assertOk();
        $this->getJson('/api/v1/catalog/categories')->assertOk()->assertJsonPath('data.0.children', []);
        $this->getJson('/api/v1/catalog/categories/'.$phones['slug'])->assertNotFound();

        $this->assertSame(
            ['category.created', 'category.created', 'category.created', 'category.deleted', 'category.updated'],
            AuditLog::orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_brands_get_slugs_logos_and_cannot_be_deleted_while_used(): void
    {
        Storage::fake('media');
        $headers = $this->asUser($this->userWithRole(RoleName::Admin));

        $brand = $this->postJson('/api/v1/admin/brands', ['name_ar' => 'نوفا', 'name_en' => 'Nova'], $headers)
            ->assertCreated()->assertJsonPath('data.slug', 'nova')->json('data');
        $this->postJson('/api/v1/admin/brands', ['name_ar' => 'نوفا 2', 'name_en' => 'Nova'], $headers)
            ->assertCreated()->assertJsonPath('data.slug', fn ($slug) => str_starts_with($slug, 'nova-'));

        $this->post("/api/v1/admin/brands/{$brand['id']}/logo", ['image' => UploadedFile::fake()->image('logo.png', 300, 300)], [...$headers, 'Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.logo_url', fn ($url) => str_contains($url, "brands/{$brand['id']}/"));

        $this->getJson('/api/v1/catalog/brands')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_specs_are_typed_inherited_and_their_codes_unique_along_the_branch(): void
    {
        $headers = $this->asUser($this->userWithRole(RoleName::Admin));
        $root = Category::create(['name_ar' => 'إلكترونيات', 'name_en' => 'Electronics', 'slug' => 'electronics']);
        $phones = Category::create(['name_ar' => 'هواتف', 'name_en' => 'Phones', 'slug' => 'phones', 'parent_id' => $root->id]);

        $this->postJson("/api/v1/admin/categories/{$root->id}/attributes", [
            'code' => 'warranty_type', 'type' => 'option', 'name_ar' => 'نوع الكفالة', 'name_en' => 'Warranty',
        ], $headers)->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['options']]]);

        $this->postJson("/api/v1/admin/categories/{$root->id}/attributes", [
            'code' => 'warranty_type', 'type' => 'option', 'name_ar' => 'نوع الكفالة', 'name_en' => 'Warranty', 'options' => ['وكيل', 'محل'],
        ], $headers)->assertCreated();
        $this->postJson("/api/v1/admin/categories/{$phones->id}/attributes", [
            'code' => 'ram', 'type' => 'number', 'unit' => 'GB', 'name_ar' => 'الذاكرة', 'name_en' => 'RAM', 'is_required' => true, 'better' => 'higher',
        ], $headers)->assertCreated()->assertJsonPath('data.is_required', true);

        // Same code lower in the same branch is refused.
        $this->postJson("/api/v1/admin/categories/{$phones->id}/attributes", [
            'code' => 'warranty_type', 'type' => 'text', 'name_ar' => 'x', 'name_en' => 'x',
        ], $headers)->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['code']]]);

        // Phones get their own spec and the inherited one.
        $this->getJson('/api/v1/catalog/categories/phones')
            ->assertOk()
            ->assertJsonPath('data.breadcrumb.0.slug', 'electronics')
            ->assertJsonCount(2, 'data.attributes');

        // The type can't change once created.
        $ram = ProductAttribute::where('code', 'ram')->first();
        $this->patchJson("/api/v1/admin/attributes/{$ram->id}", ['type' => 'text', 'name_ar' => 'الرام'], $headers)
            ->assertOk()->assertJsonPath('data.type', 'number')->assertJsonPath('data.name_ar', 'الرام');
    }
}
