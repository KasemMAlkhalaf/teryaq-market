<?php

namespace Tests\Feature\Sellers;

use App\Modules\Identity\Enums\RoleName;
use App\Modules\Sellers\Enums\StoreAbility;
use App\Modules\Sellers\Enums\StoreRole;
use App\Shared\Audit\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StoreStaffTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_adds_a_manager_who_adds_staff_with_specific_permissions(): void
    {
        [$owner, , $store] = $this->approvedSeller();
        $manager = $this->userWithRole(RoleName::Customer);
        $clerk = $this->userWithRole(RoleName::Customer);

        $this->postJson("/api/v1/seller/stores/{$store->id}/members", ['phone' => $manager->phone, 'role' => 'manager'], $this->asUser($owner))
            ->assertCreated()->assertJsonPath('data.role', 'manager');
        // Joining a store opens the seller dashboard.
        $this->assertTrue($manager->fresh()->hasRole(RoleName::Seller));

        $this->postJson("/api/v1/seller/stores/{$store->id}/members", [
            'phone' => '0'.substr($clerk->phone, 4), // local format
            'role' => 'staff',
            'permissions' => ['orders.process', 'orders.process'],
        ], $this->asUser($manager))
            ->assertCreated()
            ->assertJsonPath('data.permissions', ['orders.process']);

        $this->getJson("/api/v1/seller/stores/{$store->id}/members", $this->asUser($clerk))
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.role', 'owner')
            ->assertJsonPath('meta.grantable_permissions.0.value', 'products.manage');

        $this->assertSame(['store.member_added', 'store.member_added'], AuditLog::orderBy('id')->pluck('action')->all());
    }

    public function test_the_role_hierarchy_inside_a_store(): void
    {
        [$owner, , $store] = $this->approvedSeller();
        $manager = $this->userWithRole(RoleName::Seller);
        $clerk = $this->userWithRole(RoleName::Seller);
        $outsider = $this->userWithRole(RoleName::Customer);
        $store->members()->attach([
            $manager->id => ['role' => 'manager', 'permissions' => '[]'],
            $clerk->id => ['role' => 'staff', 'permissions' => '["products.manage"]'],
        ]);

        // Managers can't add or promote managers.
        $this->postJson("/api/v1/seller/stores/{$store->id}/members", ['phone' => $outsider->phone, 'role' => 'manager'], $this->asUser($manager))->assertForbidden();
        $this->patchJson("/api/v1/seller/stores/{$store->id}/members/{$clerk->id}", ['role' => 'manager'], $this->asUser($manager))->assertForbidden();
        // Staff can't manage anyone, nor edit the store.
        $this->postJson("/api/v1/seller/stores/{$store->id}/members", ['phone' => $outsider->phone, 'role' => 'staff'], $this->asUser($clerk))->assertForbidden();
        $this->patchJson("/api/v1/seller/stores/{$store->id}", ['name' => 'x y'], $this->asUser($clerk))->assertForbidden();
        $this->getJson("/api/v1/seller/stores/{$store->id}", $this->asUser($clerk))->assertOk()->assertJsonPath('data.my_permissions', ['products.manage']);
        // Nobody touches the owner, or themselves.
        $this->deleteJson("/api/v1/seller/stores/{$store->id}/members/{$owner->id}", [], $this->asUser($manager))
            ->assertForbidden()->assertJsonPath('error.code', 'cannot_change_owner');
        $this->deleteJson("/api/v1/seller/stores/{$store->id}/members/{$manager->id}", [], $this->asUser($manager))
            ->assertStatus(422)->assertJsonPath('error.code', 'cannot_target_self');
        // There is only one owner.
        $this->postJson("/api/v1/seller/stores/{$store->id}/members", ['phone' => $outsider->phone, 'role' => 'owner'], $this->asUser($owner))->assertStatus(422);

        // The manager changes staff permissions; the owner removes the manager.
        $this->patchJson("/api/v1/seller/stores/{$store->id}/members/{$clerk->id}", ['role' => 'staff', 'permissions' => ['inventory.manage']], $this->asUser($manager))
            ->assertOk()->assertJsonPath('data.permissions', ['inventory.manage']);
        $this->patchJson("/api/v1/seller/stores/{$store->id}/members/{$clerk->id}", ['role' => 'staff', 'permissions' => ['finance.view']], $this->asUser($manager))
            ->assertStatus(422); // not grantable
        $this->deleteJson("/api/v1/seller/stores/{$store->id}/members/{$manager->id}", [], $this->asUser($owner))->assertNoContent();

        // Left with no store and no business: the seller role goes too.
        $this->assertFalse($manager->fresh()->hasRole(RoleName::Seller));
        $this->getJson("/api/v1/seller/stores/{$store->id}", $this->asUser($manager))->assertForbidden();
    }

    public function test_adding_someone_needs_an_existing_active_account(): void
    {
        [$owner, , $store] = $this->approvedSeller();
        $suspended = $this->userWithRole(RoleName::Customer);
        $suspended->suspend('test');

        $this->postJson("/api/v1/seller/stores/{$store->id}/members", ['phone' => '0944000000', 'role' => 'staff'], $this->asUser($owner))
            ->assertNotFound()->assertJsonPath('error.code', 'user_not_found');
        $this->postJson("/api/v1/seller/stores/{$store->id}/members", ['phone' => $suspended->phone, 'role' => 'staff'], $this->asUser($owner))
            ->assertStatus(422)->assertJsonPath('error.code', 'user_suspended');
        $this->postJson("/api/v1/seller/stores/{$store->id}/members", ['phone' => $owner->phone, 'role' => 'staff'], $this->asUser($owner))
            ->assertStatus(409)->assertJsonPath('error.code', 'already_member');
    }

    public function test_store_role_abilities(): void
    {
        $this->assertTrue(StoreRole::Owner->can(StoreAbility::ViewFinance));
        $this->assertFalse(StoreRole::Manager->can(StoreAbility::ViewFinance));
        $this->assertTrue(StoreRole::Manager->can(StoreAbility::ManageStaff));
        $this->assertTrue(StoreRole::Staff->can(StoreAbility::ViewStore));
        $this->assertFalse(StoreRole::Staff->can(StoreAbility::ProcessOrders));
        $this->assertTrue(StoreRole::Staff->can(StoreAbility::ProcessOrders, ['orders.process']));
        // A non-grantable ability stored on the membership is ignored.
        $this->assertFalse(StoreRole::Staff->can(StoreAbility::ManageStaff, ['staff.manage']));
    }
}
