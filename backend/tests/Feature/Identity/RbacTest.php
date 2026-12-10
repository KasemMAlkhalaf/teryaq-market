<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Enums\RoleName;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Permissions;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RbacTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_endpoints_need_a_token(): void
    {
        $this->getJson('/api/v1/admin/roles')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'unauthenticated');
    }

    public function test_permissions_are_enforced_on_the_server(): void
    {
        foreach ([RoleName::Customer, RoleName::Seller] as $role) {
            $this->getJson('/api/v1/admin/roles', $this->asUser($this->userWithRole($role)))
                ->assertForbidden()
                ->assertJsonPath('error.code', 'forbidden');
        }

        foreach ([RoleName::Support, RoleName::Admin, RoleName::SuperAdmin] as $role) {
            $this->getJson('/api/v1/admin/roles', $this->asUser($this->userWithRole($role)))
                ->assertOk()
                ->assertJsonFragment(['name' => 'seller']);
        }
    }

    public function test_role_permissions_follow_the_catalogue(): void
    {
        $admin = $this->userWithRole(RoleName::Admin);
        $support = $this->userWithRole(RoleName::Support);
        $super = $this->userWithRole(RoleName::SuperAdmin);

        $this->assertTrue($admin->hasPermission(Permissions::SELLERS_REVIEW));
        $this->assertFalse($admin->hasPermission(Permissions::SETTINGS_MANAGE));
        $this->assertFalse($support->hasPermission(Permissions::SELLERS_REVIEW));
        $this->assertTrue($super->hasPermission(Permissions::SETTINGS_MANAGE));
        $this->assertTrue($super->hasPermission('anything.at.all'));
    }

    public function test_the_permission_seeder_is_idempotent(): void
    {
        $before = Role::with('permissions')->get()->mapWithKeys(fn ($r) => [$r->name => $r->permissions->pluck('name')->sort()->values()->all()]);

        $this->seed(RolesAndPermissionsSeeder::class);

        $after = Role::with('permissions')->get()->mapWithKeys(fn ($r) => [$r->name => $r->permissions->pluck('name')->sort()->values()->all()]);
        $this->assertEquals($before, $after);
        $this->assertSame(count(RoleName::cases()), Role::count());
    }
}
