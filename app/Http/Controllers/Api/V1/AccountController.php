<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Services\AccountService;
use Illuminate\Http\Request;

class AccountController extends Controller
{
    protected $accountService;

    public function __construct(AccountService $accountService)
    {
        $this->accountService = $accountService;
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $workspaceWide = $request->boolean('workspace_wide');
        $accounts = $this->accountService->getAccounts(null, $workspaceWide);

        if ($workspaceWide) {
            $authId = (int) $request->user()->id;
            $accounts->transform(function ($account) use ($authId) {
                if (!$account->isOwnedBy($authId)) {
                    $account->balance = 0;
                }
                return $account;
            });
        }

        return response()->json($accounts);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'balance' => 'required|numeric',
            'is_savings' => 'boolean',
            'bank_name' => 'nullable|string|max:255',
            'account_holder_name' => 'nullable|string|max:255',
            'account_number' => 'nullable|string|max:255',
            'ifsc_code' => 'nullable|string|max:255',
            'branch_address' => 'nullable|string|max:1000',
            'remarks' => 'nullable|string|max:1000',
            'account_type' => 'nullable|string|in:salary,general,savings,cash,investment,liability,insurance',
            'include_in_net_worth' => 'nullable|boolean',
            'meta' => 'nullable|array',
            'holder_ids' => 'nullable|array',
            'holder_ids.*' => 'integer|exists:users,id',
        ]);

        $validated['user_id'] = $request->user()->id;
        $validated['initial_balance'] = $validated['balance'];

        $account = $this->accountService->createAccount($validated);

        return response()->json($account, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(Account $account)
    {
        // if ($account->user_id !== request()->user()->id) {
        //     abort(403);
        // }

        return response()->json($account);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Account $account)
    {
        // if ($account->user_id !== request()->user()->id) {
        //     abort(403);
        // }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'balance' => 'sometimes|required|numeric',
            'is_savings' => 'boolean',
            'bank_name' => 'nullable|string|max:255',
            'account_holder_name' => 'nullable|string|max:255',
            'account_number' => 'nullable|string|max:255',
            'ifsc_code' => 'nullable|string|max:255',
            'branch_address' => 'nullable|string|max:1000',
            'remarks' => 'nullable|string|max:1000',
            'account_type' => 'nullable|string|in:salary,general,savings,cash,investment,liability,insurance',
            'include_in_net_worth' => 'nullable|boolean',
            'meta' => 'nullable|array',
            'holder_ids' => 'nullable|array',
            'holder_ids.*' => 'integer|exists:users,id',
        ]);

        $account = $this->accountService->updateAccount($account, $validated);

        return response()->json($account);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
        $account = Account::findOrFail($id);

        // if ($account->user_id !== request()->user()->id) {
        //     abort(403);
        // }

        $this->accountService->deleteAccount($account);

        return response()->json([
            'success' => true,
            'message' => 'Account deleted successfully.',
        ]);
    }

    /**
     * Get ledger health & balance as of a date for an account.
     */
    public function ledgerSummary(Request $request, Account $account, \App\Services\TransactionService $transactionService)
    {
        if (!$account->isOwnedBy($request->user()->id) && !$request->user()->is_admin) {
            abort(403, 'Unauthorized.');
        }

        $validated = $request->validate([
            'as_of_date' => 'nullable|date_format:Y-m-d',
        ]);

        return response()->json(
            $transactionService->getAccountLedgerSummary($account->id, $validated['as_of_date'] ?? null)
        );
    }

    /**
     * Recalculate chronological running balances (and optionally sync balance from initial_balance).
     */
    public function recalculate(Request $request, Account $account, \App\Services\TransactionService $transactionService)
    {
        if (!$account->isOwnedBy($request->user()->id) && !$request->user()->is_admin) {
            abort(403, 'Unauthorized.');
        }

        $syncBalance = $request->boolean('sync_balance', false);
        $result = $transactionService->recalculateAccountLedger($account->id, $syncBalance);

        return response()->json([
            'success' => true,
            'account' => $account->fresh(['user', 'holders']),
            'ledger' => $result,
        ]);
    }

    /**
     * Reconcile an account to match its real bank/statement balance.
     */
    public function reconcile(Request $request, Account $account, \App\Services\TransactionService $transactionService)
    {
        if (!$account->isOwnedBy($request->user()->id) && !$request->user()->is_admin) {
            abort(403, 'Unauthorized.');
        }

        $validated = $request->validate([
            'actual_balance' => 'required|numeric',
            'mode' => 'nullable|in:adjustment,opening_balance',
            'date' => 'nullable|date_format:Y-m-d',
            'description' => 'nullable|string|max:255',
            'exclude_from_stats' => 'nullable|boolean',
        ]);

        $result = $transactionService->reconcileAccount($account, (float) $validated['actual_balance'], [
            'mode' => $validated['mode'] ?? 'adjustment',
            'date' => $validated['date'] ?? now()->toDateString(),
            'description' => $validated['description'] ?? 'Balance Reconciliation Adjustment',
            'exclude_from_stats' => $validated['exclude_from_stats'] ?? true,
            'user_id' => $request->user()->id,
        ]);

        return response()->json([
            'success' => true,
            'result' => $result,
        ]);
    }
}
