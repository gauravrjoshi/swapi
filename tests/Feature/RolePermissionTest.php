<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use App\Enums\RoleEnums;
use App\Enums\PermissionEmnum;
use App\Services\RolePermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class RolePermissionTest extends TestCase
{
    use RefreshDatabase;

    private RolePermissionService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new RolePermissionService();
    }

    /**
     * Test seeding roles and permissions from enums.
     */
    public function test_can_seed_roles_and_permissions_from_enums()
    {
        // Act
        $this->service->seedFromEnums();

        // Assert permissions were seeded
        foreach (PermissionEmnum::cases() as $case) {
            $this->assertDatabaseHas('permissions', [
                'name' => $case->value,
                'guard_name' => 'web',
            ]);
        }

        // Assert roles were seeded
        foreach (RoleEnums::cases() as $case) {
            $this->assertDatabaseHas('roles', [
                'name' => $case->value,
                'guard_name' => 'web',
            ]);
        }
    }

    /**
     * Test synchronizing permissions for a role.
     */
    public function test_can_sync_permissions_for_a_role()
    {
        // Seed first
        $this->service->seedFromEnums();

        $role = RoleEnums::ADMIN->value;
        $permissions = [
            PermissionEmnum::VIEW_DASHBOARD->value,
            PermissionEmnum::MANAGE_TRANSACTIONS->value,
        ];

        // Act
        $updatedRole = $this->service->syncPermissionsForRole($role, $permissions);

        // Assert
        $this->assertTrue($updatedRole->hasPermissionTo(PermissionEmnum::VIEW_DASHBOARD->value));
        $this->assertTrue($updatedRole->hasPermissionTo(PermissionEmnum::MANAGE_TRANSACTIONS->value));
        $this->assertFalse($updatedRole->hasPermissionTo(PermissionEmnum::MANAGE_ACCOUNTS->value));
    }

    /**
     * Test assigning a role to a user.
     */
    public function test_can_assign_role_to_user()
    {
        // Seed first
        $this->service->seedFromEnums();

        $user = User::factory()->create([
            'is_admin' => false,
        ]);

        // Act
        $this->service->assignRoleToUser($user, RoleEnums::ADMIN->value);

        // Assert
        $this->assertTrue($user->hasRole(RoleEnums::ADMIN->value));
    }

    /**
     * Test self-healing role creation during assignment.
     */
    public function test_can_assign_unseeded_role_to_user_due_to_self_healing()
    {
        $user = User::factory()->create([
            'is_admin' => false,
        ]);

        // Act - assign role that has not been seeded in DB yet
        $this->service->assignRoleToUser($user, 'new-role');

        // Assert
        $this->assertTrue($user->hasRole('new-role'));
        $this->assertDatabaseHas('roles', [
            'name' => 'new-role',
            'guard_name' => 'web',
        ]);
    }

    /**
     * Test self-healing role and permission creation during synchronization.
     */
    public function test_can_sync_unseeded_permissions_due_to_self_healing()
    {
        // Act - sync unseeded permissions for an unseeded role
        $updatedRole = $this->service->syncPermissionsForRole('dynamic-role', ['dynamic-permission-1', 'dynamic-permission-2']);

        // Assert
        $this->assertDatabaseHas('roles', [
            'name' => 'dynamic-role',
            'guard_name' => 'web',
        ]);
        $this->assertDatabaseHas('permissions', [
            'name' => 'dynamic-permission-1',
            'guard_name' => 'web',
        ]);
        $this->assertTrue($updatedRole->hasPermissionTo('dynamic-permission-1'));
        $this->assertTrue($updatedRole->hasPermissionTo('dynamic-permission-2'));
    }

    /**
     * Test role management route access control.
     */
    public function test_roles_route_cannot_be_accessed_by_guests()
    {
        $response = $this->get('/admin/roles');
        $response->assertRedirect('/login');
    }

    public function test_roles_route_cannot_be_accessed_by_non_admin_users()
    {
        $user = User::factory()->create([
            'is_admin' => false,
        ]);

        $response = $this->actingAs($user)->get('/admin/roles');
        $response->assertStatus(403);
    }

    public function test_roles_route_can_be_accessed_by_admin_users()
    {
        $user = User::factory()->create([
            'is_admin' => true,
        ]);

        $response = $this->actingAs($user)->get('/admin/roles');
        $response->assertStatus(200);
        $response->assertSee('view all transactions');
    }

    public function test_admin_can_toggle_view_all_transactions_for_member_role_in_roles_component()
    {
        $admin = User::factory()->create(['is_admin' => true, 'unid' => 'ws-toggle']);
        $this->service->seedFromEnums();

        $this->actingAs($admin);

        Volt::test('roles-permissions-component')
            ->assertSee('view all transactions')
            ->call('togglePermission', RoleEnums::MEMBER->value, PermissionEmnum::VIEW_ALL_TRANSACTIONS->value);

        $memberRole = Role::findByName(RoleEnums::MEMBER->value, 'web');
        $this->assertTrue($memberRole->hasPermissionTo(PermissionEmnum::VIEW_ALL_TRANSACTIONS->value, 'web'));
    }

    public function test_member_transaction_visibility_is_controlled_by_view_all_transactions_permission_and_is_read_only()
    {
        $memberA = User::factory()->create(['name' => 'Member A', 'is_admin' => false, 'unid' => 'ws-shared']);
        $memberB = User::factory()->create(['name' => 'Member B', 'is_admin' => false, 'unid' => 'ws-shared']);
        $outsider = User::factory()->create(['name' => 'Outsider', 'is_admin' => false, 'unid' => 'ws-other']);

        $this->service->seedFromEnums();

        $accA = Account::create(['user_id' => $memberA->id, 'name' => 'Acc A', 'balance' => 1000, 'initial_balance' => 1000]);
        $accB = Account::create(['user_id' => $memberB->id, 'name' => 'Acc B', 'balance' => 2000, 'initial_balance' => 2000]);
        $accOut = Account::create(['user_id' => $outsider->id, 'name' => 'Acc Out', 'balance' => 3000, 'initial_balance' => 3000]);

        $txA = Transaction::create([
            'user_id' => $memberA->id,
            'account_id' => $accA->id,
            'account' => $accA->name,
            'type' => 'debit',
            'amount' => 150,
            'date' => '2026-08-01',
            'time' => '10:00:00',
            'description' => 'Member A Coffee',
            'transaction_details' => 'Member A Coffee',
        ]);

        $txB = Transaction::create([
            'user_id' => $memberB->id,
            'account_id' => $accB->id,
            'account' => $accB->name,
            'type' => 'debit',
            'amount' => 450,
            'date' => '2026-08-02',
            'time' => '11:00:00',
            'description' => 'Member B Groceries',
            'transaction_details' => 'Member B Groceries',
        ]);

        Transaction::create([
            'user_id' => $outsider->id,
            'account_id' => $accOut->id,
            'account' => $accOut->name,
            'type' => 'debit',
            'amount' => 999,
            'date' => '2026-08-03',
            'time' => '12:00:00',
            'description' => 'Outsider Secret Expense',
            'transaction_details' => 'Outsider Secret Expense',
        ]);

        // 1. Without permission: Member A sees only own transactions and cannot access Member B's
        $this->actingAs($memberA);
        Volt::test('all-transactions-component')
            ->assertSee('Member A Coffee')
            ->assertDontSee('Member B Groceries')
            ->assertDontSee('All Users');

        $this->actingAs($memberA, 'sanctum')
            ->getJson('/api/v1/transactions?user_id=' . $memberB->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonFragment(['description' => 'Member A Coffee'])
            ->assertJsonMissing(['description' => 'Member B Groceries']);

        $this->actingAs($memberA, 'sanctum')
            ->getJson('/api/v1/transactions/' . $txB->id)
            ->assertForbidden();

        // 2. Grant view_all_transactions to the 'member' role
        $this->service->syncPermissionsForRole(RoleEnums::MEMBER->value, [
            PermissionEmnum::VIEW_ALL_TRANSACTIONS->value,
        ]);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $memberA->refresh();

        // Now Member A sees Member B's transactions (same unid), NOT Outsider's
        $this->actingAs($memberA);
        Volt::test('all-transactions-component')
            ->assertSee('Member A Coffee')
            ->assertSee('Member B Groceries')
            ->assertDontSee('Outsider Secret Expense')
            ->assertSee('All Users');

        $this->actingAs($memberA, 'sanctum')
            ->getJson('/api/v1/transactions?user_id=' . $memberB->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonFragment(['description' => 'Member B Groceries']);

        $this->actingAs($memberA, 'sanctum')
            ->getJson('/api/v1/transactions/' . $txB->id)
            ->assertOk()
            ->assertJsonFragment(['description' => 'Member B Groceries']);

        // 3. Still strictly read-only: Member A cannot edit or delete Member B's transaction
        $this->actingAs($memberA)
            ->get('/transactions/' . $txB->id . '/edit')
            ->assertForbidden();

        $this->actingAs($memberA, 'sanctum')
            ->putJson('/api/v1/transactions/' . $txB->id, [
                'date' => '2026-08-02',
                'time' => '11:00',
                'type' => 'debit',
                'account_id' => $accB->id,
                'amount' => 500,
                'description' => 'Tampered',
            ])
            ->assertForbidden();

        $this->actingAs($memberA, 'sanctum')
            ->deleteJson('/api/v1/transactions/' . $txB->id)
            ->assertForbidden();

        $this->assertDatabaseHas('transactions', ['id' => $txB->id, 'description' => 'Member B Groceries']);
    }

    public function test_admin_can_grant_view_all_transactions_directly_to_one_member_without_affecting_other_members()
    {
        $admin = User::factory()->create(['name' => 'Admin User', 'is_admin' => true, 'unid' => 'ws-family']);
        $gaurav = User::factory()->create(['name' => 'Gaurav', 'is_admin' => false, 'unid' => 'ws-family']);
        $latika = User::factory()->create(['name' => 'Latika', 'is_admin' => false, 'unid' => 'ws-family']);

        $this->service->seedFromEnums();

        $accGaurav = Account::create(['user_id' => $gaurav->id, 'name' => 'Gaurav Bank', 'balance' => 1000, 'initial_balance' => 1000]);
        $accLatika = Account::create(['user_id' => $latika->id, 'name' => 'Latika Bank', 'balance' => 2000, 'initial_balance' => 2000]);

        $txGaurav = Transaction::create([
            'user_id' => $gaurav->id,
            'account_id' => $accGaurav->id,
            'account' => $accGaurav->name,
            'type' => 'debit',
            'amount' => 200,
            'date' => '2026-08-05',
            'time' => '09:00:00',
            'description' => 'Gaurav Lunch',
            'transaction_details' => 'Gaurav Lunch',
        ]);

        $txLatika = Transaction::create([
            'user_id' => $latika->id,
            'account_id' => $accLatika->id,
            'account' => $accLatika->name,
            'type' => 'debit',
            'amount' => 350,
            'date' => '2026-08-06',
            'time' => '14:00:00',
            'description' => 'Latika Books',
            'transaction_details' => 'Latika Books',
        ]);

        // Admin grants 'view_all_transactions' directly ONLY to Gaurav via /admin/roles component
        $this->actingAs($admin);
        Volt::test('roles-permissions-component')
            ->call('openUserPermissionsModal', $gaurav->id)
            ->call('toggleUserPermission', $gaurav->id, PermissionEmnum::VIEW_ALL_TRANSACTIONS->value);

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $gaurav->refresh();
        $latika->refresh();

        $this->assertTrue($gaurav->canViewAllTransactions());
        $this->assertFalse($latika->canViewAllTransactions());

        // Gaurav can view both Gaurav's and Latika's transactions (read-only on Latika's)
        $this->actingAs($gaurav);
        Volt::test('all-transactions-component')
            ->assertSee('Gaurav Lunch')
            ->assertSee('Latika Books')
            ->assertSee('All Users');

        $this->actingAs($gaurav, 'sanctum')
            ->getJson('/api/v1/transactions/' . $txLatika->id)
            ->assertOk();

        $this->actingAs($gaurav)
            ->get('/transactions/' . $txLatika->id . '/edit')
            ->assertForbidden();

        // Latika still sees ONLY her own transactions and cannot access Gaurav's
        $this->actingAs($latika);
        Volt::test('all-transactions-component')
            ->assertSee('Latika Books')
            ->assertDontSee('Gaurav Lunch')
            ->assertDontSee('All Users');

        $this->actingAs($latika, 'sanctum')
            ->getJson('/api/v1/transactions/' . $txGaurav->id)
            ->assertForbidden();

        // Admin revokes Gaurav's direct permission -> Gaurav goes back to seeing only his own
        $this->actingAs($admin);
        Volt::test('roles-permissions-component')
            ->call('toggleUserPermission', $gaurav->id, PermissionEmnum::VIEW_ALL_TRANSACTIONS->value);

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $gaurav->refresh();
        $this->assertFalse($gaurav->canViewAllTransactions());
    }
}
