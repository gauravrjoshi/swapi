<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AccountService;
use App\Services\DashboardService;
use App\Services\TransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Livewire\Volt\Volt;
use Tests\TestCase;

class LedgerReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_backdated_create_edit_and_delete_auto_recalculate_chronological_running_balances()
    {
        $user = User::factory()->create(['name' => 'Gaurav', 'unid' => 'ws-rec-1']);
        $account = app(AccountService::class)->createAccount([
            'name' => 'IDFC Salary',
            'initial_balance' => 50000,
            'user_id' => $user->id,
            'account_type' => 'salary',
        ]);

        $txService = app(TransactionService::class);
        $this->actingAs($user);

        // Log Dec 5 (-1000) and Dec 7 (-2000)
        $txDec5 = $txService->createTransaction([
            'type' => 'debit',
            'account_id' => $account->id,
            'amount' => 1000,
            'date' => '2026-12-05',
            'time' => '10:00:00',
            'description' => 'Electricity',
            'tag' => 'Bills',
        ]);

        $txDec7 = $txService->createTransaction([
            'type' => 'debit',
            'account_id' => $account->id,
            'amount' => 2000,
            'date' => '2026-12-07',
            'time' => '14:00:00',
            'description' => 'Groceries',
            'tag' => 'Grocery',
        ]);

        $this->assertEquals(49000.0, (float) $txDec5->fresh()->running_balance);
        $this->assertEquals(47000.0, (float) $txDec7->fresh()->running_balance);
        $this->assertEquals(47000.0, (float) $account->fresh()->balance);

        // Now insert a missing BACKDATED entry on Dec 6 (-500)
        $txDec6 = $txService->createTransaction([
            'type' => 'debit',
            'account_id' => $account->id,
            'amount' => 500,
            'date' => '2026-12-06',
            'time' => '09:30:00',
            'description' => 'Missed Petrol',
            'tag' => 'Fuel',
        ]);

        $this->assertEquals(49000.0, (float) $txDec5->fresh()->running_balance);
        $this->assertEquals(48500.0, (float) $txDec6->fresh()->running_balance);
        $this->assertEquals(46500.0, (float) $txDec7->fresh()->running_balance);
        $this->assertEquals(46500.0, (float) $account->fresh()->balance);

        // Edit Dec 6 amount from 500 -> 1500
        $txService->updateTransaction($txDec6, [
            'type' => 'debit',
            'account_id' => $account->id,
            'amount' => 1500,
            'date' => '2026-12-06',
            'time' => '09:30:00',
            'description' => 'Missed Petrol Updated',
            'tag' => 'Fuel',
        ]);

        $this->assertEquals(49000.0, (float) $txDec5->fresh()->running_balance);
        $this->assertEquals(47500.0, (float) $txDec6->fresh()->running_balance);
        $this->assertEquals(45500.0, (float) $txDec7->fresh()->running_balance);
        $this->assertEquals(45500.0, (float) $account->fresh()->balance);

        // Delete Dec 6 entry -> Dec 7 returns to 47000
        $txService->deleteTransaction($txDec6->fresh());

        $this->assertEquals(49000.0, (float) $txDec5->fresh()->running_balance);
        $this->assertEquals(47000.0, (float) $txDec7->fresh()->running_balance);
        $this->assertEquals(47000.0, (float) $account->fresh()->balance);
    }

    public function test_recalculate_ledger_handles_self_transfers_and_cross_user_transfers_without_double_counting()
    {
        $gaurav = User::factory()->create(['name' => 'Gaurav', 'unid' => 'ws-rec-2']);
        $latika = User::factory()->create(['name' => 'Latika', 'unid' => 'ws-rec-2']);

        $accountService = app(AccountService::class);
        $txService = app(TransactionService::class);

        $idfc = $accountService->createAccount([
            'name' => 'Gaurav IDFC',
            'initial_balance' => 30000,
            'user_id' => $gaurav->id,
            'account_type' => 'salary',
        ]);
        $savings = $accountService->createAccount([
            'name' => 'Gaurav Savings',
            'initial_balance' => 10000,
            'user_id' => $gaurav->id,
            'account_type' => 'savings',
        ]);
        $latikaSbi = $accountService->createAccount([
            'name' => 'Latika SBI',
            'initial_balance' => 5000,
            'user_id' => $latika->id,
            'account_type' => 'savings',
        ]);

        $this->actingAs($gaurav);

        // Self-transfer on Dec 5: IDFC -> Savings (4000)
        $selfTrf = $txService->createTransaction([
            'type' => 'transfer',
            'from_account_id' => $idfc->id,
            'to_account_id' => $savings->id,
            'amount' => 4000,
            'date' => '2026-12-05',
            'time' => '10:00:00',
            'description' => 'Monthly Save',
        ]);

        // Cross-user transfer on Dec 6: IDFC -> Latika SBI (6000)
        $crossDebit = $txService->createTransaction([
            'type' => 'transfer',
            'from_account_id' => $idfc->id,
            'to_account_id' => $latikaSbi->id,
            'amount' => 6000,
            'date' => '2026-12-06',
            'time' => '11:00:00',
            'description' => 'Family Rent',
        ]);
        $crossCredit = $crossDebit->findTransferSibling();

        // Corrupt stored running balances & balances to simulate historical drift
        DB::table('transactions')->where('id', $selfTrf->id)->update([
            'from_account_running_balance' => 999,
            'to_account_running_balance' => 999,
        ]);
        DB::table('transactions')->where('id', $crossDebit->id)->update(['running_balance' => 111]);
        DB::table('transactions')->where('id', $crossCredit->id)->update(['running_balance' => 222]);
        DB::table('accounts')->where('id', $idfc->id)->update(['balance' => 12345]);

        // Strict rebuild from initial_balance for all 3 accounts
        $resIdfc = $txService->recalculateAccountLedger($idfc->id, true);
        $resSavings = $txService->recalculateAccountLedger($savings->id, true);
        $resLatika = $txService->recalculateAccountLedger($latikaSbi->id, true);

        // IDFC: 30000 - 4000 (Dec 5) - 6000 (Dec 6) = 20000 (sibling credit leg NOT counted on IDFC!)
        $this->assertEquals(20000.0, (float) $idfc->fresh()->balance);
        $this->assertEquals(26000.0, (float) $selfTrf->fresh()->from_account_running_balance);
        $this->assertEquals(20000.0, (float) $crossDebit->fresh()->running_balance);
        $this->assertEquals(2, $resIdfc['rows_updated']);

        // Savings: 10000 + 4000 = 14000
        $this->assertEquals(14000.0, (float) $savings->fresh()->balance);
        $this->assertEquals(14000.0, (float) $selfTrf->fresh()->to_account_running_balance);
        $this->assertEquals(1, $resSavings['rows_updated']);

        // Latika SBI: 5000 + 6000 = 11000 (sender debit leg NOT counted on Latika SBI!)
        $this->assertEquals(11000.0, (float) $latikaSbi->fresh()->balance);
        $this->assertEquals(11000.0, (float) $crossCredit->fresh()->running_balance);
        $this->assertEquals(1, $resLatika['rows_updated']);
    }

    public function test_reconcile_with_adjustment_entry_aligns_statement_date_and_excludes_from_stats_and_budgets()
    {
        app(\App\Services\RolePermissionService::class)->seedFromEnums();

        $user = User::factory()->create(['name' => 'Gaurav', 'unid' => 'ws-rec-3']);
        $account = app(AccountService::class)->createAccount([
            'name' => 'HDFC Bank',
            'initial_balance' => 50000,
            'user_id' => $user->id,
            'account_type' => 'general',
        ]);

        Budget::create([
            'user_id' => $user->id,
            'tag' => 'Balance Adjustment',
            'amount' => 1000,
        ]);

        $txService = app(TransactionService::class);
        $this->actingAs($user);

        // Dec 5 expense (-1000) -> 49000
        $txDec5 = $txService->createTransaction([
            'type' => 'debit',
            'account_id' => $account->id,
            'amount' => 1000,
            'date' => '2026-12-05',
            'time' => '10:00:00',
            'description' => 'Dining',
            'tag' => 'Food & Drinks',
        ]);

        // Dec 7 expense (-2000) -> 47000
        $txDec7 = $txService->createTransaction([
            'type' => 'debit',
            'account_id' => $account->id,
            'amount' => 2000,
            'date' => '2026-12-07',
            'time' => '15:00:00',
            'description' => 'Supermarket',
            'tag' => 'Grocery',
        ]);

        // Real bank statement on Dec 6 shows 47000 (meaning ₹2000 went missing on/before Dec 6)
        $result = $txService->reconcileAccount($account, 47000.00, [
            'mode' => 'adjustment',
            'date' => '2026-12-06',
            'description' => 'Missing Past UPI Entries',
            'exclude_from_stats' => true,
            'user_id' => $user->id,
        ]);

        $this->assertEquals('adjustment', $result['mode']);
        $this->assertEquals(-2000.0, $result['difference']);
        $this->assertEquals(45000.0, $result['new_balance']);
        $this->assertNotNull($account->fresh()->last_reconciled_at);

        $adjTx = $result['transaction'];
        $this->assertNotNull($adjTx);
        $this->assertEquals('debit', $adjTx->type);
        $this->assertEquals(2000.0, (float) $adjTx->amount);
        $this->assertTrue($adjTx->is_reconciliation);
        $this->assertTrue($adjTx->exclude_from_stats);
        $this->assertEquals('Balance Adjustment', $adjTx->tag);

        // Chronological Balance After: Dec 5 = 49000, Dec 6 adj = 47000, Dec 7 = 45000
        $this->assertEquals(49000.0, (float) $txDec5->fresh()->running_balance);
        $this->assertEquals(47000.0, (float) $adjTx->fresh()->running_balance);
        $this->assertEquals(45000.0, (float) $txDec7->fresh()->running_balance);

        // Dashboard & Transaction sums EXCLUDE the ₹2000 adjustment (only ₹1000 + ₹2000 = ₹3000 real expenses!)
        $dashboard = app(DashboardService::class)->getDashboardData($user->id, '2026-12-01', '2026-12-31');
        $this->assertEquals(3000.0, $dashboard['totalDebits']);
        $this->assertEquals(45000.0, $dashboard['netWorth']);
        $chartLabels = collect($dashboard['expenseChart'])->pluck('label')->all();
        $this->assertNotContains('Balance Adjustment', $chartLabels);

        $sums = $txService->getTransactionSums($user->id, ['from_date' => '2026-12-01', 'to_date' => '2026-12-31']);
        $this->assertEquals(3000.0, $sums['debit']);

        // Budgets API also excludes the adjustment
        Sanctum::actingAs($user, ['*']);
        $budgetResp = $this->getJson('/api/v1/budgets')->assertOk();
        $this->assertEquals(0.0, (float) $budgetResp->json('0.spent'));
    }

    public function test_reconcile_opening_balance_mode_liability_sign_livewire_and_api_endpoints()
    {
        $user = User::factory()->create(['name' => 'Gaurav', 'unid' => 'ws-rec-4']);
        $otherUser = User::factory()->create(['name' => 'Other', 'unid' => 'ws-rec-4']);

        $accountService = app(AccountService::class);
        $txService = app(TransactionService::class);

        $bank = $accountService->createAccount([
            'name' => 'SBI Bank',
            'initial_balance' => 10000,
            'user_id' => $user->id,
            'account_type' => 'general',
        ]);

        $card = $accountService->createAccount([
            'name' => 'HDFC Credit Card',
            'initial_balance' => 5000,
            'user_id' => $user->id,
            'account_type' => 'liability',
        ]);

        $this->actingAs($user);

        $tx = $txService->createTransaction([
            'type' => 'debit',
            'account_id' => $bank->id,
            'amount' => 1500,
            'date' => '2026-12-05',
            'time' => '10:00:00',
            'description' => 'Bill',
        ]);
        // Current bank balance = 8500

        // 1. Livewire Reconcile Modal (opening_balance mode): align bank to 12500 without creating a transaction
        Volt::test('account-management-component')
            ->call('openReconcile', $bank->id)
            ->assertSet('reconcilingAccountId', $bank->id)
            ->set('reconcileActualBalance', '12500')
            ->set('reconcileMode', 'opening_balance')
            ->call('submitReconcile')
            ->assertSet('reconcilingAccountId', null);

        $bank->refresh();
        $this->assertEquals(14000.0, (float) $bank->initial_balance);
        $this->assertEquals(12500.0, (float) $bank->balance);
        $this->assertEquals(12500.0, (float) $tx->fresh()->running_balance);
        $this->assertEquals(1, Transaction::where('account_id', $bank->id)->count());
        $this->assertNotNull($bank->last_reconciled_at);

        // 2. Liability account reconcile via API: actual owed = 7500 (up from 5000 -> posts DEBIT of 2500)
        Sanctum::actingAs($user, ['*']);
        $this->getJson("/api/v1/accounts/{$card->id}/ledger-summary")
            ->assertOk()
            ->assertJsonFragment(['stored_balance' => 5000, 'is_liability' => true]);

        $this->postJson("/api/v1/accounts/{$card->id}/reconcile", [
            'actual_balance' => 7500,
            'mode' => 'adjustment',
            'date' => '2026-12-08',
            'exclude_from_stats' => true,
        ])->assertOk()
            ->assertJsonPath('result.new_balance', 7500)
            ->assertJsonPath('result.transaction.type', 'debit');

        $this->assertEquals(7500.0, (float) $card->fresh()->balance);

        // 3. Recalculate endpoint works for owner and returns 403 for non-owner
        $this->postJson("/api/v1/accounts/{$bank->id}/recalculate", ['sync_balance' => true])
            ->assertOk()
            ->assertJsonPath('ledger.computed_balance', 12500);

        Sanctum::actingAs($otherUser, ['*']);
        $this->postJson("/api/v1/accounts/{$bank->id}/recalculate")->assertForbidden();
        $this->postJson("/api/v1/accounts/{$bank->id}/reconcile", ['actual_balance' => 999])->assertForbidden();
    }
}
