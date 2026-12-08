<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;
use Laravel\Sanctum\Sanctum;

class AccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_create_account_with_banking_details()
    {
        $user = User::factory()->create();

        $data = [
            'name' => 'HDFC Savings',
            'balance' => 5000.00,
            'is_savings' => true,
            'bank_name' => 'HDFC Bank',
            'account_holder_name' => 'Gaurav Joshi',
            'account_number' => '1234567890',
            'ifsc_code' => 'HDFC0001234',
            'branch_address' => 'Mumbai, India',
            'account_type' => 'savings',
        ];

        Sanctum::actingAs($user, ['*']);
        $response = $this->postJson('/api/v1/accounts', $data);

        $response->assertStatus(201)
            ->assertJsonFragment([
                'name' => 'HDFC Savings',
                'bank_name' => 'HDFC Bank',
                'account_holder_name' => 'Gaurav Joshi',
                'account_number' => '1234567890',
                'ifsc_code' => 'HDFC0001234',
                'branch_address' => 'Mumbai, India',
                'account_type' => 'savings',
            ]);

        $this->assertDatabaseHas('accounts', [
            'name' => 'HDFC Savings',
            'bank_name' => 'HDFC Bank',
            'account_number' => '1234567890',
        ]);
    }

    public function test_can_update_account_with_banking_details()
    {
        $user = User::factory()->create();
        $account = Account::create([
            'name' => 'SBI General',
            'balance' => 1000.00,
            'user_id' => $user->id,
            'is_savings' => false,
            'account_type' => 'general',
        ]);

        $data = [
            'name' => 'SBI Updated',
            'bank_name' => 'State Bank of India',
            'account_holder_name' => 'Gaurav R. Joshi',
            'account_number' => '9876543210',
            'ifsc_code' => 'SBIN0004321',
            'branch_address' => 'Pune, India',
            'account_type' => 'savings',
        ];

        Sanctum::actingAs($user, ['*']);
        $response = $this->putJson("/api/v1/accounts/{$account->id}", $data);

        $response->assertStatus(200)
            ->assertJsonFragment([
                'name' => 'SBI Updated',
                'bank_name' => 'State Bank of India',
                'account_holder_name' => 'Gaurav R. Joshi',
                'account_number' => '9876543210',
                'ifsc_code' => 'SBIN0004321',
                'branch_address' => 'Pune, India',
                'account_type' => 'savings',
            ]);

        $this->assertDatabaseHas('accounts', [
            'id' => $account->id,
            'name' => 'SBI Updated',
            'bank_name' => 'State Bank of India',
            'account_number' => '9876543210',
        ]);
    }

    public function test_accounts_web_page_renders_grouped_by_type_with_filters_and_modal_crud()
    {
        $user = User::factory()->create(['name' => 'Gaurav']);

        Account::create([
            'name' => 'HDFC General',
            'balance' => 50000,
            'initial_balance' => 20000,
            'user_id' => $user->id,
            'account_type' => 'general',
            'bank_name' => 'HDFC Bank',
            'account_number' => '50100123456789',
        ]);

        Account::create([
            'name' => 'SBI Emergency',
            'balance' => 120000,
            'initial_balance' => 100000,
            'user_id' => $user->id,
            'account_type' => 'savings',
            'is_savings' => true,
            'bank_name' => 'State Bank of India',
        ]);

        Account::create([
            'name' => 'Regalia Credit Card',
            'balance' => 15000,
            'initial_balance' => 0,
            'user_id' => $user->id,
            'account_type' => 'liability',
            'bank_name' => 'HDFC Cards',
        ]);

        $this->actingAs($user)
            ->get('/accounts')
            ->assertOk()
            ->assertSee('Accounts')
            ->assertSee('General &amp; Operating Accounts', false)
            ->assertSee('Savings &amp; Reserve Accounts', false)
            ->assertSee('Liabilities &amp; Owed', false)
            ->assertSee('HDFC General')
            ->assertSee('SBI Emergency')
            ->assertSee('Regalia Credit Card')
            ->assertSee('•••• 6789');

        $this->actingAs($user);

        Volt::test('account-management-component')
            ->set('typeFilter', 'savings')
            ->assertSee('Showing 1 of 3 accounts')
            ->assertSee('SBI Emergency')
            ->assertDontSee('HDFC General')
            ->call('resetFilters')
            ->assertSee('Showing 3 of 3 accounts')
            ->call('toggleGrouped')
            ->assertSet('grouped', false)
            ->call('openCreate', 'liability')
            ->assertSet('showModal', true)
            ->assertSet('account_type', 'liability')
            ->set('name', 'Car Loan')
            ->set('initial_balance', 200000)
            ->set('remarks', 'EMI auto-debit on 5th of every month')
            ->call('save')
            ->assertSet('showModal', false)
            ->assertSee('Car Loan')
            ->assertSee('EMI auto-debit on 5th of every month');

        $carLoan = Account::where('name', 'Car Loan')->firstOrFail();
        $this->assertEquals('liability', $carLoan->account_type);
        $this->assertEquals(200000.00, (float) $carLoan->balance);
        $this->assertEquals('EMI auto-debit on 5th of every month', $carLoan->remarks);

        Volt::test('account-management-component')
            ->call('openEdit', $carLoan->id)
            ->assertSet('showModal', true)
            ->assertSet('remarks', 'EMI auto-debit on 5th of every month')
            ->set('balance', 180000)
            ->set('remarks', 'Updated EMI note')
            ->call('save')
            ->assertSet('showModal', false);

        $this->assertEquals(180000.00, (float) $carLoan->fresh()->balance);
        $this->assertEquals('Updated EMI note', $carLoan->fresh()->remarks);

        Volt::test('account-management-component')
            ->call('confirmDelete', $carLoan->id)
            ->call('deleteAccount');

        $this->assertSoftDeleted('accounts', ['id' => $carLoan->id]);
    }

    public function test_supports_all_six_account_types_across_api_dashboard_and_accounts_page()
    {
        app(\App\Services\RolePermissionService::class)->seedFromEnums();

        $user = User::factory()->create(['name' => 'Gaurav']);
        Sanctum::actingAs($user, ['*']);

        // Create Salary, Cash, and Investment via API
        $this->postJson('/api/v1/accounts', [
            'name' => 'HDFC Salary',
            'balance' => 80000,
            'account_type' => 'salary',
        ])->assertStatus(201)->assertJsonFragment(['account_type' => 'salary']);

        $this->postJson('/api/v1/accounts', [
            'name' => 'Cash Wallet',
            'balance' => 5000,
            'account_type' => 'cash',
        ])->assertStatus(201)->assertJsonFragment(['account_type' => 'cash']);

        $this->postJson('/api/v1/accounts', [
            'name' => 'Zerodha Mutual Funds',
            'balance' => 150000,
            'account_type' => 'investment',
        ])->assertStatus(201)->assertJsonFragment(['account_type' => 'investment']);

        Account::create(['name' => 'ICICI General', 'balance' => 15000, 'user_id' => $user->id, 'account_type' => 'general']);
        Account::create(['name' => 'SBI Savings', 'balance' => 50000, 'user_id' => $user->id, 'account_type' => 'savings']);
        Account::create(['name' => 'Credit Card', 'balance' => 20000, 'user_id' => $user->id, 'account_type' => 'liability']);

        // Verify DashboardService math:
        // Liquid (totalGeneral) = 80000 + 15000 + 5000 = 100000
        // Total Assets = 100000 + 50000 + 150000 = 300000
        // Net Worth = 300000 - 20000 = 280000
        $dashboard = app(\App\Services\DashboardService::class)->getDashboardData($user->id);
        $this->assertEquals(100000.0, $dashboard['totalGeneral']);
        $this->assertEquals(300000.0, $dashboard['totalAssets']);
        $this->assertEquals(20000.0, $dashboard['totalLiabilities']);
        $this->assertEquals(280000.0, $dashboard['netWorth']);

        // Verify /accounts displays all 6 grouped sections
        $this->actingAs($user)
            ->get('/accounts')
            ->assertOk()
            ->assertSee('Salary Accounts')
            ->assertSee('General &amp; Operating Accounts', false)
            ->assertSee('Cash &amp; Wallets', false)
            ->assertSee('Savings &amp; Reserve Accounts', false)
            ->assertSee('Investment Accounts')
            ->assertSee('Liabilities &amp; Owed', false);
    }

    public function test_joint_account_grants_full_shared_access_without_double_counting_workspace_net_worth()
    {
        app(\App\Services\RolePermissionService::class)->seedFromEnums();

        $gaurav = User::factory()->create(['name' => 'Gaurav Joshi', 'is_admin' => false, 'unid' => 'ws-joint']);
        $latika = User::factory()->create(['name' => 'Latika Joshi', 'is_admin' => false, 'unid' => 'ws-joint']);
        $admin = User::factory()->create(['name' => 'Admin User', 'is_admin' => true, 'unid' => 'ws-joint']);

        // Private account for Gaurav only
        $privateAcc = Account::create([
            'name' => 'Gaurav HDFC Private',
            'balance' => 30000,
            'initial_balance' => 30000,
            'user_id' => $gaurav->id,
            'account_type' => 'general',
        ]);

        // Gaurav creates a Joint Account (P&S Bank) with Latika via Livewire modal
        $this->actingAs($gaurav);
        Volt::test('account-management-component')
            ->call('openCreate', 'savings')
            ->set('name', 'P&S Punjab & Sind Bank')
            ->set('initial_balance', 100000)
            ->set('bank_name', 'Punjab & Sind Bank')
            ->call('toggleHolder', $latika->id)
            ->call('save')
            ->assertSet('showModal', false);

        $jointAcc = Account::with('holders')->where('name', 'P&S Punjab & Sind Bank')->firstOrFail();
        $this->assertTrue($jointAcc->isJoint());
        $this->assertTrue($jointAcc->isOwnedBy($gaurav));
        $this->assertTrue($jointAcc->isOwnedBy($latika));
        $this->assertEquals('Gaurav & Latika', $jointAcc->holder_names);

        // Both Gaurav and Latika see the joint account on /accounts
        $this->actingAs($latika)
            ->get('/accounts')
            ->assertOk()
            ->assertSee('P&amp;S Punjab &amp; Sind Bank', false)
            ->assertSee('Joint')
            ->assertSee('Gaurav &amp; Latika', false)
            ->assertDontSee('Gaurav HDFC Private');

        // Workspace-wide dashboard counts joint account ONCE (100000 + 30000 = 130000, NOT 230000)
        $this->actingAs($admin);
        $workspaceDashboard = app(\App\Services\DashboardService::class)->getDashboardData(null);
        $this->assertEquals(130000.0, $workspaceDashboard['netWorth']);

        // Gaurav logs transactions on both his private account and the joint account
        $privateTx = Transaction::create([
            'user_id' => $gaurav->id,
            'account_id' => $privateAcc->id,
            'account' => $privateAcc->name,
            'type' => 'debit',
            'amount' => 500,
            'date' => '2026-08-10',
            'time' => '10:00:00',
            'description' => 'Gaurav Private Coffee',
            'transaction_details' => 'Gaurav Private Coffee',
        ]);

        $jointTx = Transaction::create([
            'user_id' => $gaurav->id,
            'account_id' => $jointAcc->id,
            'account' => $jointAcc->name,
            'type' => 'debit',
            'amount' => 2500,
            'date' => '2026-08-11',
            'time' => '11:00:00',
            'description' => 'Family Utility Bill',
            'transaction_details' => 'Family Utility Bill',
        ]);

        // Latika sees the joint transaction (NOT Gaurav's private one) and has full edit/add/delete access on joint account
        $this->actingAs($latika);
        Volt::test('all-transactions-component')
            ->assertSee('Family Utility Bill')
            ->assertDontSee('Gaurav Private Coffee');

        $this->assertTrue($jointTx->canBeManagedBy($latika));
        $this->assertFalse($privateTx->canBeManagedBy($latika));

        // Latika can view, update, and add transactions on the joint account via API, but not Gaurav's private tx
        Sanctum::actingAs($latika, ['*']);
        $this->getJson('/api/v1/transactions/' . $jointTx->id)->assertOk();
        $this->getJson('/api/v1/transactions/' . $privateTx->id)->assertForbidden();

        $this->postJson('/api/v1/transactions', [
            'date' => '2026-08-12',
            'time' => '12:00',
            'type' => 'debit',
            'account_id' => $jointAcc->id,
            'amount' => 1200,
            'description' => 'Latika Joint Grocery',
        ])->assertStatus(201);

        $this->putJson('/api/v1/transactions/' . $jointTx->id, [
            'date' => '2026-08-11',
            'time' => '11:00',
            'type' => 'debit',
            'account_id' => $jointAcc->id,
            'amount' => 2600,
            'description' => 'Family Utility Bill Updated',
        ])->assertOk();

        $this->deleteJson('/api/v1/transactions/' . $jointTx->id)->assertNoContent();
    }

    public function test_insurance_policy_account_uses_policy_metadata_and_net_worth_opt_in()
    {
        app(\App\Services\RolePermissionService::class)->seedFromEnums();

        $gaurav = User::factory()->create(['name' => 'Gaurav Joshi', 'unid' => 'ws-ins']);
        $latika = User::factory()->create(['name' => 'Latika Joshi', 'unid' => 'ws-ins']);

        Account::create([
            'name' => 'HDFC Bank',
            'balance' => 50000,
            'initial_balance' => 50000,
            'user_id' => $gaurav->id,
            'account_type' => 'general',
        ]);

        // Create STAR Health Policy (joint, excluded from net worth by default)
        $this->actingAs($gaurav);
        Volt::test('account-management-component')
            ->call('openCreate', 'insurance')
            ->assertSet('include_in_net_worth', false)
            ->set('name', 'STAR Health Policy')
            ->set('initial_balance', 25000)
            ->call('toggleHolder', $latika->id)
            ->set('meta.provider', 'Star Health Insurance')
            ->set('meta.policy_number', 'STAR-2026-9988')
            ->set('meta.policy_type', 'health')
            ->set('meta.sum_assured', '1000000')
            ->set('meta.premium_amount', '18500')
            ->set('meta.renewal_date', '2027-04-15')
            ->call('save')
            ->assertSet('showModal', false);

        $starPolicy = Account::with('holders')->where('name', 'STAR Health Policy')->firstOrFail();
        $this->assertEquals('insurance', $starPolicy->account_type);
        $this->assertFalse($starPolicy->countsInNetWorth());
        $this->assertTrue($starPolicy->isJoint());
        $this->assertEquals('Star Health Insurance', $starPolicy->meta['provider']);
        $this->assertEquals('STAR-2026-9988', $starPolicy->meta['policy_number']);
        $this->assertNull($starPolicy->ifsc_code);

        // Create LIC Policy opted IN to Net Worth (surrender / fund value = 75000)
        Volt::test('account-management-component')
            ->call('openCreate', 'insurance')
            ->set('name', 'LIC Jeevan Anand')
            ->set('initial_balance', 75000)
            ->set('include_in_net_worth', true)
            ->set('meta.provider', 'LIC of India')
            ->set('meta.policy_type', 'life')
            ->call('save');

        // Dashboard Net Worth = 50000 (HDFC) + 75000 (LIC opted-in) = 125000 (STAR Health 25000 excluded!)
        $dashboard = app(\App\Services\DashboardService::class)->getDashboardData($gaurav->id);
        $this->assertEquals(125000.0, $dashboard['totalAssets']);
        $this->assertEquals(125000.0, $dashboard['netWorth']);

        // Accounts page renders Insurance & Policies section with policy details and Not in Net Worth badge
        $this->actingAs($gaurav)
            ->get('/accounts')
            ->assertOk()
            ->assertSee('Insurance &amp; Policies', false)
            ->assertSee('STAR Health Policy')
            ->assertSee('Star Health Insurance')
            ->assertSee('#STAR-2026-9988')
            ->assertSee('Not in Net Worth')
            ->assertSee('Gaurav &amp; Latika', false);
    }
}
