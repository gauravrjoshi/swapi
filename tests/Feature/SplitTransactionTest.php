<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Tag;
use App\Models\Transaction;
use App\Models\User;
use App\Services\DashboardService;
use App\Services\RolePermissionService;
use App\Services\TagService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Volt\Volt;
use Tests\TestCase;

class SplitTransactionTest extends TestCase
{
    use RefreshDatabase;

    public function test_split_expense_and_income_transactions_work_across_form_list_dashboard_budgets_and_tags()
    {
        app(RolePermissionService::class)->seedFromEnums();

        $user = User::factory()->create(['name' => 'Gaurav', 'unid' => 'ws-split']);
        $account = Account::create([
            'name' => 'IDFC Salary',
            'balance' => 10000,
            'initial_balance' => 10000,
            'user_id' => $user->id,
            'account_type' => 'salary',
        ]);

        $homeTag = Tag::create(['user_id' => $user->id, 'name' => 'Home Essentials', 'color' => '#3b82f6']);
        $rentShareTag = Tag::create(['user_id' => $user->id, 'name' => 'Rent Share', 'color' => '#10b981']);
        $billsTag = Tag::create(['user_id' => $user->id, 'name' => 'Bills', 'color' => '#f59e0b']);

        $this->actingAs($user);

        // 1. Create a ₹2,190 split Expense via Livewire form (Grocery 1500 + Home Essentials 490 + Food & Drinks 200)
        $form = Volt::test('transaction-form-component')
            ->set('entries.0.type', 'debit')
            ->set('entries.0.amount', 2190)
            ->set('entries.0.date', now()->toDateString())
            ->set('entries.0.account_id', $account->id)
            ->set('entries.0.description', 'DMart Monthly Run')
            ->call('enableSplit', 0)
            ->set('entries.0.splits.0.tag', 'Grocery')
            ->set('entries.0.splits.0.amount', 1500)
            ->set('entries.0.splits.0.note', 'Atta & Rice')
            ->set('entries.0.splits.1.tag', 'Home Essentials')
            ->set('entries.0.splits.1.amount', 490)
            ->set('entries.0.splits.1.note', 'Detergent');

        // Mismatched total (1990 != 2190) is blocked by validation
        $form->call('save')->assertHasErrors(['entries.0.splits']);

        // Adding 3rd split auto-fills remaining 200.00!
        $form->call('addSplitRow', 0)
            ->assertSet('entries.0.splits.2.amount', '200.00')
            ->set('entries.0.splits.2.tag', 'Food & Drinks')
            ->set('entries.0.splits.2.note', 'Snacks')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect('/transactions');

        // Still ONE single parent transaction of ₹2,190 and 3 child splits; account balance = 10000 - 2190 = 7810
        $this->assertEquals(1, Transaction::count());
        $expenseTx = Transaction::with('splits')->firstOrFail();
        $this->assertEquals(2190.0, (float) $expenseTx->amount);
        $this->assertNull($expenseTx->tag);
        $this->assertCount(3, $expenseTx->splits);
        $this->assertEquals(7810.0, (float) $account->fresh()->balance);

        // 2. Create a ₹5,000 split Income (Rent Share 3500 + Bills 1500)
        Volt::test('transaction-form-component')
            ->set('entries.0.type', 'credit')
            ->set('entries.0.amount', 5000)
            ->set('entries.0.date', now()->toDateString())
            ->set('entries.0.account_id', $account->id)
            ->set('entries.0.description', 'Family Settlement')
            ->call('enableSplit', 0)
            ->set('entries.0.splits.0.tag', 'Rent Share')
            ->set('entries.0.splits.0.amount', 3500)
            ->call('fillRemainingSplit', 0, 1)
            ->assertSet('entries.0.splits.1.amount', '1500.00')
            ->set('entries.0.splits.1.tag', 'Bills')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertEquals(2, Transaction::count());
        $this->assertEquals(12810.0, (float) $account->fresh()->balance);

        // 3. Verify /transactions displays Split (3) and Category filter finds split transactions
        Volt::test('all-transactions-component')
            ->assertSee('DMart Monthly Run')
            ->assertSee('Split (3)')
            ->assertSee('Split (2)')
            ->call('toggleTagFilter', 'Home Essentials')
            ->assertSee('DMart Monthly Run')
            ->assertDontSee('Family Settlement');

        // 4. Verify Dashboard Expense Chart attributes ONLY debit splits accurately (no double-counting, no income splits)
        $dashboard = app(DashboardService::class)->getDashboardData($user->id, now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString());
        $chartByLabel = collect($dashboard['expenseChart'])->keyBy('label');

        $this->assertEquals(1500.0, (float) $chartByLabel['Grocery']['amount']);
        $this->assertEquals(490.0, (float) $chartByLabel['Home Essentials']['amount']);
        $this->assertEquals(200.0, (float) $chartByLabel['Food & Drinks']['amount']);
        $this->assertFalse($chartByLabel->has('Rent Share'));
        $this->assertFalse($chartByLabel->has('Bills'));

        // 5. Verify Monthly Budgets count ONLY the matching split slice (Grocery = 1500, NOT 2190)
        Budget::create([
            'user_id' => $user->id,
            'tag' => 'Grocery',
            'tag_id' => -3,
            'amount' => 3000,
        ]);

        $dashboardWithBudget = app(DashboardService::class)->getDashboardData($user->id);
        $this->assertEquals(1500.0, (float) $dashboardWithBudget['budgets'][0]['spent']);

        Sanctum::actingAs($user, ['*']);
        $this->getJson('/api/v1/budgets')
            ->assertOk()
            ->assertJsonFragment(['tag' => 'Grocery', 'spent' => 1500]);

        Volt::test('budget-management-component')
            ->assertSee('Grocery')
            ->assertSee('1,500.00');

        // 6. Verify TagService usage count, rename sync, and delete/reassign on splits
        $tagService = app(TagService::class);
        $usage = $tagService->getTagUsage($homeTag->id, $user->id);
        $this->assertEquals(1, $usage['transactions']);

        $tagService->updateTag($homeTag->id, $user->id, ['name' => 'Household']);
        $this->assertDatabaseHas('transaction_splits', [
            'transaction_id' => $expenseTx->id,
            'tag' => 'Household',
            'tag_id' => $homeTag->id,
        ]);

        $tagService->deleteTag($homeTag->id, $user->id, 'Grocery');
        $this->assertDatabaseHas('transaction_splits', [
            'transaction_id' => $expenseTx->id,
            'tag' => 'Grocery',
            'amount' => 490.00,
        ]);

        // 7. Edit split transaction in Livewire modal and switch back to Single Category
        $this->actingAs($user);
        Volt::test('transaction-form-component', ['isModal' => true])
            ->call('loadTransaction', $expenseTx->id)
            ->assertSet('entries.0.is_split', true)
            ->assertCount('entries.0.splits', 3)
            ->call('disableSplit', 0)
            ->set('entries.0.tag', 'Grocery')
            ->call('save')
            ->assertHasNoErrors();

        $expenseTx->refresh()->load('splits');
        $this->assertCount(0, $expenseTx->splits);
        $this->assertEquals('Grocery', $expenseTx->tag);
        $this->assertEquals(12810.0, (float) $account->fresh()->balance);
    }

