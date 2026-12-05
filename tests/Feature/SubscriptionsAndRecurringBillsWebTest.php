<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\PersonalSubscription;
use App\Models\RecurringBill;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

class SubscriptionsAndRecurringBillsWebTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_routes_redirect_to_unified_recurring_page()
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/subscriptions')
            ->assertRedirect('/recurring?filterTab=subscription');

        $this->actingAs($user)
            ->get('/recurring-bills')
            ->assertRedirect('/recurring?filterTab=bill');
    }

    public function test_unified_recurring_page_renders_filters_crud_and_kind_conversion()
    {
        $user = User::factory()->create(['name' => 'Gaurav']);

        PersonalSubscription::create([
            'user_id' => $user->id,
            'name' => 'Netflix',
            'amount' => 649,
            'billing_cycle' => 'monthly',
            'next_renewal_date' => now()->addDays(2)->toDateString(),
            'is_active' => true,
        ]);

        RecurringBill::create([
            'user_id' => $user->id,
            'name' => 'Home Rent',
            'amount' => 25000,
            'type' => 'expense',
            'frequency' => 'monthly',
            'next_due_date' => now()->addDays(15)->toDateString(),
            'is_active' => true,
        ]);

        RecurringBill::create([
            'user_id' => $user->id,
            'name' => 'Monthly Salary',
            'amount' => 100000,
            'type' => 'income',
            'frequency' => 'monthly',
            'next_due_date' => now()->addDays(5)->toDateString(),
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get('/recurring')
            ->assertOk()
            ->assertSee('Recurring')
            ->assertSee('Netflix')
            ->assertSee('Home Rent')
            ->assertSee('Monthly Salary');

        $this->actingAs($user);

        Volt::test('recurring-hub-component')
            ->set('filterTab', 'subscription')
            ->assertSee('Showing 1 of 3 recurring items')
            ->assertSee('Netflix')
            ->assertDontSee('Home Rent')
            ->assertDontSee('Monthly Salary')
            ->set('filterTab', 'bill')
            ->assertSee('Showing 1 of 3 recurring items')
            ->assertSee('Home Rent')
            ->assertDontSee('Monthly Salary')
            ->set('filterTab', 'income')
            ->assertSee('Showing 1 of 3 recurring items')
            ->assertSee('Monthly Salary')
            ->assertDontSee('Home Rent')
            ->call('resetFilters')
            ->call('openCreateModal')
            ->assertSet('showItemModal', true)
            ->set('formName', 'Amazon Prime')
            ->set('formKind', 'subscription')
            ->set('formAmount', 1499)
            ->set('formFrequency', 'yearly')
            ->set('formNextDate', now()->addDays(10)->toDateString())
            ->call('saveItem')
            ->assertSet('showItemModal', false)
            ->assertSee('Amazon Prime');

        $prime = PersonalSubscription::where('name', 'Amazon Prime')->firstOrFail();

        // Toggle active
        Volt::test('recurring-hub-component')
            ->call('toggleActive', 'subscription', $prime->id);
        $this->assertFalse($prime->fresh()->is_active);

        // Edit and convert Subscription -> Bill seamlessly
        Volt::test('recurring-hub-component')
            ->call('editItem', 'subscription', $prime->id)
            ->assertSet('showItemModal', true)
            ->set('formKind', 'bill')
            ->set('formAmount', 1599)
            ->call('saveItem')
            ->assertSet('showItemModal', false);

        $this->assertDatabaseMissing('personal_subscriptions', ['id' => $prime->id]);
        $convertedBill = RecurringBill::where('name', 'Amazon Prime')->firstOrFail();
        $this->assertEquals(1599.00, (float) $convertedBill->amount);
        $this->assertEquals('expense', $convertedBill->type);

        // Delete
        Volt::test('recurring-hub-component')
            ->call('confirmDelete', 'bill', $convertedBill->id)
            ->call('deleteItem');

        $this->assertDatabaseMissing('recurring_bills', ['id' => $convertedBill->id]);
    }

    public function test_can_log_transaction_and_roll_next_date_forward_for_subscription_and_income()
    {
        $user = User::factory()->create(['name' => 'Gaurav']);
        $account = Account::create([
            'name' => 'HDFC Bank',
            'balance' => 10000,
            'user_id' => $user->id,
            'account_type' => 'bank',
        ]);

        $initialDate = Carbon::parse('2026-12-10');

        $sub = PersonalSubscription::create([
            'user_id' => $user->id,
            'name' => 'Netflix',
            'amount' => 649,
            'billing_cycle' => 'monthly',
            'next_renewal_date' => $initialDate->toDateString(),
            'is_active' => true,
        ]);

        $salary = RecurringBill::create([
            'user_id' => $user->id,
            'name' => 'Monthly Salary',
            'amount' => 50000,
            'type' => 'income',
            'frequency' => 'monthly',
            'next_due_date' => $initialDate->toDateString(),
            'is_active' => true,
        ]);

        $this->actingAs($user);

        // 1. Log Netflix subscription payment & roll date
        Volt::test('recurring-hub-component')
            ->call('openLogModal', 'subscription', $sub->id)
            ->assertSet('showLogModal', true)
            ->set('logAccountId', (string) $account->id)
            ->set('logTag', 'Entertainment')
            ->set('logRollDate', true)
            ->call('logTransaction')
            ->assertSet('showLogModal', false);

        $this->assertEquals(9351.00, (float) $account->fresh()->balance);
        $this->assertEquals('2027-01-10', $sub->fresh()->next_renewal_date->format('Y-m-d'));
        $this->assertDatabaseHas('transactions', [
            'description' => 'Netflix',
            'type' => 'debit',
            'amount' => 649,
            'account_id' => $account->id,
            'tag' => 'Entertainment',
        ]);

        // 2. Log Monthly Salary credit & roll date
        Volt::test('recurring-hub-component')
            ->call('openLogModal', 'bill', $salary->id)
            ->assertSet('showLogModal', true)
            ->set('logAccountId', (string) $account->id)
            ->set('logTag', 'Salary')
            ->set('logRollDate', true)
            ->call('logTransaction')
            ->assertSet('showLogModal', false);

        $this->assertEquals(59351.00, (float) $account->fresh()->balance);
        $this->assertEquals('2027-01-10', $salary->fresh()->next_due_date->format('Y-m-d'));
        $this->assertDatabaseHas('transactions', [
            'description' => 'Monthly Salary',
            'type' => 'credit',
            'amount' => 50000,
            'account_id' => $account->id,
            'tag' => 'Salary',
        ]);
    }

    public function test_can_mark_transaction_as_recurring_from_transactions_list()
    {
        $user = User::factory()->create(['name' => 'Gaurav']);
        $account = Account::create([
            'name' => 'HDFC Bank',
            'balance' => 25000,
            'user_id' => $user->id,
            'account_type' => 'bank',
        ]);

        $debitTx = Transaction::create([
            'date' => now()->toDateString(),
            'time' => '10:00:00',
            'description' => 'Spotify Premium',
            'transaction_details' => 'Spotify Premium',
            'account' => 'HDFC Bank',
            'account_id' => $account->id,
            'amount' => 119,
            'type' => 'debit',
            'user_id' => $user->id,
        ]);

        $creditTx = Transaction::create([
            'date' => now()->subMonths(2)->toDateString(),
            'time' => '09:00:00',
            'description' => 'Freelance Retainer',
            'transaction_details' => 'Freelance Retainer',
            'account' => 'HDFC Bank',
            'account_id' => $account->id,
            'amount' => 30000,
            'type' => 'credit',
            'user_id' => $user->id,
        ]);

        $this->actingAs($user);

        // 1. Mark debit transaction as a yearly subscription
        Volt::test('all-transactions-component')
            ->call('openMakeRecurringModal', $debitTx->id)
            ->assertSet('showMakeRecurringModal', true)
            ->assertSet('recurringName', 'Spotify Premium')
            ->assertSet('recurringKind', 'bill')
            ->assertSet('recurringAmount', '119.00')
            ->assertSet('recurringNextDate', now()->addMonthNoOverflow()->toDateString())
            ->set('recurringKind', 'subscription')
            ->set('recurringFrequency', 'yearly')
            ->assertSet('recurringNextDate', now()->addYearNoOverflow()->toDateString())
            ->call('saveMakeRecurring')
            ->assertSet('showMakeRecurringModal', false);

        $this->assertDatabaseHas('personal_subscriptions', [
            'user_id' => $user->id,
            'name' => 'Spotify Premium',
            'amount' => 119,
            'billing_cycle' => 'yearly',
            'next_renewal_date' => now()->addYearNoOverflow()->toDateString(),
            'is_active' => 1,
        ]);

        // 2. Mark older credit transaction as monthly recurring income (next date auto-rolls to upcoming >= today)
        Volt::test('all-transactions-component')
            ->call('openMakeRecurringModal', $creditTx->id)
            ->assertSet('showMakeRecurringModal', true)
            ->assertSet('recurringKind', 'income')
            ->call('saveMakeRecurring')
            ->assertSet('showMakeRecurringModal', false);

        $savedIncome = RecurringBill::where('name', 'Freelance Retainer')->firstOrFail();
        $this->assertEquals('income', $savedIncome->type);
        $this->assertTrue($savedIncome->next_due_date->gte(Carbon::today()));

        // Verify Recurring badge appears on /transactions
        $this->get('/transactions')
            ->assertOk()
            ->assertSee('Spotify Premium')
            ->assertSee('Tracked in Recurring');
    }
}
