<?php

namespace Tests\Feature;

use App\Models\Account;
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
}