    public function test_api_supports_creating_and_validating_split_transactions()
    {
        $user = User::factory()->create(['name' => 'Gaurav', 'unid' => 'ws-api-split']);
        $account = Account::create([
            'name' => 'HDFC',
            'balance' => 5000,
            'initial_balance' => 5000,
            'user_id' => $user->id,
            'account_type' => 'general',
        ]);

        Sanctum::actingAs($user, ['*']);

        // Rejects mismatched split sum
        $this->postJson('/api/v1/transactions', [
            'date' => '2026-12-08',
            'time' => '15:00',
            'type' => 'debit',
            'account_id' => $account->id,
            'amount' => 1000,
            'description' => 'Bad Split',
            'splits' => [
                ['tag' => 'Grocery', 'amount' => 600],
                ['tag' => 'Shopping', 'amount' => 200],
            ],
        ])->assertStatus(422);

        // Accepts balanced splits and returns them on show
        $response = $this->postJson('/api/v1/transactions', [
            'date' => '2026-12-08',
            'time' => '15:00',
            'type' => 'debit',
            'account_id' => $account->id,
            'amount' => 1000,
            'description' => 'Amazon Order',
            'splits' => [
                ['tag' => 'Grocery', 'amount' => 650, 'note' => 'Pantry'],
                ['tag' => 'Shopping', 'amount' => 350, 'note' => 'Cable'],
            ],
        ])->assertStatus(201);

        $txId = $response->json('id');
        $this->getJson('/api/v1/transactions/' . $txId)
            ->assertOk()
            ->assertJsonCount(2, 'splits')
            ->assertJsonFragment(['tag' => 'Grocery', 'amount' => '650.00', 'note' => 'Pantry']);
    }
}
