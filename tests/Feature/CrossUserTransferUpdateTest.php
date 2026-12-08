<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Tag;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AccountService;
use App\Services\TransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Volt\Volt;
use Tests\TestCase;

class CrossUserTransferUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_credited_transfer_leg_is_read_only_and_editing_debit_leg_syncs_both_transactions()
    {
        $gaurav = User::factory()->create(['name' => 'Gaurav', 'unid' => 'ws-trf']);
        $latika = User::factory()->create(['name' => 'Latika', 'unid' => 'ws-trf']);

        $idfc = Account::create([
            'name' => 'IDFC (Salary Account)',
            'balance' => 50000,
            'initial_balance' => 50000,
            'user_id' => $gaurav->id,
            'account_type' => 'salary',
        ]);

        // SBI belongs solely to Latika (separate owner -> 2-leg cross-user transfer)
        $ps = app(AccountService::class)->createAccount([
            'name' => 'Latika SBI',
            'initial_balance' => 1000,
            'user_id' => $latika->id,
            'account_type' => 'savings',
        ]);

        // 1. Gaurav creates a transfer of 11050 from IDFC -> Latika SBI (disjoint owners)
        $this->actingAs($gaurav);
        $debitTx = app(TransactionService::class)->createTransaction([
            'type' => 'transfer',
            'from_account_id' => $idfc->id,
            'to_account_id' => $ps->id,
            'amount' => 11050,
            'date' => '2026-12-05',
            'time' => '08:35:00',
            'description' => 'For Rent',
        ]);

        $creditTx = $debitTx->findTransferSibling();
        $this->assertNotNull($creditTx);
        $this->assertEquals('debit', $debitTx->type);
        $this->assertEquals($gaurav->id, $debitTx->user_id);
        $this->assertEquals('credit', $creditTx->type);
        $this->assertEquals($latika->id, $creditTx->user_id);
        $this->assertEquals(38950.0, (float) $idfc->fresh()->balance);
        $this->assertEquals(12050.0, (float) $ps->fresh()->balance);

        // 2. Credited (received) leg is strictly read-only for both recipient and sender
        $this->assertTrue($creditTx->isReceivedTransferLeg());
        $this->assertFalse($creditTx->canBeManagedBy($latika));
        $this->assertFalse($creditTx->canBeManagedBy($gaurav));
        $this->assertTrue($debitTx->canBeManagedBy($gaurav));
        $this->assertFalse($debitTx->canBeManagedBy($latika));

        // Livewire modal & web edit route block editing the credited leg
        $this->actingAs($latika);
        Volt::test('transaction-form-component', ['isModal' => true])
            ->call('loadTransaction', $creditTx->id)
            ->assertHasErrors(['general']);

        $this->actingAs($latika)
            ->get('/transactions/' . $creditTx->id . '/edit')
            ->assertForbidden();

        // API allows viewing the credited leg, but blocks updating or deleting it
        Sanctum::actingAs($latika, ['*']);
        $this->getJson('/api/v1/transactions/' . $creditTx->id)->assertOk();
        $this->putJson('/api/v1/transactions/' . $creditTx->id, [
            'date' => '2026-12-05',
            'time' => '08:35',
            'type' => 'credit',
            'account_id' => $ps->id,
            'amount' => 10500,
            'description' => 'Tampered',
        ])->assertForbidden();
        $this->deleteJson('/api/v1/transactions/' . $creditTx->id)->assertForbidden();

        // 3. Sender (Gaurav) edits the DEBIT leg via Livewire form -> opens in Transfer mode & syncs BOTH legs!
        $this->actingAs($gaurav);
        Volt::test('transaction-form-component', ['isModal' => true])
            ->call('loadTransaction', $debitTx->id)
            ->assertSet('entries.0.type', 'transfer')
            ->assertSet('entries.0.from_account_id', $idfc->id)
            ->assertSet('entries.0.to_account_id', $ps->id)
            ->set('entries.0.amount', 12000)
            ->set('entries.0.description', 'For Rent Updated')
            ->set('entries.0.tag', 'Transfer')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertEquals(2, Transaction::where('ref_no', $debitTx->ref_no)->count());

        $debitTx->refresh();
        $creditTx->refresh();

        $this->assertEquals('debit', $debitTx->type);
        $this->assertEquals($gaurav->id, $debitTx->user_id);
        $this->assertEquals(12000.0, (float) $debitTx->amount);
        $this->assertEquals('For Rent Updated', $debitTx->description);
        $this->assertEquals('Transfer', $debitTx->tag);

        $this->assertEquals('credit', $creditTx->type);
        $this->assertEquals($latika->id, $creditTx->user_id);
        $this->assertEquals(12000.0, (float) $creditTx->amount);
        $this->assertEquals('For Rent Updated', $creditTx->description);
        $this->assertEquals('Transfer', $creditTx->tag);

        // Balances reflect 50000 - 12000 = 38000 and 1000 + 12000 = 13000
        $this->assertEquals(38000.0, (float) $idfc->fresh()->balance);
        $this->assertEquals(13000.0, (float) $ps->fresh()->balance);

        // 4. Sender edits debit leg via API -> syncs both legs cleanly
        Sanctum::actingAs($gaurav, ['*']);
        $this->putJson('/api/v1/transactions/' . $debitTx->id, [
            'date' => '2026-12-05',
            'time' => '08:35',
            'type' => 'debit',
            'account_id' => $idfc->id,
            'amount' => 10500,
            'description' => 'Rent Adjusted via API',
            'tag' => 'Transfer',
        ])->assertOk();

        $this->assertEquals(2, Transaction::where('ref_no', $debitTx->ref_no)->count());
        $this->assertEquals(10500.0, (float) $debitTx->fresh()->amount);
        $this->assertEquals(10500.0, (float) $creditTx->fresh()->amount);
        $this->assertEquals(39500.0, (float) $idfc->fresh()->balance);
        $this->assertEquals(11500.0, (float) $ps->fresh()->balance);

        // 5. Sender deletes debit leg via API -> removes BOTH legs and restores original balances
        $this->deleteJson('/api/v1/transactions/' . $debitTx->id)->assertNoContent();
        $this->assertEquals(0, Transaction::where('ref_no', $debitTx->ref_no)->count());
        $this->assertEquals(50000.0, (float) $idfc->fresh()->balance);
        $this->assertEquals(1000.0, (float) $ps->fresh()->balance);
    }

    public function test_creating_cross_user_transfer_preserves_category_on_both_sent_and_received_transactions()
    {
        $gaurav = User::factory()->create(['name' => 'Gaurav', 'unid' => 'ws-tag-trf']);
        $latika = User::factory()->create(['name' => 'Latika', 'unid' => 'ws-tag-trf']);

        $transferTag = Tag::create([
            'user_id' => $gaurav->id,
            'name' => 'Transfer',
            'color' => '#6366f1',
        ]);

        $idfc = Account::create([
            'name' => 'IDFC',
            'balance' => 20000,
            'initial_balance' => 20000,
            'user_id' => $gaurav->id,
            'account_type' => 'salary',
        ]);

        $ps = Account::create([
            'name' => 'P&S',
            'balance' => 5000,
            'initial_balance' => 5000,
            'user_id' => $latika->id,
            'account_type' => 'savings',
        ]);

        // 1. Created with tag name (Web flow)
        $this->actingAs($gaurav);
        $debitByTag = app(TransactionService::class)->createTransaction([
            'type' => 'transfer',
            'from_account_id' => $idfc->id,
            'to_account_id' => $ps->id,
            'amount' => 3000,
            'date' => '2026-12-08',
            'time' => '10:00:00',
            'description' => 'Monthly Rent Transfer',
            'tag' => 'Transfer',
        ]);
        $creditByTag = $debitByTag->findTransferSibling();

        $this->assertNotNull($creditByTag);
        $this->assertEquals('Transfer', $debitByTag->tag);
        $this->assertEquals($transferTag->id, $debitByTag->tag_id);
        $this->assertEquals('Transfer', $creditByTag->tag);
        $this->assertEquals($transferTag->id, $creditByTag->tag_id);

        // 2. Created with tag_id only (Mobile API flow)
        $debitById = app(TransactionService::class)->createTransaction([
            'type' => 'transfer',
            'from_account_id' => $idfc->id,
            'to_account_id' => $ps->id,
            'amount' => 1500,
            'date' => '2026-12-08',
            'time' => '10:30:00',
            'description' => 'Utility Share',
            'tag_id' => $transferTag->id,
        ]);
        $creditById = $debitById->findTransferSibling();

        $this->assertNotNull($creditById);
        $this->assertEquals('Transfer', $debitById->tag);
        $this->assertEquals($transferTag->id, $debitById->tag_id);
        $this->assertEquals('Transfer', $creditById->tag);
        $this->assertEquals($transferTag->id, $creditById->tag_id);

        // 3. Family transfer shows Source -> Destination and counterparty holder on /transactions, and appears under Transfer type filter
        $this->actingAs($gaurav);
        Volt::test('all-transactions-component')
            ->set('typeFilter', 'transfer')
            ->assertSee('Monthly Rent Transfer')
            ->assertSee('IDFC &rarr; P&amp;S', false)
            ->assertSee('To Latika');

        $this->actingAs($latika);
        Volt::test('all-transactions-component')
            ->set('typeFilter', 'transfer')
            ->assertSee('Monthly Rent Transfer')
            ->assertSee('IDFC &rarr; P&amp;S', false)
            ->assertSee('From Gaurav');
    }

    public function test_transaction_form_auto_selects_transfer_type_for_transfer_category_and_redirects_to_transactions()
    {
        $gaurav = User::factory()->create(['name' => 'Gaurav', 'unid' => 'ws-ux']);
        $idfc = Account::create([
            'name' => 'IDFC',
            'balance' => 10000,
            'initial_balance' => 10000,
            'user_id' => $gaurav->id,
            'account_type' => 'salary',
        ]);
        $hdfc = Account::create([
            'name' => 'HDFC',
            'balance' => 5000,
            'initial_balance' => 5000,
            'user_id' => $gaurav->id,
            'account_type' => 'general',
        ]);

        $this->actingAs($gaurav);

        $component = Volt::test('transaction-form-component')
            ->assertSet('entries.0.type', '')
            ->assertSee('How would you like to log this transaction?')
            ->assertDontSee('Add Another Entry')
            ->call('addEntry')
            ->assertCount('entries', 1);

        $this->assertNotEmpty($component->get('entries.0.date'));
        $this->assertNotEmpty($component->get('entries.0.time'));

        $component
            ->set('entries.0.amount', 1000)
            ->call('save')
            ->assertHasErrors(['entries.0.type'])
            ->set('entries.0.account_id', $idfc->id)
            ->call('selectTag', 'Transfer', 0)
            ->assertSet('entries.0.type', 'transfer')
            ->assertSet('entries.0.from_account_id', $idfc->id)
            ->set('entries.0.to_account_id', $hdfc->id)
            ->set('entries.0.amount', 1000)
            ->set('entries.0.date', '2026-12-08')
            ->set('entries.0.description', 'Self Transfer')
            ->call('save')
            ->assertRedirect('/transactions');

        // Filtering by a specific date via 1-click setSingleDate & day stepper shows "Log for <date>" button
        Volt::test('all-transactions-component')
            ->call('setSingleDate', '2026-12-30')
            ->assertSet('fromDate', '2026-12-30')
            ->assertSet('toDate', '2026-12-30')
            ->set('accountFilter', (string) $idfc->id)
            ->assertSee('Log for 30 Dec, 2026')
            ->assertSee('Log Transaction for 30 Dec, 2026')
            ->call('stepDate', -1)
            ->assertSet('fromDate', '2026-12-29')
            ->assertSet('toDate', '2026-12-29')
            ->assertSee('Log for 29 Dec, 2026')
            ->call('applyDatePreset', 'today')
            ->assertSet('fromDate', now()->toDateString())
            ->assertSet('toDate', now()->toDateString())
            ->call('clearDates')
            ->assertSet('fromDate', '')
            ->assertSet('toDate', '');

        Volt::test('transaction-form-component', ['isModal' => true])
            ->assertSee('Search account by name, bank, holder...')
            ->assertSee('Search source account...')
            ->assertSee('Search destination account...')
            ->call('resetForm', '2026-12-30', $idfc->id)
            ->assertSet('entries.0.date', '2026-12-30')
            ->assertSet('entries.0.account_id', $idfc->id)
            ->set('entries.0.type', 'debit')
            ->call('addEntry')
            ->assertSet('entries.1.date', '2026-12-30')
            ->assertSet('entries.1.account_id', $idfc->id);
    }

    public function test_transfer_to_own_joint_account_creates_single_transfer_row_visible_to_all_holders()
    {
        $gaurav = User::factory()->create(['name' => 'Gaurav', 'unid' => 'ws-joint-trf']);
        $latika = User::factory()->create(['name' => 'Latika', 'unid' => 'ws-joint-trf']);

        $idfc = Account::create([
            'name' => 'IDFC (Salary Account)',
            'balance' => 50000,
            'initial_balance' => 50000,
            'user_id' => $gaurav->id,
            'account_type' => 'salary',
        ]);

        // P&S primary owner is Latika, but Gaurav is a Joint co-holder
        $psJoint = app(AccountService::class)->createAccount([
            'name' => 'P&S',
            'initial_balance' => 1000,
            'user_id' => $latika->id,
            'account_type' => 'savings',
            'holder_ids' => [$latika->id, $gaurav->id],
        ]);

        // Gaurav transfers from IDFC -> Joint P&S: must create ONE single 'transfer' row (not debit+credit split)
        $this->actingAs($gaurav);
        $tx = app(TransactionService::class)->createTransaction([
            'type' => 'transfer',
            'from_account_id' => $idfc->id,
            'to_account_id' => $psJoint->id,
            'amount' => 11050,
            'date' => '2026-12-05',
            'time' => '08:35:00',
            'description' => 'For Rent',
            'tag' => 'Transfer',
        ]);

        $this->assertEquals('transfer', $tx->type);
        $this->assertEquals(1, Transaction::count());
        $this->assertEquals(38950.0, (float) $idfc->fresh()->balance);
        $this->assertEquals(12050.0, (float) $psJoint->fresh()->balance);
        $this->assertEquals(38950.0, (float) $tx->from_account_running_balance);
        $this->assertEquals(12050.0, (float) $tx->to_account_running_balance);

        // Both Gaurav and Latika can see and manage this single Transfer row
        $this->assertTrue($tx->canBeManagedBy($gaurav));
        $this->assertTrue($tx->canBeManagedBy($latika));

        $this->actingAs($latika);
        Volt::test('all-transactions-component')
            ->assertSee('For Rent')
            ->assertSee('IDFC (Salary Account) &rarr; P&amp;S', false);
    }

    public function test_multi_select_filters_work_for_types_accounts_categories_and_account_types()
    {
        $user = User::factory()->create(['name' => 'Gaurav', 'unid' => 'ws-multi']);

        $idfc = Account::create(['name' => 'IDFC Salary', 'balance' => 50000, 'user_id' => $user->id, 'account_type' => 'salary']);
        $hdfc = Account::create(['name' => 'HDFC General', 'balance' => 20000, 'user_id' => $user->id, 'account_type' => 'general']);
        $sbi = Account::create(['name' => 'SBI Savings', 'balance' => 80000, 'user_id' => $user->id, 'account_type' => 'savings']);

        Transaction::create([
            'user_id' => $user->id, 'account_id' => $idfc->id, 'account' => $idfc->name,
            'type' => 'credit', 'amount' => 50000, 'date' => '2026-12-01', 'time' => '09:00:00',
            'description' => 'Monthly Salary', 'transaction_details' => 'Monthly Salary', 'tag' => 'Salary',
        ]);
        Transaction::create([
            'user_id' => $user->id, 'account_id' => $hdfc->id, 'account' => $hdfc->name,
            'type' => 'debit', 'amount' => 1200, 'date' => '2026-12-02', 'time' => '10:00:00',
            'description' => 'Grocery Run', 'transaction_details' => 'Grocery Run', 'tag' => 'Grocery',
        ]);
        Transaction::create([
            'user_id' => $user->id, 'account_id' => $sbi->id, 'account' => $sbi->name,
            'type' => 'debit', 'amount' => 500, 'date' => '2026-12-03', 'time' => '11:00:00',
            'description' => 'Cafe Coffee', 'transaction_details' => 'Cafe Coffee', 'tag' => 'Food & Drinks',
        ]);
        Transaction::create([
            'user_id' => $user->id, 'account_id' => $idfc->id, 'from_account_id' => $idfc->id, 'to_account_id' => $sbi->id,
            'account' => $idfc->name, 'type' => 'transfer', 'amount' => 10000, 'date' => '2026-12-04', 'time' => '12:00:00',
            'description' => 'Move to Savings', 'transaction_details' => 'Move to Savings', 'tag' => 'Transfer',
        ]);

        $this->actingAs($user);

        // Multi-select Transaction Types (credit + transfer -> excludes plain debits)
        Volt::test('all-transactions-component')
            ->call('toggleTypeFilter', 'credit')
            ->call('toggleTypeFilter', 'transfer')
            ->assertSee('2 Types')
            ->assertSee('Monthly Salary')
            ->assertSee('Move to Savings')
            ->assertDontSee('Grocery Run')
            ->assertDontSee('Cafe Coffee');

        // Multi-select Accounts (HDFC + SBI -> excludes IDFC-only credit)
        Volt::test('all-transactions-component')
            ->call('toggleAccountFilter', (string) $hdfc->id)
            ->call('toggleAccountFilter', (string) $sbi->id)
            ->assertSee('2 Accounts')
            ->assertSee('Grocery Run')
            ->assertSee('Cafe Coffee')
            ->assertSee('Move to Savings')
            ->assertDontSee('Monthly Salary');

        // Multi-select Categories (Grocery + Transfer)
        Volt::test('all-transactions-component')
            ->call('toggleTagFilter', 'Grocery')
            ->call('toggleTagFilter', 'Transfer')
            ->assertSee('2 Categories')
            ->assertSee('Grocery Run')
            ->assertSee('Move to Savings')
            ->assertDontSee('Monthly Salary')
            ->assertDontSee('Cafe Coffee');

        // Multi-select Account Types on /accounts (salary + savings -> excludes general)
        Volt::test('account-management-component')
            ->call('toggleTypeFilter', 'salary')
            ->call('toggleTypeFilter', 'savings')
            ->assertSee('IDFC Salary')
            ->assertSee('SBI Savings')
            ->assertDontSee('HDFC General')
            ->assertSee('Showing 2 of 3 accounts');
    }
}
