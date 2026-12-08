<?php

use Livewire\Volt\Component;
use Livewire\Attributes\Url;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AccountService;
use App\Services\TransactionService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

new class extends Component
{
    // Filter & View state
    public string $search = '';
    #[Url]
    public string $typeFilter = 'all'; // all | salary | general | savings | cash | investment | liability | insurance
    public string $sortBy = 'name_asc'; // name_asc | balance_desc | balance_asc
    public bool $grouped = true;
    #[Url]
    public string $viewMode = 'grid'; // grid | table

    // Modal state
    public bool $showModal = false;
    public bool $isEdit = false;

    // Form fields
    public $formAccountId = null;
    public $name;
    public $initial_balance = 0;
    public $balance = 0;
    public $account_type = 'savings';
    public bool $include_in_net_worth = true;
    public array $holder_ids = [];
    public $bank_name;
    public $account_holder_name;
    public $account_number;
    public $ifsc_code;
    public $branch_address;
    public $remarks;

    // Dynamic type-specific metadata
    public array $meta = [
        'provider' => '',
        'policy_number' => '',
        'policy_type' => 'health',
        'sum_assured' => '',
        'premium_amount' => '',
        'premium_frequency' => 'yearly',
        'renewal_date' => '',
        'maturity_date' => '',
        'nominee' => '',
        'agent_contact' => '',
        'folio_number' => '',
        'lender' => '',
        'loan_or_card_number' => '',
        'interest_rate' => '',
        'due_day' => '',
        'location' => '',
    ];

    // Other modals
    public $sharingAccountId = null;
    public $confirmingDeletionId = null;

    // Reconcile & Ledger Sync modal
    #[Url]
    public $reconcile = null;
    public $reconcilingAccountId = null;
    public $reconcileActualBalance = '';
    public string $reconcileDate = '';
    public string $reconcileMode = 'adjustment'; // adjustment | opening_balance
    public string $reconcileDescription = 'Balance Reconciliation Adjustment';
    public bool $reconcileExcludeFromStats = true;

    public function mount(): void
    {
        if (!empty($this->reconcile) && is_numeric($this->reconcile)) {
            $account = Account::with(['user', 'holders'])->find((int) $this->reconcile);
            if ($account && ($account->isOwnedBy(Auth::id()) || Auth::user()?->is_admin)) {
                $this->openReconcile($account->id);
            }
        }
    }

    protected function defaultMeta(): array
    {
        return [
            'provider' => '',
            'policy_number' => '',
            'policy_type' => 'health',
            'sum_assured' => '',
            'premium_amount' => '',
            'premium_frequency' => 'yearly',
            'renewal_date' => '',
            'maturity_date' => '',
            'nominee' => '',
            'agent_contact' => '',
            'folio_number' => '',
            'lender' => '',
            'loan_or_card_number' => '',
            'interest_rate' => '',
            'due_day' => '',
            'location' => '',
        ];
    }

    public function updatedAccountType($value): void
    {
        if (!$this->isEdit) {
            $this->include_in_net_worth = ($value !== 'insurance');
        } elseif ($value === 'insurance' && $this->formAccountId) {
            $existing = Account::find($this->formAccountId);
            if ($existing && $existing->account_type !== 'insurance') {
                $this->include_in_net_worth = false;
            }
        }
    }

    public function toggleHolder(int $userId): void
    {
        $ids = array_map('intval', $this->holder_ids);
        if (in_array($userId, $ids, true)) {
            if (count($ids) <= 1) {
                return; // Keep at least one holder
            }
            $ids = array_values(array_diff($ids, [$userId]));
        } else {
            $ids[] = $userId;
        }
        $this->holder_ids = $ids;
    }

    public function openCreate($defaultType = null)
    {
        $this->resetValidation();
        $this->reset(['formAccountId', 'name', 'initial_balance', 'balance', 'account_type', 'bank_name', 'account_holder_name', 'account_number', 'ifsc_code', 'branch_address', 'remarks']);
        $this->account_type = in_array($defaultType, Account::TYPES, true)
            ? $defaultType
            : (in_array($this->typeFilter, Account::TYPES, true) ? $this->typeFilter : 'general');
        $this->include_in_net_worth = ($this->account_type !== 'insurance');
        $this->holder_ids = [(int) Auth::id()];
        $this->meta = $this->defaultMeta();
        $this->isEdit = false;
        $this->showModal = true;
    }

    public function openEdit($id)
    {
        $account = Account::with(['user', 'holders'])->findOrFail($id);
        if (!$account->isOwnedBy(Auth::id()) && !Auth::user()->is_admin) {
            session()->flash('account-error', 'No permission to edit this account.');
            return;
        }
        $this->resetValidation();
        $this->formAccountId = $account->id;
        $this->name = $account->name;
        $this->balance = $account->balance;
        $this->initial_balance = $account->initial_balance ?? 0;
        $this->account_type = $this->resolveAccountType($account);
        $this->include_in_net_worth = $account->countsInNetWorth();
        $this->holder_ids = $account->getAllHolderIds();
        $this->bank_name = $account->bank_name;
        $this->account_holder_name = $account->account_holder_name;
        $this->account_number = $account->account_number;
        $this->ifsc_code = $account->ifsc_code;
        $this->branch_address = $account->branch_address;
        $this->remarks = $account->remarks;
        $this->meta = array_merge($this->defaultMeta(), is_array($account->meta) ? $account->meta : []);
        $this->isEdit = true;
        $this->showModal = true;
    }

    protected function cleanedMetaForType(string $type): ?array
    {
        $allowedKeys = match ($type) {
            'insurance' => ['provider', 'policy_number', 'policy_type', 'sum_assured', 'premium_amount', 'premium_frequency', 'renewal_date', 'maturity_date', 'nominee', 'agent_contact'],
            'investment' => ['provider', 'folio_number', 'nominee', 'maturity_date'],
            'liability' => ['lender', 'loan_or_card_number', 'interest_rate', 'due_day'],
            'cash' => ['location'],
            default => [],
        };

        if (empty($allowedKeys)) {
            return null;
        }

        $clean = [];
        foreach ($allowedKeys as $key) {
            $val = $this->meta[$key] ?? null;
            if (is_string($val)) {
                $val = trim($val);
            }
            if ($val !== null && $val !== '') {
                $clean[$key] = $val;
            }
        }

        return empty($clean) ? null : $clean;
    }

    public function save(AccountService $accountService)
    {
        $user = Auth::user();
        $typesRule = 'required|in:' . implode(',', Account::TYPES);
        $cleanHolderIds = array_values(array_unique(array_filter(array_map('intval', $this->holder_ids))));
        if (empty($cleanHolderIds)) {
            $cleanHolderIds = [(int) Auth::id()];
        }

        $metaPayload = $this->cleanedMetaForType($this->account_type);
        $isBank = in_array($this->account_type, Account::BANK_TYPES, true);

        $commonPayload = [
            'name' => $this->name,
            'account_type' => $this->account_type,
            'include_in_net_worth' => $this->account_type === 'insurance' ? (bool) $this->include_in_net_worth : true,
            'holder_ids' => $cleanHolderIds,
            'bank_name' => $isBank ? $this->bank_name : null,
            'account_holder_name' => $isBank ? $this->account_holder_name : null,
            'account_number' => $isBank ? $this->account_number : null,
            'ifsc_code' => $isBank ? $this->ifsc_code : null,
            'branch_address' => $isBank ? $this->branch_address : null,
            'remarks' => $this->remarks,
            'meta' => $metaPayload,
        ];

        $uniqueNameRule = Rule::unique('accounts', 'name')
            ->where(fn ($q) => $q->whereNull('deleted_at')->whereIn('user_id', function ($query) use ($user) {
                $query->select('id')->from('users')->where('unid', $user->unid);
            }));

        if ($this->isEdit) {
            $this->validate([
                'name' => ['required', 'string', 'max:255', $uniqueNameRule->ignore($this->formAccountId)],
                'balance' => 'required|numeric',
                'account_type' => $typesRule,
                'bank_name' => 'nullable|string|max:255',
                'account_holder_name' => 'nullable|string|max:255',
                'account_number' => 'nullable|string|max:255',
                'ifsc_code' => 'nullable|string|max:255',
                'branch_address' => 'nullable|string|max:500',
                'remarks' => 'nullable|string|max:1000',
            ]);
            $account = Account::with(['user', 'holders'])->findOrFail($this->formAccountId);
            if (!$account->isOwnedBy(Auth::id()) && !Auth::user()->is_admin) {
                session()->flash('account-error', 'No permission to edit this account.');
                return;
            }
            $accountService->updateAccount($account, array_merge($commonPayload, [
                'balance' => $this->balance,
            ]));
            session()->flash('account-message', 'Account updated successfully.');
        } else {
            $this->validate([
                'name' => ['required', 'string', 'max:255', $uniqueNameRule],
                'initial_balance' => 'required|numeric',
                'account_type' => $typesRule,
                'bank_name' => 'nullable|string|max:255',
                'account_holder_name' => 'nullable|string|max:255',
                'account_number' => 'nullable|string|max:255',
                'ifsc_code' => 'nullable|string|max:255',
                'branch_address' => 'nullable|string|max:500',
                'remarks' => 'nullable|string|max:1000',
            ]);
            $accountService->createAccount(array_merge($commonPayload, [
                'initial_balance' => $this->initial_balance,
                'user_id' => Auth::id(),
            ]));
            session()->flash('account-message', 'Account created successfully.');
        }
        $this->showModal = false;
    }

    public function closeModal()
    {
        $this->resetValidation();
        $this->showModal = false;
    }

    public function confirmDelete($id)
    {
        $this->confirmingDeletionId = $id;
    }

    public function deleteAccount(AccountService $accountService)
    {
        try {
            $account = Account::findOrFail($this->confirmingDeletionId);
            $accountService->deleteAccount($account);
            $this->confirmingDeletionId = null;
            session()->flash('account-message', 'Account deleted successfully.');
        } catch (\Exception $e) {
            session()->flash('account-error', 'Could not delete: ' . $e->getMessage());
        }
    }

    public function cancelDelete()
    {
        $this->confirmingDeletionId = null;
    }

    public function shareAccount($id)
    {
        $this->sharingAccountId = $id;
    }

    public function closeShare()
    {
        $this->sharingAccountId = null;
    }

    public function openReconcile($id): void
    {
        $account = Account::with(['user', 'holders'])->findOrFail($id);
        if (!$account->isOwnedBy(Auth::id()) && !Auth::user()->is_admin) {
            session()->flash('account-error', 'No permission to reconcile this account.');
            return;
        }

        $this->resetValidation();
        $this->reconcilingAccountId = $account->id;
        $this->reconcileDate = now()->toDateString();
        $this->reconcileActualBalance = number_format((float) $account->balance, 2, '.', '');
        $this->reconcileMode = 'adjustment';
        $this->reconcileDescription = 'Balance Reconciliation Adjustment';
        $this->reconcileExcludeFromStats = true;
    }

    public function closeReconcile(): void
    {
        $this->resetValidation();
        $this->reconcilingAccountId = null;
        $this->reconcile = null;
    }

    public function recalculateSingleAccount(TransactionService $txService, bool $syncBalance = false): void
    {
        if (!$this->reconcilingAccountId) {
            return;
        }

        $account = Account::with(['user', 'holders'])->findOrFail($this->reconcilingAccountId);
        if (!$account->isOwnedBy(Auth::id()) && !Auth::user()->is_admin) {
            session()->flash('account-error', 'No permission to recalculate this account.');
            return;
        }

        $result = $txService->recalculateAccountLedger($account->id, $syncBalance);
        $account->refresh();
        $this->reconcileActualBalance = number_format((float) $account->balance, 2, '.', '');

        $rowsUpdated = (int) ($result['rows_updated'] ?? 0);
        if ($syncBalance) {
            session()->flash(
                'account-message',
                "Rebuilt {$account->name} ledger from Opening Balance (₹" . number_format((float) $result['computed_balance'], 2) . ") and updated {$rowsUpdated} running balance " . Str::plural('row', $rowsUpdated) . '.'
            );
        } else {
            session()->flash(
                'account-message',
                $rowsUpdated > 0
                    ? "Recalculated chronological running balances for {$account->name} ({$rowsUpdated} " . Str::plural('row', $rowsUpdated) . " updated)."
                    : "{$account->name} running balances are already in chronological order."
            );
        }
    }

    public function recalculateAllAccounts(AccountService $accountService, TransactionService $txService): void
    {
        $accounts = $accountService->getAccounts(Auth::id());
        $totalUpdated = 0;
        $accountsFixed = 0;

        foreach ($accounts as $account) {
            $result = $txService->recalculateAccountLedger($account->id, false);
            $updated = (int) ($result['rows_updated'] ?? 0);
            if ($updated > 0) {
                $totalUpdated += $updated;
                $accountsFixed++;
            }
        }

        if ($totalUpdated > 0) {
            session()->flash(
                'account-message',
                "Recalculated running balances across {$accountsFixed} " . Str::plural('account', $accountsFixed) . " ({$totalUpdated} " . Str::plural('row', $totalUpdated) . " updated)."
            );
        } else {
            session()->flash('account-message', 'All account ledgers are already chronologically in sync.');
        }
    }

    public function submitReconcile(TransactionService $txService): void
    {
        if (!$this->reconcilingAccountId) {
            return;
        }

        $account = Account::with(['user', 'holders'])->findOrFail($this->reconcilingAccountId);
        if (!$account->isOwnedBy(Auth::id()) && !Auth::user()->is_admin) {
            session()->flash('account-error', 'No permission to reconcile this account.');
            return;
        }

        $this->validate([
            'reconcileActualBalance' => 'required|numeric',
            'reconcileDate' => 'required|date_format:Y-m-d',
            'reconcileMode' => 'required|in:adjustment,opening_balance',
            'reconcileDescription' => 'nullable|string|max:255',
        ]);

        $result = $txService->reconcileAccount($account, (float) $this->reconcileActualBalance, [
            'mode' => $this->reconcileMode,
            'date' => $this->reconcileDate,
            'description' => trim($this->reconcileDescription) !== '' ? trim($this->reconcileDescription) : 'Balance Reconciliation Adjustment',
            'exclude_from_stats' => $this->reconcileExcludeFromStats,
            'user_id' => Auth::id(),
        ]);

        $mode = $result['mode'];
        $diff = (float) $result['difference'];

        if ($mode === 'matched') {
            session()->flash('account-message', "{$account->name} matches your bank balance and has been marked reconciled.");
        } elseif ($mode === 'opening_balance') {
            session()->flash(
                'account-message',
                "Reconciled {$account->name} by updating Opening Balance to ₹" . number_format((float) ($result['new_initial_balance'] ?? 0), 2) . ' and recalculating all running balances.'
            );
        } else {
            $sign = $diff >= 0 ? '+' : '-';
            session()->flash(
                'account-message',
                "Reconciled {$account->name} ({$sign}₹" . number_format(abs($diff), 2) . " adjustment posted" . ($this->reconcileExcludeFromStats ? ', excluded from stats/budgets' : '') . ")."
            );
        }

        $this->closeReconcile();
    }

    public function toggleGrouped()
    {
        $this->grouped = !$this->grouped;
    }

    public function setViewMode(string $mode): void
    {
        if (in_array($mode, ['grid', 'table'], true)) {
            $this->viewMode = $mode;
        }
    }

    public function toggleTypeFilter(string $type): void
    {
        if ($type === 'all') {
            $this->typeFilter = 'all';
            return;
        }

        $selected = $this->selectedAccountTypes();
        if (in_array($type, $selected, true)) {
            $selected = array_values(array_diff($selected, [$type]));
        } else {
            $selected[] = $type;
        }

        $this->typeFilter = empty($selected) ? 'all' : implode(',', $selected);
    }

    protected function selectedAccountTypes(): array
    {
        if ($this->typeFilter === 'all' || trim($this->typeFilter) === '') {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map('trim', explode(',', $this->typeFilter)),
            fn ($t) => in_array($t, Account::TYPES, true)
        )));
    }

    public function resetFilters()
    {
        $this->search = '';
        $this->typeFilter = 'all';
        $this->sortBy = 'name_asc';
    }

    protected function resolveAccountType(Account $account): string
    {
        if (in_array($account->account_type, Account::TYPES, true)) {
            return $account->account_type;
        }

        return $account->is_savings ? 'savings' : 'general';
    }

    public function with(AccountService $accountService, TransactionService $transactionService)
    {
        $allAccounts = $accountService->getAccounts(Auth::id());
        $accountIds = $allAccounts->pluck('id')->all();

        $txCounts = [];
        if (!empty($accountIds)) {
            $txRows = Transaction::query()
                ->where(function ($q) use ($accountIds) {
                    $q->whereIn('account_id', $accountIds)
                        ->orWhereIn('from_account_id', $accountIds)
                        ->orWhereIn('to_account_id', $accountIds);
                })
                ->get(['account_id', 'from_account_id', 'to_account_id']);

            foreach ($txRows as $tx) {
                $involved = array_unique(array_filter([
                    $tx->account_id,
                    $tx->from_account_id,
                    $tx->to_account_id,
                ]));
                foreach ($involved as $accId) {
                    $txCounts[$accId] = ($txCounts[$accId] ?? 0) + 1;
                }
            }
        }

        $typeTotals = [
            'salary' => 0.0,
            'general' => 0.0,
            'cash' => 0.0,
            'savings' => 0.0,
            'investment' => 0.0,
            'liability' => 0.0,
            'insurance' => 0.0,
        ];
        $typeCounts = [
            'all' => $allAccounts->count(),
            'salary' => 0,
            'general' => 0,
            'cash' => 0,
            'savings' => 0,
            'investment' => 0,
            'liability' => 0,
            'insurance' => 0,
        ];

        $includedInsuranceTotal = 0.0;

        foreach ($allAccounts as $acc) {
            $resolvedType = $this->resolveAccountType($acc);
            $acc->resolved_type = $resolvedType;
            $acc->tx_count = (int) ($txCounts[$acc->id] ?? 0);

            $typeTotals[$resolvedType] += (float) $acc->balance;
            $typeCounts[$resolvedType]++;

            if ($resolvedType === 'insurance' && $acc->countsInNetWorth()) {
                $includedInsuranceTotal += (float) $acc->balance;
            }
        }

        $totalLiquid = $typeTotals['salary'] + $typeTotals['general'] + $typeTotals['cash'];
        $totalWealth = $typeTotals['savings'] + $typeTotals['investment'];
        $totalAssets = $totalLiquid + $totalWealth + $includedInsuranceTotal;
        $netWorth = $totalAssets - $typeTotals['liability'];

        $selectedTypes = $this->selectedAccountTypes();
        $searchTerm = mb_strtolower(trim($this->search));
        $filtered = $allAccounts->filter(function ($acc) use ($searchTerm, $selectedTypes) {
            if (!empty($selectedTypes) && !in_array($acc->resolved_type, $selectedTypes, true)) {
                return false;
            }

            if ($searchTerm !== '') {
                $metaValues = is_array($acc->meta) ? array_values($acc->meta) : [];
                $haystack = mb_strtolower(implode(' ', array_filter(array_merge([
                    $acc->name,
                    $acc->bank_name,
                    $acc->account_holder_name,
                    $acc->account_number,
                    $acc->ifsc_code,
                    $acc->remarks,
                    $acc->user?->name,
                    $acc->holder_names,
                    $acc->is_joint ? 'joint' : '',
                ], $metaValues))));
                if (!str_contains($haystack, $searchTerm)) {
                    return false;
                }
            }

            return true;
        });

        $filtered = match ($this->sortBy) {
            'balance_desc' => $filtered->sortByDesc(fn ($a) => (float) $a->balance),
            'balance_asc' => $filtered->sortBy(fn ($a) => (float) $a->balance),
            default => $filtered->sortBy(fn ($a) => mb_strtolower((string) $a->name)),
        };

        $filtered = $filtered->values();

        $groupedAccounts = [
            'salary' => $filtered->where('resolved_type', 'salary')->values(),
            'general' => $filtered->where('resolved_type', 'general')->values(),
            'cash' => $filtered->where('resolved_type', 'cash')->values(),
            'savings' => $filtered->where('resolved_type', 'savings')->values(),
            'investment' => $filtered->where('resolved_type', 'investment')->values(),
            'insurance' => $filtered->where('resolved_type', 'insurance')->values(),
            'liability' => $filtered->where('resolved_type', 'liability')->values(),
        ];

        $deletingAccount = $this->confirmingDeletionId
            ? $allAccounts->firstWhere('id', $this->confirmingDeletionId)
            : null;

        $shareAccount = $this->sharingAccountId
            ? ($allAccounts->firstWhere('id', $this->sharingAccountId) ?? Account::with(['user', 'holders'])->find($this->sharingAccountId))
            : null;

        $reconcilingAccount = $this->reconcilingAccountId
            ? ($allAccounts->firstWhere('id', $this->reconcilingAccountId) ?? Account::with(['user', 'holders'])->find($this->reconcilingAccountId))
            : null;

        $reconcileSummary = $reconcilingAccount
            ? $transactionService->getAccountLedgerSummary(
                $reconcilingAccount->id,
                $this->reconcileDate !== '' ? $this->reconcileDate : now()->toDateString()
            )
            : null;

        $workspaceUsers = User::orderBy('name')->get(['id', 'name', 'email']);

        return [
            'accounts' => $filtered,
            'groupedAccounts' => $groupedAccounts,
            'totalAccountsCount' => $allAccounts->count(),
            'typeTotals' => $typeTotals,
            'typeCounts' => $typeCounts,
            'totalLiquid' => $totalLiquid,
            'totalWealth' => $totalWealth,
            'totalAssets' => $totalAssets,
            'netWorth' => $netWorth,
            'deletingAccount' => $deletingAccount,
            'shareAccount' => $shareAccount,
            'reconcilingAccount' => $reconcilingAccount,
            'reconcileSummary' => $reconcileSummary,
            'workspaceUsers' => $workspaceUsers,
            'selectedTypes' => $selectedTypes,
        ];
    }
};
?>

<div class="p-6 w-full mx-auto space-y-6 bg-slate-50 min-h-screen">
    <!-- Header Summary Section -->
    <header class="flex flex-col sm:flex-row justify-between items-start sm:items-center bg-white p-6 lg:p-7 rounded-3xl shadow-sm border border-slate-100 gap-4">
        <div>
            <div class="flex flex-wrap items-center gap-3">
                <h1 class="text-3xl font-bold text-slate-900 tracking-tight">Accounts</h1>
                <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-bold bg-indigo-50 text-indigo-600 border border-indigo-100">
                    {{ $totalAccountsCount }} {{ Str::plural('Account', $totalAccountsCount) }}
                </span>
            </div>
            <p class="text-slate-500 mt-1">Manage your bank, cash, savings, investment, insurance policy, and liability accounts — individual or joint</p>
        </div>

        <div class="flex flex-wrap items-center gap-2.5 shrink-0">
            @if($totalAccountsCount > 0)
                <button type="button" wire:click="recalculateAllAccounts" wire:loading.attr="disabled"
                    class="bg-white hover:bg-slate-50 text-slate-700 border border-slate-200 px-4 py-3 rounded-2xl font-bold text-sm transition-all shadow-xs flex items-center gap-2 cursor-pointer"
                    title="Recalculate chronological Balance After across all your accounts">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 text-teal-600" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                    </svg>
                    <span>Sync Ledgers</span>
                </button>
            @endif
            <button type="button" wire:click="openCreate"
                class="bg-indigo-600 hover:bg-indigo-700 text-white px-5 py-3 rounded-2xl font-bold transition-all shadow-lg shadow-indigo-100 flex items-center gap-2 shrink-0 active:scale-95 cursor-pointer">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                    <path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd" />
                </svg>
                New Account
            </button>
        </div>
    </header>

    <!-- Flash Notifications -->
    @if(session()->has('account-message'))
        <div class="p-4 bg-emerald-50 text-emerald-700 rounded-2xl text-sm font-semibold border border-emerald-100 flex items-center gap-2.5 shadow-sm">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5 text-emerald-500 shrink-0" viewBox="0 0 20 20" fill="currentColor">
                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd" />
            </svg>
            <span>{{ session('account-message') }}</span>
        </div>
    @endif

    @if(session()->has('account-error'))
        <div class="p-4 bg-rose-50 text-rose-700 rounded-2xl text-sm font-semibold border border-rose-100 flex items-center gap-2.5 shadow-sm">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5 text-rose-500 shrink-0" viewBox="0 0 20 20" fill="currentColor">
                <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7 4a1 1 0 11-2 0 1 1 0 012 0zm-1-9a1 1 0 00-1 1v4a1 1 0 102 0V6a1 1 0 00-1-1z" clip-rule="evenodd" />
            </svg>
            <span>{{ session('account-error') }}</span>
        </div>
    @endif

    <!-- 4-Card KPI Summary Strip -->
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-5">
        <div class="bg-white p-5 rounded-2xl shadow-sm border border-slate-100 border-l-4 border-l-indigo-500">
            <div class="flex items-center justify-between gap-2">
                <p class="text-xs font-bold text-slate-500 uppercase tracking-wider">Net Worth</p>
                <span class="text-xs font-semibold text-slate-400">Assets − Debt</span>
            </div>
            <p class="text-2xl font-bold mt-2 tabular-nums"
                :class="showBalances ? '{{ $netWorth >= 0 ? 'text-slate-900' : 'text-rose-600' }}' : 'text-slate-900'"
                x-text="showBalances ? '{{ $netWorth < 0 ? '-' : '' }}₹{{ number_format(abs($netWorth), 2) }}' : '₹ ••••'"></p>
            <p class="text-xs font-medium text-slate-400 mt-1 tabular-nums"
                x-text="showBalances ? 'Total Assets: ₹{{ number_format($totalAssets, 2) }}' : 'Total Assets: ₹ ••••'"></p>
        </div>

        <div class="bg-white p-5 rounded-2xl shadow-sm border border-slate-100 border-l-4 border-l-sky-500">
            <div class="flex items-center justify-between gap-2">
                <p class="text-xs font-bold text-slate-500 uppercase tracking-wider">Liquid Cash</p>
                <span class="text-xs font-semibold text-slate-400">
                    {{ $typeCounts['salary'] + $typeCounts['general'] + $typeCounts['cash'] }} {{ Str::plural('account', $typeCounts['salary'] + $typeCounts['general'] + $typeCounts['cash']) }}
                </span>
            </div>
            <p class="text-2xl font-bold text-sky-600 mt-2 tabular-nums"
                x-text="showBalances ? '{{ $totalLiquid < 0 ? '-' : '' }}₹{{ number_format(abs($totalLiquid), 2) }}' : '₹ ••••'"></p>
            <p class="text-xs font-medium text-slate-400 mt-1 truncate tabular-nums"
                x-text="showBalances ? 'Salary ₹{{ number_format($typeTotals['salary'], 0) }} · Gen ₹{{ number_format($typeTotals['general'], 0) }} · Cash ₹{{ number_format($typeTotals['cash'], 0) }}' : 'Salary · General · Cash'"></p>
        </div>

        <div class="bg-white p-5 rounded-2xl shadow-sm border border-slate-100 border-l-4 border-l-emerald-500">
            <div class="flex items-center justify-between gap-2">
                <p class="text-xs font-bold text-slate-500 uppercase tracking-wider">Savings &amp; Investments</p>
                <span class="text-xs font-semibold text-slate-400">
                    {{ $typeCounts['savings'] + $typeCounts['investment'] }} {{ Str::plural('account', $typeCounts['savings'] + $typeCounts['investment']) }}
                </span>
            </div>
            <p class="text-2xl font-bold text-emerald-600 mt-2 tabular-nums"
                x-text="showBalances ? '{{ $totalWealth < 0 ? '-' : '' }}₹{{ number_format(abs($totalWealth), 2) }}' : '₹ ••••'"></p>
            <p class="text-xs font-medium text-slate-400 mt-1 truncate tabular-nums"
                x-text="showBalances ? 'Savings ₹{{ number_format($typeTotals['savings'], 0) }} · Inv ₹{{ number_format($typeTotals['investment'], 0) }}' : 'Savings · Investments'"></p>
        </div>

        <div class="bg-white p-5 rounded-2xl shadow-sm border border-slate-100 border-l-4 border-l-rose-500">
            <div class="flex items-center justify-between gap-2">
                <p class="text-xs font-bold text-slate-500 uppercase tracking-wider">Liabilities</p>
                <span class="text-xs font-semibold text-slate-400">
                    {{ $typeCounts['liability'] }} owed
                </span>
            </div>
            <p class="text-2xl font-bold text-rose-600 mt-2 tabular-nums"
                x-text="showBalances ? '{{ $typeTotals['liability'] > 0 ? '-' : '' }}₹{{ number_format(abs($typeTotals['liability']), 2) }}' : '₹ ••••'"></p>
            <p class="text-xs font-medium text-slate-400 mt-1">Credit cards, loans &amp; payables</p>
        </div>
    </div>

    <!-- Full-Width Grouped Ledger Table Card -->
    <div class="bg-white rounded-3xl shadow-sm border border-slate-100 overflow-hidden">
        <!-- Toolbar -->
        <div class="p-5 border-b border-slate-100 bg-slate-50/50 flex flex-col xl:flex-row gap-4 xl:items-center justify-between">
            <!-- Search Input -->
            <div class="relative flex-1 max-w-md">
                <span class="absolute left-4 top-1/2 -translate-y-1/2 text-slate-400">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                    </svg>
                </span>
                <input type="text" wire:model.live.debounce.250ms="search"
                    placeholder="Search account, bank, insurer, policy no., holder, or 'joint'..."
                    class="w-full pl-11 pr-4 py-2.5 bg-white border border-slate-200 rounded-2xl text-sm font-medium text-slate-800 focus:ring-4 focus:ring-indigo-50 focus:border-indigo-500 transition-all">
            </div>

            <!-- Type Pills, Sort & Grouped Toggle -->
            <div class="flex flex-wrap items-center gap-2.5">
                <div class="flex items-center gap-1.5 overflow-x-auto pb-0.5 sm:pb-0">
                    @php
                        $filterOptions = [
                            'all' => ['label' => 'All', 'count' => $typeCounts['all'], 'active' => 'bg-slate-900 text-white border-slate-900'],
                            'salary' => ['label' => 'Salary', 'count' => $typeCounts['salary'], 'active' => 'bg-indigo-600 text-white border-indigo-600'],
                            'general' => ['label' => 'General', 'count' => $typeCounts['general'], 'active' => 'bg-sky-600 text-white border-sky-600'],
                            'cash' => ['label' => 'Cash / Wallet', 'count' => $typeCounts['cash'], 'active' => 'bg-amber-500 text-white border-amber-500'],
                            'savings' => ['label' => 'Savings', 'count' => $typeCounts['savings'], 'active' => 'bg-emerald-600 text-white border-emerald-600'],
                            'investment' => ['label' => 'Investment', 'count' => $typeCounts['investment'], 'active' => 'bg-purple-600 text-white border-purple-600'],
                            'insurance' => ['label' => 'Insurance / Policy', 'count' => $typeCounts['insurance'], 'active' => 'bg-teal-600 text-white border-teal-600'],
                            'liability' => ['label' => 'Liabilities', 'count' => $typeCounts['liability'], 'active' => 'bg-rose-600 text-white border-rose-600'],
                        ];
                    @endphp
                    @foreach($filterOptions as $key => $opt)
                        @php
                            $isPillActive = $key === 'all'
                                ? empty($selectedTypes)
                                : in_array($key, $selectedTypes, true);
                        @endphp
                        <button type="button" wire:click="toggleTypeFilter('{{ $key }}')"
                            class="px-3.5 py-2 rounded-xl text-xs font-bold border transition-all whitespace-nowrap flex items-center gap-1.5 cursor-pointer {{ $isPillActive ? $opt['active'] . ' shadow-sm' : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50 hover:text-slate-900' }}">
                            @if($key !== 'all' && $isPillActive)
                                <span class="text-[10px] font-black">✓</span>
                            @endif
                            <span>{{ $opt['label'] }}</span>
                            <span class="px-1.5 py-0.5 rounded-md text-[10px] font-black {{ $isPillActive ? 'bg-white/20 text-white' : 'bg-slate-100 text-slate-500' }}">
                                {{ $opt['count'] }}
                            </span>
                        </button>
                    @endforeach
                </div>

                <select wire:model.live="sortBy"
                    class="bg-white border border-slate-200 rounded-xl px-3.5 py-2 text-xs font-bold text-slate-700 focus:ring-4 focus:ring-indigo-50 focus:border-indigo-500 transition-all outline-none cursor-pointer">
                    <option value="name_asc">Sort: Name A–Z</option>
                    <option value="balance_desc">Sort: Highest Balance</option>
                    <option value="balance_asc">Sort: Lowest Balance</option>
                </select>

                <button type="button" wire:click="toggleGrouped"
                    class="px-3.5 py-2 rounded-xl border text-xs font-bold transition-all whitespace-nowrap cursor-pointer {{ $grouped ? 'bg-indigo-50 text-indigo-700 border-indigo-200' : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50' }}">
                    {{ $grouped ? 'Grouped by Type' : ($viewMode === 'grid' ? 'All Together' : 'Flat Table') }}
                </button>

                <!-- Grid / Table View Switcher -->
                <div class="inline-flex items-center p-1 bg-slate-100 rounded-xl border border-slate-200/70">
                    <button type="button" wire:click="setViewMode('grid')"
                        class="px-2.5 py-1.5 rounded-lg text-xs font-bold flex items-center gap-1.5 transition-all cursor-pointer {{ $viewMode === 'grid' ? 'bg-white text-indigo-700 shadow-xs' : 'text-slate-500 hover:text-slate-800' }}"
                        title="Card Grid View">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zM14 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zM14 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z" />
                        </svg>
                        <span>Grid</span>
                    </button>
                    <button type="button" wire:click="setViewMode('table')"
                        class="px-2.5 py-1.5 rounded-lg text-xs font-bold flex items-center gap-1.5 transition-all cursor-pointer {{ $viewMode === 'table' ? 'bg-white text-indigo-700 shadow-xs' : 'text-slate-500 hover:text-slate-800' }}"
                        title="Table View">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" />
                        </svg>
                        <span>Table</span>
                    </button>
                </div>

                @if($search !== '' || $typeFilter !== 'all' || $sortBy !== 'name_asc')
                    <button type="button" wire:click="resetFilters"
                        class="px-3.5 py-2 bg-slate-100 text-slate-600 rounded-xl font-bold hover:bg-slate-200 transition-all text-xs uppercase tracking-wider">
                        Reset
                    </button>
                @endif
            </div>
        </div>

        <!-- Table Content -->
        @php
            $typeMeta = [
                'salary' => [
                    'title' => 'Salary Accounts',
                    'label' => 'Salary',
                    'dot' => 'bg-indigo-500',
                    'text' => 'text-indigo-700',
                    'pill' => 'bg-indigo-50 text-indigo-700 border-indigo-200/70',
                    'headerBg' => 'bg-indigo-50/40',
                    'borderTop' => 'border-t-indigo-500',
                ],
                'general' => [
                    'title' => 'General & Operating Accounts',
                    'label' => 'General',
                    'dot' => 'bg-sky-500',
                    'text' => 'text-sky-700',
                    'pill' => 'bg-sky-50 text-sky-700 border-sky-200/70',
                    'headerBg' => 'bg-sky-50/40',
                    'borderTop' => 'border-t-sky-500',
                ],
                'cash' => [
                    'title' => 'Cash & Wallets',
                    'label' => 'Cash / Wallet',
                    'dot' => 'bg-amber-500',
                    'text' => 'text-amber-700',
                    'pill' => 'bg-amber-50 text-amber-700 border-amber-200/70',
                    'headerBg' => 'bg-amber-50/40',
                    'borderTop' => 'border-t-amber-500',
                ],
                'savings' => [
                    'title' => 'Savings & Reserve Accounts',
                    'label' => 'Savings',
                    'dot' => 'bg-emerald-500',
                    'text' => 'text-emerald-700',
                    'pill' => 'bg-emerald-50 text-emerald-700 border-emerald-200/70',
                    'headerBg' => 'bg-emerald-50/40',
                    'borderTop' => 'border-t-emerald-500',
                ],
                'investment' => [
                    'title' => 'Investment Accounts',
                    'label' => 'Investment',
                    'dot' => 'bg-purple-500',
                    'text' => 'text-purple-700',
                    'pill' => 'bg-purple-50 text-purple-700 border-purple-200/70',
                    'headerBg' => 'bg-purple-50/40',
                    'borderTop' => 'border-t-purple-500',
                ],
                'insurance' => [
                    'title' => 'Insurance & Policies',
                    'label' => 'Insurance / Policy',
                    'dot' => 'bg-teal-500',
                    'text' => 'text-teal-700',
                    'pill' => 'bg-teal-50 text-teal-700 border-teal-200/70',
                    'headerBg' => 'bg-teal-50/40',
                    'borderTop' => 'border-t-teal-500',
                ],
                'liability' => [
                    'title' => 'Liabilities & Owed',
                    'label' => 'Liability',
                    'dot' => 'bg-rose-500',
                    'text' => 'text-rose-700',
                    'pill' => 'bg-rose-50 text-rose-600 border-rose-200/70',
                    'headerBg' => 'bg-rose-50/40',
                    'borderTop' => 'border-t-rose-500',
                ],
            ];
        @endphp

        @if($accounts->isNotEmpty())
            @if($viewMode === 'grid')
                <div class="p-5 bg-slate-50/40 space-y-6">
                    @if($grouped)
                        @foreach(['salary', 'general', 'cash', 'savings', 'investment', 'insurance', 'liability'] as $groupKey)
                            @php
                                $groupItems = $groupedAccounts[$groupKey];
                                $meta = $typeMeta[$groupKey];
                                $groupSubtotal = (float) $groupItems->sum('balance');
                            @endphp
                            @if($groupItems->isNotEmpty())
                                <section wire:key="grid-group-{{ $groupKey }}" class="space-y-3">
                                    <div class="flex flex-wrap items-center justify-between gap-2 px-3.5 py-2 rounded-xl border border-slate-200/60 {{ $meta['headerBg'] }}">
                                        <div class="flex items-center gap-2">
                                            <span class="h-2.5 w-2.5 rounded-full {{ $meta['dot'] }}"></span>
                                            <span class="text-xs font-black uppercase tracking-wider {{ $meta['text'] }}">{{ $meta['title'] }}</span>
                                            <span class="px-2 py-0.5 rounded-md text-[10px] font-black bg-white/90 text-slate-600 border border-slate-200/60">
                                                {{ $groupItems->count() }}
                                            </span>
                                        </div>
                                        <div class="flex items-center gap-4">
                                            <div class="whitespace-nowrap">
                                                <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400 mr-1">Subtotal:</span>
                                                <span class="text-xs font-black tabular-nums {{ $meta['text'] }}"
                                                    x-text="showBalances ? '{{ ($groupKey === 'liability' && $groupSubtotal > 0) || $groupSubtotal < 0 ? '-' : '' }}₹{{ number_format(abs($groupSubtotal), 2) }}' : '₹ ••••'"></span>
                                            </div>
                                            <button type="button" wire:click="openCreate('{{ $groupKey }}')"
                                                class="text-[11px] font-bold {{ $meta['text'] }} hover:underline cursor-pointer">
                                                + Add {{ $meta['label'] }}
                                            </button>
                                        </div>
                                    </div>

                                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4">
                                        @foreach($groupItems as $account)
                                            @include('livewire.partials.account-card', [
                                                'account' => $account,
                                                'meta' => $meta,
                                                'grouped' => true,
                                            ])
                                        @endforeach
                                    </div>
                                </section>
                            @endif
                        @endforeach
                    @else
                        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4">
                            @foreach($accounts as $account)
                                @include('livewire.partials.account-card', [
                                    'account' => $account,
                                    'meta' => $typeMeta[$account->resolved_type],
                                    'grouped' => false,
                                ])
                            @endforeach
                        </div>
                    @endif
                </div>
            @else
            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse min-w-[780px]">
                    <thead>
                        <tr class="bg-slate-50/70 border-b border-slate-100">
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Account &amp; Details</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Type</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Holder(s)</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest text-right">Balance / Value</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @if($grouped)
                            @foreach(['salary', 'general', 'cash', 'savings', 'investment', 'insurance', 'liability'] as $groupKey)
                                @php
                                    $groupItems = $groupedAccounts[$groupKey];
                                    $meta = $typeMeta[$groupKey];
                                    $groupSubtotal = (float) $groupItems->sum('balance');
                                @endphp
                                @if($groupItems->isNotEmpty())
                                    <!-- Group Header Row -->
                                    <tr wire:key="group-header-{{ $groupKey }}" class="{{ $meta['headerBg'] }} border-y border-slate-100">
                                        <td colspan="3" class="px-6 py-2.5">
                                            <div class="flex items-center gap-2.5">
                                                <span class="h-2.5 w-2.5 rounded-full {{ $meta['dot'] }}"></span>
                                                <span class="text-xs font-black uppercase tracking-wider {{ $meta['text'] }}">{{ $meta['title'] }}</span>
                                                <span class="px-2 py-0.5 rounded-md text-[10px] font-black bg-white/80 text-slate-600 border border-slate-200/60">
                                                    {{ $groupItems->count() }}
                                                </span>
                                            </div>
                                        </td>
                                        <td class="px-6 py-2.5 text-right whitespace-nowrap">
                                            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400 mr-1.5">Subtotal:</span>
                                            <span class="text-xs font-black tabular-nums {{ $meta['text'] }}"
                                                x-text="showBalances ? '{{ ($groupKey === 'liability' && $groupSubtotal > 0) || $groupSubtotal < 0 ? '-' : '' }}₹{{ number_format(abs($groupSubtotal), 2) }}' : '₹ ••••'"></span>
                                        </td>
                                        <td class="px-6 py-2.5 text-right">
                                            <button type="button" wire:click="openCreate('{{ $groupKey }}')"
                                                class="text-[11px] font-bold {{ $meta['text'] }} hover:underline">
                                                + Add {{ $meta['label'] }}
                                            </button>
                                        </td>
                                    </tr>

                                    @foreach($groupItems as $account)
                                        @php
                                            $maskedNum = $account->account_number
                                                ? (strlen($account->account_number) > 4 ? '•••• ' . substr($account->account_number, -4) : $account->account_number)
                                                : null;
                                            $isLiability = $account->resolved_type === 'liability';
                                            $isInsurance = $account->resolved_type === 'insurance';
                                            $accMeta = is_array($account->meta) ? $account->meta : [];
                                            $txUrl = '/transactions?accountFilter=' . $account->id;
                                        @endphp
                                        <tr wire:key="account-row-{{ $account->id }}" class="group hover:bg-slate-50/80 transition-colors">
                                            <!-- Account & Details -->
                                            <td class="px-6 py-4">
                                                <div class="flex items-center gap-3.5">
                                                    <span class="h-3.5 w-3.5 rounded-full shrink-0 ring-4 ring-slate-100 {{ $meta['dot'] }}"></span>
                                                    <div class="min-w-0">
                                                        <div class="flex flex-wrap items-center gap-2">
                                                            <span class="text-sm font-bold text-slate-900 truncate">{{ $account->name }}</span>
                                                            @if($isInsurance && !$account->countsInNetWorth())
                                                                <span class="px-1.5 py-0.5 rounded-md bg-slate-100 text-slate-500 text-[10px] font-bold uppercase tracking-wide">Not in Net Worth</span>
                                                            @endif
                                                        </div>
                                                        <div class="flex flex-wrap items-center gap-1.5 text-xs text-slate-400 mt-0.5">
                                                            @if($isInsurance)
                                                                @if(!empty($accMeta['provider']))
                                                                    <span class="font-medium text-slate-600">{{ $accMeta['provider'] }}</span>
                                                                    <span>&bull;</span>
                                                                @endif
                                                                @if(!empty($accMeta['policy_number']))
                                                                    <span class="font-mono text-slate-500">#{{ $accMeta['policy_number'] }}</span>
                                                                    <span>&bull;</span>
                                                                @endif
                                                                @if(!empty($accMeta['sum_assured']))
                                                                    <span class="font-semibold text-teal-700"
                                                                        x-text="showBalances ? 'Cover: ₹{{ number_format((float) $accMeta['sum_assured'], 0) }}' : 'Cover: ₹ ••••'"></span>
                                                                    <span>&bull;</span>
                                                                @endif
                                                                @if(!empty($accMeta['renewal_date']))
                                                                    <span class="text-slate-500">Renews {{ \Carbon\Carbon::parse($accMeta['renewal_date'])->format('d M Y') }}</span>
                                                                    <span>&bull;</span>
                                                                @endif
                                                            @elseif($account->resolved_type === 'investment')
                                                                @if(!empty($accMeta['provider']))
                                                                    <span class="font-medium text-slate-500">{{ $accMeta['provider'] }}</span>
                                                                    <span>&bull;</span>
                                                                @endif
                                                                @if(!empty($accMeta['folio_number']))
                                                                    <span class="font-mono text-slate-500">{{ $accMeta['folio_number'] }}</span>
                                                                    <span>&bull;</span>
                                                                @endif
                                                            @elseif($account->resolved_type === 'liability')
                                                                @if(!empty($accMeta['lender']) || $account->bank_name)
                                                                    <span class="font-medium text-slate-500">{{ $accMeta['lender'] ?? $account->bank_name }}</span>
                                                                    <span>&bull;</span>
                                                                @endif
                                                                @if(!empty($accMeta['loan_or_card_number']))
                                                                    <span class="font-mono text-slate-500">{{ $accMeta['loan_or_card_number'] }}</span>
                                                                    <span>&bull;</span>
                                                                @endif
                                                                @if(!empty($accMeta['interest_rate']))
                                                                    <span class="text-slate-500">{{ $accMeta['interest_rate'] }}% APR</span>
                                                                    <span>&bull;</span>
                                                                @endif
                                                            @elseif($account->resolved_type === 'cash')
                                                                @if(!empty($accMeta['location']))
                                                                    <span class="font-medium text-slate-500">{{ $accMeta['location'] }}</span>
                                                                    <span>&bull;</span>
                                                                @endif
                                                            @else
                                                                @if($account->bank_name)
                                                                    <span class="font-medium text-slate-500">{{ $account->bank_name }}</span>
                                                                    <span>&bull;</span>
                                                                @endif
                                                                @if($maskedNum)
                                                                    <span class="font-mono text-slate-500">{{ $maskedNum }}</span>
                                                                    <span>&bull;</span>
                                                                @endif
                                                            @endif
                                                            <a href="{{ $txUrl }}" class="font-semibold text-slate-500 hover:text-indigo-600 hover:underline transition-colors">
                                                                {{ $account->tx_count }} {{ Str::plural('txn', $account->tx_count) }}
                                                            </a>
                                                        </div>
                                                        @if($account->remarks)
                                                            <p class="text-xs text-slate-500 italic truncate max-w-md mt-1" title="{{ $account->remarks }}">
                                                                {{ $account->remarks }}
                                                            </p>
                                                        @endif
                                                    </div>
                                                </div>
                                            </td>

                                            <!-- Type Pill -->
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-xl border text-xs font-bold {{ $meta['pill'] }}">
                                                    <span class="h-1.5 w-1.5 rounded-full {{ $meta['dot'] }}"></span>
                                                    {{ $meta['label'] }}
                                                </span>
                                            </td>

                                            <!-- Holder(s) -->
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                @if($account->is_joint)
                                                    <div class="inline-flex items-center gap-1.5 px-2.5 py-1 bg-indigo-50 text-indigo-700 text-xs font-bold rounded-xl border border-indigo-200/70">
                                                        <span class="px-1.5 py-0.2 rounded bg-indigo-600 text-white text-[9px] font-black uppercase tracking-wider">Joint</span>
                                                        <span>{{ $account->holder_names }}</span>
                                                    </div>
                                                @else
                                                    <span class="px-2.5 py-1 bg-slate-100 text-slate-600 text-xs font-bold rounded-xl border border-slate-200/70">
                                                        {{ $account->holder_names }}
                                                    </span>
                                                @endif
                                            </td>

                                            <!-- Balance / Value -->
                                            <td class="px-6 py-4 text-right whitespace-nowrap">
                                                @if($isInsurance && (float) $account->balance == 0 && !empty($accMeta['premium_amount']))
                                                    <div class="text-sm font-black tabular-nums text-teal-700"
                                                        x-text="showBalances ? '₹{{ number_format((float) $accMeta['premium_amount'], 0) }}' : '₹ ••••'"></div>
                                                    <div class="text-[11px] font-semibold text-slate-400 mt-0.5 capitalize">
                                                        {{ str_replace('_', '-', $accMeta['premium_frequency'] ?? 'yearly') }} premium
                                                    </div>
                                                @else
                                                    <div class="text-sm font-black tabular-nums {{ $isLiability ? 'text-rose-600' : ($account->balance < 0 ? 'text-rose-600' : 'text-slate-900') }}"
                                                        x-text="showBalances ? '{{ ($isLiability && $account->balance > 0) || $account->balance < 0 ? '-' : '' }}₹{{ number_format(abs($account->balance), 2) }}' : '₹ ••••'"></div>
                                                    <div class="text-[11px] font-semibold text-slate-400 tabular-nums mt-0.5"
                                                        x-text="showBalances ? '{{ $isInsurance ? 'Fund Value' : 'Init: ₹' . number_format($account->initial_balance ?? 0, 2) }}' : '{{ $isInsurance ? 'Fund Value' : 'Init: ₹ ••••' }}'"></div>
                                                    @if($account->last_reconciled_at)
                                                        <div class="text-[10px] font-bold text-teal-600 mt-0.5" title="Last reconciled {{ $account->last_reconciled_at->format('d M Y, h:i A') }}">
                                                            Reconciled {{ $account->last_reconciled_at->format('d M') }}
                                                        </div>
                                                    @endif
                                                @endif
                                            </td>

                                            <!-- Actions -->
                                            <td class="px-6 py-4 text-right whitespace-nowrap">
                                                <div class="inline-flex items-center justify-end gap-1">
                                                    <button type="button" wire:click="openReconcile({{ $account->id }})"
                                                        class="p-2 text-slate-400 hover:text-teal-600 hover:bg-teal-50 rounded-xl transition-all cursor-pointer"
                                                        title="Reconcile balance & sync ledger">
                                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                        </svg>
                                                    </button>
                                                    <a href="{{ $txUrl }}"
                                                        class="p-2 text-slate-400 hover:text-slate-700 hover:bg-slate-100 rounded-xl transition-all"
                                                        title="View account transactions">
                                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
                                                        </svg>
                                                    </a>
                                                    <button type="button" wire:click="shareAccount({{ $account->id }})"
                                                        class="p-2 text-slate-400 hover:text-emerald-600 hover:bg-emerald-50 rounded-xl transition-all"
                                                        title="Share details">
                                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor">
                                                            <path d="M15 8a3 3 0 10-2.977-2.63l-4.94 2.47a3 3 0 100 4.319l4.94 2.47a3 3 0 10.895-1.789l-4.94-2.47a3.027 3.027 0 000-.74l4.94-2.47C13.456 7.68 14.19 8 15 8z" />
                                                        </svg>
                                                    </button>
                                                    <button type="button" wire:click="openEdit({{ $account->id }})"
                                                        class="p-2 text-slate-400 hover:text-indigo-600 hover:bg-indigo-50 rounded-xl transition-all"
                                                        title="Edit account">
                                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                                                        </svg>
                                                    </button>
                                                    <button type="button" wire:click="confirmDelete({{ $account->id }})"
                                                        class="p-2 text-slate-400 hover:text-rose-600 hover:bg-rose-50 rounded-xl transition-all"
                                                        title="Delete account">
                                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                                        </svg>
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    @endforeach
                                @endif
                            @endforeach
                        @else
                            @foreach($accounts as $account)
                                @php
                                    $meta = $typeMeta[$account->resolved_type];
                                    $maskedNum = $account->account_number
                                        ? (strlen($account->account_number) > 4 ? '•••• ' . substr($account->account_number, -4) : $account->account_number)
                                        : null;
                                    $isLiability = $account->resolved_type === 'liability';
                                    $isInsurance = $account->resolved_type === 'insurance';
                                    $accMeta = is_array($account->meta) ? $account->meta : [];
                                    $txUrl = '/transactions?accountFilter=' . $account->id;
                                @endphp
                                <tr wire:key="account-flat-{{ $account->id }}" class="group hover:bg-slate-50/80 transition-colors">
                                    <td class="px-6 py-4">
                                        <div class="flex items-center gap-3.5">
                                            <span class="h-3.5 w-3.5 rounded-full shrink-0 ring-4 ring-slate-100 {{ $meta['dot'] }}"></span>
                                            <div class="min-w-0">
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <span class="text-sm font-bold text-slate-900 truncate">{{ $account->name }}</span>
                                                    @if($isInsurance && !$account->countsInNetWorth())
                                                        <span class="px-1.5 py-0.5 rounded-md bg-slate-100 text-slate-500 text-[10px] font-bold uppercase tracking-wide">Not in Net Worth</span>
                                                    @endif
                                                </div>
                                                <div class="flex flex-wrap items-center gap-1.5 text-xs text-slate-400 mt-0.5">
                                                    @if($isInsurance)
                                                        @if(!empty($accMeta['provider']))
                                                            <span class="font-medium text-slate-600">{{ $accMeta['provider'] }}</span>
                                                            <span>&bull;</span>
                                                        @endif
                                                        @if(!empty($accMeta['policy_number']))
                                                            <span class="font-mono text-slate-500">#{{ $accMeta['policy_number'] }}</span>
                                                            <span>&bull;</span>
                                                        @endif
                                                        @if(!empty($accMeta['sum_assured']))
                                                            <span class="font-semibold text-teal-700"
                                                                x-text="showBalances ? 'Cover: ₹{{ number_format((float) $accMeta['sum_assured'], 0) }}' : 'Cover: ₹ ••••'"></span>
                                                            <span>&bull;</span>
                                                        @endif
                                                    @else
                                                        @if($account->bank_name)
                                                            <span class="font-medium text-slate-500">{{ $account->bank_name }}</span>
                                                            <span>&bull;</span>
                                                        @endif
                                                        @if($maskedNum)
                                                            <span class="font-mono text-slate-500">{{ $maskedNum }}</span>
                                                            <span>&bull;</span>
                                                        @endif
                                                    @endif
                                                    <a href="{{ $txUrl }}" class="font-semibold text-slate-500 hover:text-indigo-600 hover:underline transition-colors">
                                                        {{ $account->tx_count }} {{ Str::plural('txn', $account->tx_count) }}
                                                    </a>
                                                </div>
                                                @if($account->remarks)
                                                    <p class="text-xs text-slate-500 italic truncate max-w-md mt-1" title="{{ $account->remarks }}">
                                                        {{ $account->remarks }}
                                                    </p>
                                                @endif
                                            </div>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-xl border text-xs font-bold {{ $meta['pill'] }}">
                                            <span class="h-1.5 w-1.5 rounded-full {{ $meta['dot'] }}"></span>
                                            {{ $meta['label'] }}
                                        </span>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        @if($account->is_joint)
                                            <div class="inline-flex items-center gap-1.5 px-2.5 py-1 bg-indigo-50 text-indigo-700 text-xs font-bold rounded-xl border border-indigo-200/70">
                                                <span class="px-1.5 py-0.2 rounded bg-indigo-600 text-white text-[9px] font-black uppercase tracking-wider">Joint</span>
                                                <span>{{ $account->holder_names }}</span>
                                            </div>
                                        @else
                                            <span class="px-2.5 py-1 bg-slate-100 text-slate-600 text-xs font-bold rounded-xl border border-slate-200/70">
                                                {{ $account->holder_names }}
                                            </span>
                                        @endif
                                    </td>
                                    <td class="px-6 py-4 text-right whitespace-nowrap">
                                        @if($isInsurance && (float) $account->balance == 0 && !empty($accMeta['premium_amount']))
                                            <div class="text-sm font-black tabular-nums text-teal-700"
                                                x-text="showBalances ? '₹{{ number_format((float) $accMeta['premium_amount'], 0) }}' : '₹ ••••'"></div>
                                            <div class="text-[11px] font-semibold text-slate-400 mt-0.5 capitalize">
                                                {{ str_replace('_', '-', $accMeta['premium_frequency'] ?? 'yearly') }} premium
                                            </div>
                                        @else
                                            <div class="text-sm font-black tabular-nums {{ $isLiability ? 'text-rose-600' : ($account->balance < 0 ? 'text-rose-600' : 'text-slate-900') }}"
                                                x-text="showBalances ? '{{ ($isLiability && $account->balance > 0) || $account->balance < 0 ? '-' : '' }}₹{{ number_format(abs($account->balance), 2) }}' : '₹ ••••'"></div>
                                            <div class="text-[11px] font-semibold text-slate-400 tabular-nums mt-0.5"
                                                x-text="showBalances ? '{{ $isInsurance ? 'Fund Value' : 'Init: ₹' . number_format($account->initial_balance ?? 0, 2) }}' : '{{ $isInsurance ? 'Fund Value' : 'Init: ₹ ••••' }}'"></div>
                                            @if($account->last_reconciled_at)
                                                <div class="text-[10px] font-bold text-teal-600 mt-0.5" title="Last reconciled {{ $account->last_reconciled_at->format('d M Y, h:i A') }}">
                                                    Reconciled {{ $account->last_reconciled_at->format('d M') }}
                                                </div>
                                            @endif
                                        @endif
                                    </td>
                                    <td class="px-6 py-4 text-right whitespace-nowrap">
                                        <div class="inline-flex items-center justify-end gap-1">
                                            <button type="button" wire:click="openReconcile({{ $account->id }})"
                                                class="p-2 text-slate-400 hover:text-teal-600 hover:bg-teal-50 rounded-xl transition-all cursor-pointer"
                                                title="Reconcile balance & sync ledger">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                </svg>
                                            </button>
                                            <a href="{{ $txUrl }}"
                                                class="p-2 text-slate-400 hover:text-slate-700 hover:bg-slate-100 rounded-xl transition-all"
                                                title="View account transactions">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
                                                </svg>
                                            </a>
                                            <button type="button" wire:click="shareAccount({{ $account->id }})"
                                                class="p-2 text-slate-400 hover:text-emerald-600 hover:bg-emerald-50 rounded-xl transition-all"
                                                title="Share details">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor">
                                                    <path d="M15 8a3 3 0 10-2.977-2.63l-4.94 2.47a3 3 0 100 4.319l4.94 2.47a3 3 0 10.895-1.789l-4.94-2.47a3.027 3.027 0 000-.74l4.94-2.47C13.456 7.68 14.19 8 15 8z" />
                                                </svg>
                                            </button>
                                            <button type="button" wire:click="openEdit({{ $account->id }})"
                                                class="p-2 text-slate-400 hover:text-indigo-600 hover:bg-indigo-50 rounded-xl transition-all"
                                                title="Edit account">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                                                </svg>
                                            </button>
                                            <button type="button" wire:click="confirmDelete({{ $account->id }})"
                                                class="p-2 text-slate-400 hover:text-rose-600 hover:bg-rose-50 rounded-xl transition-all"
                                                title="Delete account">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                                </svg>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        @endif
                    </tbody>
                </table>
            </div>
            @endif

            <!-- Table Footer -->
            <div class="px-6 py-3.5 border-t border-slate-100 bg-slate-50/40 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-2 text-xs font-semibold text-slate-500">
                <span>Showing {{ $accounts->count() }} of {{ $totalAccountsCount }} {{ Str::plural('account', $totalAccountsCount) }}</span>
                <span class="tabular-nums"
                    x-text="showBalances ? 'Net Worth: {{ $netWorth < 0 ? '-' : '' }}₹{{ number_format(abs($netWorth), 2) }}' : 'Net Worth: ₹ ••••'"></span>
            </div>
        @elseif($totalAccountsCount > 0)
            <!-- Filtered Empty State -->
            <div class="p-12 text-center flex flex-col items-center justify-center">
                <div class="h-14 w-14 rounded-2xl bg-slate-100 text-slate-400 flex items-center justify-center mb-4">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                    </svg>
                </div>
                <h4 class="text-lg font-bold text-slate-800">No matching accounts found</h4>
                <p class="text-sm text-slate-500 mt-1 max-w-sm">Try adjusting your search or switching back to all account types.</p>
                <button type="button" wire:click="resetFilters"
                    class="mt-4 px-5 py-2.5 bg-slate-900 text-white rounded-xl text-xs font-bold hover:bg-slate-800 transition-all">
                    Reset Filters
                </button>
            </div>
        @else
            <!-- Zero Accounts Empty State -->
            <div class="p-14 text-center flex flex-col items-center justify-center">
                <div class="h-16 w-16 rounded-2xl bg-indigo-50 text-indigo-500 flex items-center justify-center mb-4">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-8 w-8" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.6" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z" />
                    </svg>
                </div>
                <h4 class="text-lg font-bold text-slate-800">No accounts created yet</h4>
                <p class="text-sm text-slate-500 mt-1 max-w-sm">Add your bank accounts, cash wallets, savings funds, or credit cards to track balances and net worth.</p>
                <button type="button" wire:click="openCreate"
                    class="mt-5 px-5 py-3 bg-indigo-600 hover:bg-indigo-700 text-white rounded-2xl text-sm font-bold shadow-lg shadow-indigo-100 transition-all flex items-center gap-2">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor">
                        <path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd" />
                    </svg>
                    Create Your First Account
                </button>
            </div>
        @endif
    </div>

    {{-- Create / Edit Modal --}}
    @if($showModal)
        @teleport('body')
        <div class="fixed inset-0 z-[99999] flex items-center justify-center p-4 bg-slate-900/60 backdrop-blur-sm"
            role="dialog" aria-modal="true" wire:click.self="closeModal" @keydown.escape.window="$wire.closeModal()">
            <div class="bg-white rounded-3xl shadow-2xl border border-slate-100 w-full max-w-3xl overflow-hidden" style="max-height:90vh;overflow-y:auto">
                {{-- Modal Header --}}
                <div class="px-8 py-6 text-white flex justify-between items-center sticky top-0 z-10"
                    style="background: linear-gradient(to bottom right, #4f46e5, #6366f1);">
                    <div>
                        <h2 class="text-xl font-bold">{{ $isEdit ? 'Edit Account' : 'New Account' }}</h2>
                        <p class="text-indigo-100 text-xs mt-1">{{ $isEdit ? 'Update your account details and banking info.' : 'Add a general, savings, or liability account.' }}</p>
                    </div>
                    <button type="button" wire:click="closeModal" class="p-1.5 rounded-xl text-indigo-100 hover:text-white hover:bg-white/15 transition-all">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                {{-- Modal Form --}}
                <form wire:submit="save" class="p-8 space-y-5">
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-5">
                        <div class="space-y-1.5 md:col-span-2">
                            <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">
                                {{ $account_type === 'insurance' ? 'Policy / Plan Name' : 'Account Name' }} <span class="text-rose-500">*</span>
                            </label>
                            <input type="text" wire:model="name" required
                                placeholder="{{ $account_type === 'insurance' ? 'e.g. Star Health Family Floater or LIC Jeevan Anand' : 'e.g. P&S Bank Joint Account' }}"
                                class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all text-sm font-semibold text-slate-800">
                            @error('name') <span class="text-xs text-rose-500 font-semibold ml-1 block">{{ $message }}</span> @enderror
                        </div>
                        <div class="space-y-1.5">
                            <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Account Type <span class="text-rose-500">*</span></label>
                            <select wire:model.live="account_type" required
                                class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all text-sm font-semibold text-slate-800">
                                <option value="salary">Salary</option>
                                <option value="general">General</option>
                                <option value="cash">Cash / Wallet</option>
                                <option value="savings">Savings</option>
                                <option value="investment">Investment</option>
                                <option value="insurance">Insurance / Policy</option>
                                <option value="liability">Liability (Owed)</option>
                            </select>
                        </div>
                    </div>

                    {{-- Account Holders (Individual / Joint Account) --}}
                    @if($workspaceUsers->count() > 0)
                        <div class="bg-slate-50/80 border border-slate-200/80 rounded-2xl p-4 space-y-2.5">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <label class="text-xs font-bold text-slate-600 uppercase tracking-wider">
                                        {{ $account_type === 'insurance' ? 'Covered / Joint Policy Holders' : 'Account Holders (Individual or Joint)' }}
                                    </label>
                                    <p class="text-[11px] text-slate-500 mt-0.5">Select multiple family members to make this a Joint Account with shared access.</p>
                                </div>
                                @if(count($holder_ids) > 1)
                                    <span class="px-2.5 py-1 rounded-lg bg-indigo-600 text-white text-[10px] font-black uppercase tracking-wider">
                                        Joint Account ({{ count($holder_ids) }} holders)
                                    </span>
                                @else
                                    <span class="px-2.5 py-1 rounded-lg bg-slate-200/80 text-slate-600 text-[10px] font-bold uppercase tracking-wider">
                                        Individual
                                    </span>
                                @endif
                            </div>
                            <div class="flex flex-wrap gap-2 pt-1">
                                @foreach($workspaceUsers as $member)
                                    @php $isSelected = in_array((int) $member->id, array_map('intval', $holder_ids), true); @endphp
                                    <button type="button" wire:click="toggleHolder({{ $member->id }})"
                                        class="px-3.5 py-2 rounded-xl border text-xs font-bold transition-all flex items-center gap-2 {{ $isSelected ? 'bg-indigo-600 text-white border-indigo-600 shadow-sm' : 'bg-white text-slate-600 border-slate-200 hover:border-indigo-300 hover:text-indigo-700' }}">
                                        <span class="h-4 w-4 rounded-md flex items-center justify-center text-[10px] {{ $isSelected ? 'bg-white/20 text-white' : 'bg-slate-100 text-slate-400' }}">
                                            {{ $isSelected ? '✓' : '+' }}
                                        </span>
                                        <span>{{ $member->name }}</span>
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    {{-- Balance / Fund Value + Insurance Net Worth Option --}}
                    <div class="space-y-3">
                        <div class="space-y-1.5">
                            @if($isEdit)
                                <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">
                                    {{ $account_type === 'insurance' ? 'Current Fund / Surrender Value (₹) — leave 0 for Health/Term' : ($account_type === 'liability' ? 'Current Outstanding (₹)' : 'Current Balance (₹)') }} <span class="text-rose-500">*</span>
                                </label>
                                <input type="number" step="0.01" wire:model="balance" required
                                    class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all text-sm font-semibold text-slate-900 tabular-nums">
                                @error('balance') <span class="text-xs text-rose-500 font-semibold ml-1 block">{{ $message }}</span> @enderror
                            @else
                                <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">
                                    {{ $account_type === 'insurance' ? 'Current Fund / Surrender Value (₹) — leave 0 for Health/Term' : ($account_type === 'liability' ? 'Initial Outstanding (₹)' : 'Initial Balance (₹)') }} <span class="text-rose-500">*</span>
                                </label>
                                <input type="number" step="0.01" wire:model="initial_balance" required
                                    class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all text-sm font-semibold text-slate-900 tabular-nums">
                                @error('initial_balance') <span class="text-xs text-rose-500 font-semibold ml-1 block">{{ $message }}</span> @enderror
                            @endif
                        </div>

                        @if($account_type === 'insurance')
                            <label class="flex items-start gap-3 p-3.5 rounded-xl bg-teal-50/70 border border-teal-200/70 cursor-pointer">
                                <input type="checkbox" wire:model="include_in_net_worth"
                                    class="mt-0.5 rounded border-teal-300 text-teal-600 focus:ring-teal-500">
                                <div>
                                    <span class="text-xs font-bold text-teal-900 block">Include Fund Value in Dashboard Net Worth</span>
                                    <span class="text-[11px] text-teal-700/90">Keep unchecked for Health / Term policies. Turn ON for LIC / Endowment / ULIP policies that have a withdrawable fund or surrender value.</span>
                                </div>
                            </label>
                        @endif
                    </div>

                    {{-- Dynamic Details Section Based on Account Type --}}
                    <div class="border-t border-slate-100 pt-5">
                        @if(in_array($account_type, ['salary', 'general', 'savings'], true))
                            <p class="text-xs font-bold text-slate-400 uppercase tracking-wider mb-4">Bank Details (Optional)</p>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Bank Name</label>
                                    <input type="text" wire:model="bank_name" placeholder="e.g. Punjab & Sind Bank"
                                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all text-sm">
                                </div>
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Name on Bank Account</label>
                                    <input type="text" wire:model="account_holder_name" placeholder="e.g. Gaurav & Latika"
                                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all text-sm">
                                </div>
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Account Number</label>
                                    <input type="text" wire:model="account_number"
                                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all text-sm font-mono">
                                </div>
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">IFSC Code</label>
                                    <input type="text" wire:model="ifsc_code"
                                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all text-sm font-mono uppercase">
                                </div>
                                <div class="space-y-1.5 md:col-span-2">
                                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Branch Address</label>
                                    <textarea wire:model="branch_address" rows="2" placeholder="Branch address..."
                                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all text-sm resize-none"></textarea>
                                </div>
                            </div>
                        @elseif($account_type === 'insurance')
                            <p class="text-xs font-bold text-teal-600 uppercase tracking-wider mb-4">Policy Details (Optional)</p>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Insurer / Provider</label>
                                    <input type="text" wire:model="meta.provider" placeholder="e.g. Star Health, LIC, HDFC Ergo"
                                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-teal-500 focus:border-teal-500 transition-all text-sm">
                                </div>
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Policy Category</label>
                                    <select wire:model="meta.policy_type"
                                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-teal-500 focus:border-teal-500 transition-all text-sm font-semibold text-slate-800">
                                        <option value="health">Health Insurance</option>
                                        <option value="life">Life Insurance / LIC</option>
                                        <option value="term">Term Plan</option>
                                        <option value="vehicle">Vehicle Insurance</option>
                                        <option value="other">Other Policy</option>
                                    </select>
                                </div>
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Policy Number</label>
                                    <input type="text" wire:model="meta.policy_number" placeholder="e.g. P/161114/01/2026/..."
                                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-teal-500 focus:border-teal-500 transition-all text-sm font-mono">
                                </div>
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Sum Assured / Coverage (₹)</label>
                                    <input type="number" step="1" wire:model="meta.sum_assured" placeholder="e.g. 1000000"
                                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-teal-500 focus:border-teal-500 transition-all text-sm tabular-nums">
                                </div>
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Premium Amount (₹)</label>
                                    <input type="number" step="0.01" wire:model="meta.premium_amount" placeholder="e.g. 18500"
                                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-teal-500 focus:border-teal-500 transition-all text-sm tabular-nums">
                                </div>
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Premium Frequency</label>
                                    <select wire:model="meta.premium_frequency"
                                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-teal-500 focus:border-teal-500 transition-all text-sm font-semibold text-slate-800">
                                        <option value="yearly">Yearly</option>
                                        <option value="half_yearly">Half-Yearly</option>
                                        <option value="quarterly">Quarterly</option>
                                        <option value="monthly">Monthly</option>
                                        <option value="one_time">One-Time</option>
                                    </select>
                                </div>
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Next Renewal Date</label>
                                    <input type="date" wire:model="meta.renewal_date"
                                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-teal-500 focus:border-teal-500 transition-all text-sm">
                                </div>
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Maturity Date (LIC / Term)</label>
                                    <input type="date" wire:model="meta.maturity_date"
                                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-teal-500 focus:border-teal-500 transition-all text-sm">
                                </div>
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Nominee</label>
                                    <input type="text" wire:model="meta.nominee" placeholder="Nominee name"
                                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-teal-500 focus:border-teal-500 transition-all text-sm">
                                </div>
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Agent / Helpline Contact</label>
                                    <input type="text" wire:model="meta.agent_contact" placeholder="Name or phone number"
                                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-teal-500 focus:border-teal-500 transition-all text-sm">
                                </div>
                            </div>
                        @elseif($account_type === 'investment')
                            <p class="text-xs font-bold text-purple-600 uppercase tracking-wider mb-4">Investment Details (Optional)</p>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Platform / Provider</label>
                                    <input type="text" wire:model="meta.provider" placeholder="e.g. Zerodha, Groww, PPF, NPS"
                                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-purple-500 focus:border-purple-500 transition-all text-sm">
                                </div>
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Folio / Demat / PRAN No.</label>
                                    <input type="text" wire:model="meta.folio_number" placeholder="Folio or account number"
                                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-purple-500 focus:border-purple-500 transition-all text-sm font-mono">
                                </div>
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Nominee</label>
                                    <input type="text" wire:model="meta.nominee" placeholder="Nominee name"
                                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-purple-500 focus:border-purple-500 transition-all text-sm">
                                </div>
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Maturity / Lock-in Date</label>
                                    <input type="date" wire:model="meta.maturity_date"
                                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-purple-500 focus:border-purple-500 transition-all text-sm">
                                </div>
                            </div>
                        @elseif($account_type === 'liability')
                            <p class="text-xs font-bold text-rose-600 uppercase tracking-wider mb-4">Loan / Credit Card Details (Optional)</p>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Lender / Card Issuer</label>
                                    <input type="text" wire:model="meta.lender" placeholder="e.g. HDFC Bank, SBI Cards"
                                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-rose-500 focus:border-rose-500 transition-all text-sm">
                                </div>
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Loan / Card Number</label>
                                    <input type="text" wire:model="meta.loan_or_card_number" placeholder="e.g. Ending 4321 or Loan ID"
                                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-rose-500 focus:border-rose-500 transition-all text-sm font-mono">
                                </div>
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Interest Rate (%)</label>
                                    <input type="text" wire:model="meta.interest_rate" placeholder="e.g. 8.75"
                                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-rose-500 focus:border-rose-500 transition-all text-sm">
                                </div>
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">EMI / Billing Due Day</label>
                                    <input type="text" wire:model="meta.due_day" placeholder="e.g. 5th of every month"
                                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-rose-500 focus:border-rose-500 transition-all text-sm">
                                </div>
                            </div>
                        @elseif($account_type === 'cash')
                            <p class="text-xs font-bold text-amber-600 uppercase tracking-wider mb-4">Cash / Wallet Details (Optional)</p>
                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Wallet / Storage Location</label>
                                <input type="text" wire:model="meta.location" placeholder="e.g. Home Safe, Personal Wallet, Cash Envelope"
                                    class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-amber-500 focus:border-amber-500 transition-all text-sm">
                            </div>
                        @endif

                        <div class="space-y-1.5 mt-5">
                            <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Remarks</label>
                            <textarea wire:model="remarks" rows="2" placeholder="Optional notes (e.g. Hospital cashless card ID, auto-debit info, lock-in period)..."
                                class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all text-sm resize-none"></textarea>
                            @error('remarks') <span class="text-xs text-rose-500 font-semibold ml-1 block">{{ $message }}</span> @enderror
                        </div>
                    </div>

                    <div class="flex gap-3 pt-2">
                        <button type="button" wire:click="closeModal"
                            class="px-6 py-3.5 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-xl font-bold transition-all text-sm">
                            Cancel
                        </button>
                        <button type="submit" wire:loading.attr="disabled"
                            class="flex-1 py-3.5 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl font-bold transition-all shadow-lg shadow-indigo-100 text-sm disabled:opacity-60">
                            <span wire:loading.remove wire:target="save">{{ $isEdit ? 'Update Account' : 'Create Account' }}</span>
                            <span wire:loading wire:target="save">Saving...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
        @endteleport
    @endif

    {{-- Delete Confirmation Modal --}}
    @if($confirmingDeletionId)
        @teleport('body')
        <div class="fixed inset-0 z-[99999] flex items-center justify-center p-4 bg-slate-900/60 backdrop-blur-sm"
            role="dialog" aria-modal="true" wire:click.self="cancelDelete" @keydown.escape.window="$wire.cancelDelete()">
            <div class="bg-white rounded-3xl shadow-2xl border border-slate-100 max-w-sm w-full p-7 space-y-5">
                <div class="h-14 w-14 flex items-center justify-center mx-auto rounded-2xl bg-rose-50 text-rose-600">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                    </svg>
                </div>
                <div class="text-center">
                    <h3 class="text-xl font-bold text-slate-900">Delete Account?</h3>
                    <p class="text-sm text-slate-500 mt-2 leading-relaxed">
                        @if($deletingAccount)
                            Remove <span class="font-bold text-slate-800">{{ $deletingAccount->name }}</span>? All associated history for this account will be archived.
                        @else
                            This action is permanent. All history for this account will be removed.
                        @endif
                    </p>
                </div>
                <div class="flex gap-3 pt-1">
                    <button type="button" wire:click="cancelDelete"
                        class="flex-1 py-3 bg-slate-100 text-slate-700 rounded-xl font-bold hover:bg-slate-200 transition-all">Cancel</button>
                    <button type="button" wire:click="deleteAccount"
                        class="flex-1 py-3 bg-rose-600 text-white rounded-xl font-bold hover:bg-rose-700 transition-all shadow-md shadow-rose-100">Delete</button>
                </div>
            </div>
        </div>
        @endteleport
    @endif

    {{-- Reconcile & Sync Ledger Modal --}}
    @if($reconcilingAccountId && $reconcilingAccount && $reconcileSummary)
        @php
            $recIsLiability = (bool) $reconcileSummary['is_liability'];
            $recUnnatiBalance = (float) $reconcileSummary['balance_as_of_date'];
            $recActualInput = is_numeric($reconcileActualBalance) ? round((float) $reconcileActualBalance, 2) : null;
            $recDiff = $recActualInput !== null ? round($recActualInput - $recUnnatiBalance, 2) : null;
            $recIsMatched = $recDiff !== null && abs($recDiff) < 0.01;
            $recProjectedOpening = $recActualInput !== null
                ? round($recActualInput - (float) $reconcileSummary['net_transactions_up_to_date'], 2)
                : null;
            $recAdjustmentDirection = null;
            if ($recDiff !== null && !$recIsMatched) {
                if ($recIsLiability) {
                    $recAdjustmentDirection = $recDiff > 0 ? 'Debit (increases owed balance)' : 'Credit (reduces owed balance)';
                } else {
                    $recAdjustmentDirection = $recDiff > 0 ? 'Credit (+₹' . number_format(abs($recDiff), 2) . ')' : 'Debit (-₹' . number_format(abs($recDiff), 2) . ')';
                }
            }
            $recOutOfSync = (int) $reconcileSummary['out_of_sync_rows'];
            $recLedgerDrift = (float) $reconcileSummary['ledger_drift'];
            $recHasDrift = abs($recLedgerDrift) >= 0.01;
        @endphp
        @teleport('body')
        <div class="fixed inset-0 z-[99999] flex items-center justify-center p-4 bg-slate-900/60 backdrop-blur-sm"
            role="dialog" aria-modal="true" wire:click.self="closeReconcile" @keydown.escape.window="$wire.closeReconcile()">
            <div class="bg-white rounded-3xl shadow-2xl border border-slate-100 w-full max-w-2xl overflow-hidden" style="max-height:90vh;overflow-y:auto">
                {{-- Header --}}
                <div class="px-7 py-5 text-white flex justify-between items-center sticky top-0 z-10"
                    style="background: linear-gradient(to bottom right, #0f766e, #0d9488);">
                    <div>
                        <div class="flex items-center gap-2">
                            <h2 class="text-lg font-bold">Reconcile &amp; Sync Ledger</h2>
                            <span class="px-2 py-0.5 rounded-lg bg-white/20 text-[10px] font-black uppercase tracking-wider">
                                {{ $reconcilingAccount->name }}
                            </span>
                        </div>
                        <p class="text-teal-100 text-xs mt-1">
                            Align UNNATI with your real bank balance and keep every Balance After row chronologically accurate.
                        </p>
                    </div>
                    <button type="button" wire:click="closeReconcile" class="p-1.5 rounded-xl text-teal-100 hover:text-white hover:bg-white/15 transition-all cursor-pointer">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <form wire:submit="submitReconcile" class="p-7 space-y-5">
                    {{-- Ledger Health Card --}}
                    <div class="rounded-2xl border border-slate-200/80 bg-slate-50/70 p-4 space-y-3">
                        <div class="grid grid-cols-3 gap-3">
                            <div class="bg-white rounded-xl p-3 border border-slate-100">
                                <p class="text-[10px] font-black uppercase tracking-wider text-slate-400">Opening Balance</p>
                                <p class="text-sm font-black text-slate-800 tabular-nums mt-1">
                                    ₹{{ number_format((float) $reconcileSummary['initial_balance'], 2) }}
                                </p>
                            </div>
                            <div class="bg-white rounded-xl p-3 border border-slate-100">
                                <p class="text-[10px] font-black uppercase tracking-wider text-slate-400">Net Txns ({{ $reconcileSummary['transactions_count'] }})</p>
                                <p class="text-sm font-black tabular-nums mt-1 {{ $reconcileSummary['net_transactions_all'] >= 0 ? 'text-emerald-600' : 'text-rose-600' }}">
                                    {{ $reconcileSummary['net_transactions_all'] >= 0 ? '+' : '-' }}₹{{ number_format(abs((float) $reconcileSummary['net_transactions_all']), 2) }}
                                </p>
                            </div>
                            <div class="bg-white rounded-xl p-3 border border-teal-100">
                                <p class="text-[10px] font-black uppercase tracking-wider text-teal-600">
                                    UNNATI ({{ \Carbon\Carbon::parse($reconcileDate ?: now()->toDateString())->format('d M Y') }})
                                </p>
                                <p class="text-sm font-black text-slate-900 tabular-nums mt-1">
                                    ₹{{ number_format($recUnnatiBalance, 2) }}
                                </p>
                            </div>
                        </div>

                        @if($recOutOfSync > 0 || $recHasDrift)
                            <div class="rounded-xl bg-amber-50 border border-amber-200/80 p-3 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                <div class="text-xs text-amber-800 space-y-0.5">
                                    @if($recOutOfSync > 0)
                                        <p class="font-bold">{{ $recOutOfSync }} {{ Str::plural('transaction', $recOutOfSync) }} {{ $recOutOfSync === 1 ? 'has' : 'have' }} an out-of-order Balance After value.</p>
                                    @endif
                                    @if($recHasDrift)
                                        <p class="text-amber-700">
                                            Stored balance (₹{{ number_format((float) $reconcileSummary['stored_balance'], 2) }}) differs from Opening + Txns (₹{{ number_format((float) $reconcileSummary['expected_from_initial'], 2) }}) by ₹{{ number_format(abs($recLedgerDrift), 2) }}.
                                        </p>
                                    @endif
                                </div>
                                <div class="flex flex-wrap items-center gap-2 shrink-0">
                                    @if($recOutOfSync > 0)
                                        <button type="button" wire:click="recalculateSingleAccount(false)"
                                            class="px-3 py-1.5 bg-amber-600 hover:bg-amber-700 text-white rounded-xl text-[11px] font-bold transition-all cursor-pointer">
                                            Fix Balance After
                                        </button>
                                    @endif
                                    @if($recHasDrift)
                                        <button type="button" wire:click="recalculateSingleAccount(true)"
                                            class="px-3 py-1.5 bg-white hover:bg-amber-100 text-amber-800 border border-amber-300 rounded-xl text-[11px] font-bold transition-all cursor-pointer"
                                            title="Reset current balance to Opening Balance + all transactions">
                                            Rebuild from Opening
                                        </button>
                                    @endif
                                </div>
                            </div>
                        @else
                            <div class="flex items-center justify-between text-xs text-emerald-700 px-1">
                                <span class="flex items-center gap-1.5 font-semibold">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 text-emerald-500" viewBox="0 0 20 20" fill="currentColor">
                                        <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd" />
                                    </svg>
                                    All chronological running balances are in sync
                                </span>
                                @if($reconcilingAccount->last_reconciled_at)
                                    <span class="text-[11px] text-slate-400 font-semibold">
                                        Last reconciled {{ $reconcilingAccount->last_reconciled_at->format('d M Y, h:i A') }}
                                    </span>
                                @endif
                            </div>
                        @endif
                    </div>

                    {{-- Bank Balance Input & Statement Date --}}
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div class="space-y-1.5">
                            <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">
                                {{ $recIsLiability ? 'Actual Owed Balance (₹)' : 'Actual Bank Balance (₹)' }} *
                            </label>
                            <input type="number" step="0.01" wire:model.live.debounce.200ms="reconcileActualBalance"
                                placeholder="e.g. 24510.00"
                                class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-2xl text-base font-black text-slate-900 tabular-nums focus:bg-white focus:ring-4 focus:ring-teal-50 focus:border-teal-500 transition-all">
                            @error('reconcileActualBalance') <span class="text-rose-500 text-xs font-bold ml-1">{{ $message }}</span> @enderror
                        </div>

                        <div class="space-y-1.5">
                            <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">
                                Statement / As-of Date *
                            </label>
                            <input type="date" wire:model.live="reconcileDate"
                                class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-2xl text-sm font-bold text-slate-800 focus:bg-white focus:ring-4 focus:ring-teal-50 focus:border-teal-500 transition-all">
                            @error('reconcileDate') <span class="text-rose-500 text-xs font-bold ml-1">{{ $message }}</span> @enderror
                        </div>
                    </div>

                    {{-- Live Difference Preview --}}
                    @if($recDiff !== null)
                        @if($recIsMatched)
                            <div class="rounded-2xl bg-emerald-50 border border-emerald-200 p-4 flex items-center gap-3">
                                <div class="h-9 w-9 rounded-xl bg-emerald-500 text-white flex items-center justify-center shrink-0">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                                        <path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd" />
                                    </svg>
                                </div>
                                <div>
                                    <p class="text-sm font-black text-emerald-800">Balances Match Exactly (₹0.00 difference)</p>
                                    <p class="text-xs text-emerald-700 mt-0.5">No adjustment entry needed — click below to stamp this account as reconciled.</p>
                                </div>
                            </div>
                        @else
                            <div class="rounded-2xl bg-indigo-50/80 border border-indigo-200 p-4 space-y-1.5">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="text-xs font-black uppercase tracking-wider text-indigo-700">Difference to Align</span>
                                    <span class="text-base font-black tabular-nums {{ $recDiff > 0 ? 'text-emerald-700' : 'text-rose-600' }}">
                                        {{ $recDiff > 0 ? '+' : '-' }}₹{{ number_format(abs($recDiff), 2) }}
                                    </span>
                                </div>
                                <p class="text-xs text-indigo-800">
                                    @if($reconcileMode === 'opening_balance')
                                        Will update <strong>Opening Balance</strong> from ₹{{ number_format((float) $reconcileSummary['initial_balance'], 2) }} to <strong>₹{{ number_format((float) $recProjectedOpening, 2) }}</strong> (no transaction added) and recalculate all running balances.
                                    @else
                                        Will post a <strong>{{ $recAdjustmentDirection }}</strong> Balance Adjustment on <strong>{{ \Carbon\Carbon::parse($reconcileDate)->format('d M Y') }}</strong> and recalculate subsequent running balances.
                                    @endif
                                </p>
                            </div>

                            {{-- Alignment Strategy Selector --}}
                            <div class="space-y-2">
                                <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">How should UNNATI align this difference?</label>
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    <button type="button" wire:click="$set('reconcileMode', 'adjustment')"
                                        class="text-left p-3.5 rounded-2xl border-2 transition-all cursor-pointer {{ $reconcileMode === 'adjustment' ? 'border-teal-500 bg-teal-50/50 shadow-xs' : 'border-slate-200 bg-white hover:border-slate-300' }}">
                                        <div class="flex items-center justify-between">
                                            <span class="text-xs font-black text-slate-900">Balance Adjustment Entry</span>
                                            <span class="px-1.5 py-0.5 rounded bg-teal-100 text-teal-700 text-[9px] font-black uppercase">Recommended</span>
                                        </div>
                                        <p class="text-[11px] text-slate-500 mt-1">Logs a clear adjustment on the selected date for missing past entries.</p>
                                    </button>
                                    <button type="button" wire:click="$set('reconcileMode', 'opening_balance')"
                                        class="text-left p-3.5 rounded-2xl border-2 transition-all cursor-pointer {{ $reconcileMode === 'opening_balance' ? 'border-teal-500 bg-teal-50/50 shadow-xs' : 'border-slate-200 bg-white hover:border-slate-300' }}">
                                        <span class="text-xs font-black text-slate-900 block">Adjust Opening Balance</span>
                                        <p class="text-[11px] text-slate-500 mt-1">Updates initial balance without adding a transaction (best for pre-tracking gaps).</p>
                                    </button>
                                </div>
                            </div>

                            @if($reconcileMode === 'adjustment')
                                <div class="space-y-3 pt-1">
                                    <div class="space-y-1.5">
                                        <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Adjustment Description</label>
                                        <input type="text" wire:model="reconcileDescription"
                                            placeholder="Balance Reconciliation Adjustment"
                                            class="w-full px-4 py-2.5 bg-slate-50 border border-slate-200 rounded-2xl text-sm font-semibold text-slate-800 focus:bg-white focus:ring-4 focus:ring-teal-50 focus:border-teal-500 transition-all">
                                        @error('reconcileDescription') <span class="text-rose-500 text-xs font-bold ml-1">{{ $message }}</span> @enderror
                                    </div>

                                    <label class="flex items-start gap-3 p-3.5 rounded-2xl bg-slate-50 border border-slate-200/80 cursor-pointer hover:bg-slate-100/60 transition-colors">
                                        <input type="checkbox" wire:model="reconcileExcludeFromStats"
                                            class="mt-0.5 rounded border-slate-300 text-teal-600 focus:ring-teal-500">
                                        <div>
                                            <span class="text-xs font-bold text-slate-800 block">Exclude from Spending / Income Stats &amp; Budgets</span>
                                            <span class="text-[11px] text-slate-500 block mt-0.5">Recommended — aligns your bank balance cleanly without inflating your monthly expense or income charts.</span>
                                        </div>
                                    </label>
                                </div>
                            @endif
                        @endif
                    @endif

                    <div class="flex items-center justify-end gap-3 pt-2 border-t border-slate-100">
                        <button type="button" wire:click="closeReconcile"
                            class="px-5 py-2.5 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-xl text-sm font-bold transition-all cursor-pointer">
                            Cancel
                        </button>
                        <button type="submit"
                            class="px-6 py-2.5 bg-teal-600 hover:bg-teal-700 text-white rounded-xl text-sm font-bold shadow-md shadow-teal-100 transition-all cursor-pointer">
                            {{ $recIsMatched ? 'Mark as Reconciled' : 'Align & Reconcile' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
        @endteleport
    @endif

    {{-- Share Modal --}}
    @if($sharingAccountId && $shareAccount)
        @teleport('body')
        <div x-data="{ copying: false }" class="fixed inset-0 z-[99999] flex items-center justify-center p-4 bg-slate-900/60 backdrop-blur-sm"
            role="dialog" aria-modal="true" wire:click.self="closeShare" @keydown.escape.window="$wire.closeShare()">
            <div class="bg-white rounded-3xl shadow-2xl border border-slate-100 max-w-lg w-full overflow-hidden">
                <div class="px-6 py-5 text-white flex justify-between items-center"
                    style="background: linear-gradient(to bottom right, #4f46e5, #6366f1);">
                    <h3 class="text-lg font-bold">Share Account Details</h3>
                    <button type="button" wire:click="closeShare" class="p-1.5 rounded-xl text-indigo-100 hover:text-white hover:bg-white/15 transition-all">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <div class="p-7 space-y-5">
                    @php
                        $shareMeta = is_array($shareAccount->meta) ? $shareAccount->meta : [];
                        $shareIsInsurance = $shareAccount->account_type === 'insurance';
                    @endphp
                    @if($shareIsInsurance)
                        <div id="share-card" class="bg-gradient-to-br from-teal-600 to-emerald-700 px-6 pt-6 rounded-2xl text-white shadow-lg space-y-4 relative overflow-hidden" style="padding-bottom: 40px; min-height: 100%;">
                            <div class="absolute -top-10 -right-10 w-40 h-40 bg-white/10 rounded-full blur-2xl"></div>
                            <div class="flex justify-between items-start relative z-10">
                                <div>
                                    <p class="text-teal-100 text-xs font-bold uppercase tracking-widest">{{ $shareMeta['provider'] ?? 'Insurance Policy' }}</p>
                                    <p class="text-xl font-black">{{ $shareAccount->name }}</p>
                                </div>
                                <span class="px-2.5 py-1 rounded-lg bg-white/20 text-[10px] font-black uppercase tracking-wider">
                                    {{ $shareMeta['policy_type'] ?? 'Policy' }}
                                </span>
                            </div>
                            <div class="space-y-3 pt-2 relative z-10">
                                <div>
                                    <p class="text-teal-100 text-[10px] font-bold uppercase tracking-widest">Insured / Policy Holders</p>
                                    <p class="font-bold">{{ $shareAccount->holder_names }}</p>
                                </div>
                                <div class="grid grid-cols-2 gap-4">
                                    <div>
                                        <p class="text-teal-100 text-[10px] font-bold uppercase tracking-widest">Policy Number</p>
                                        <p class="font-mono font-bold tracking-wider">{{ $shareMeta['policy_number'] ?? 'N/A' }}</p>
                                    </div>
                                    <div>
                                        <p class="text-teal-100 text-[10px] font-bold uppercase tracking-widest">Sum Assured</p>
                                        <p class="font-bold">{{ !empty($shareMeta['sum_assured']) ? '₹' . number_format((float) $shareMeta['sum_assured'], 0) : 'N/A' }}</p>
                                    </div>
                                </div>
                                <div class="grid grid-cols-2 gap-4">
                                    <div>
                                        <p class="text-teal-100 text-[10px] font-bold uppercase tracking-widest">Renewal Date</p>
                                        <p class="text-sm font-semibold">{{ !empty($shareMeta['renewal_date']) ? \Carbon\Carbon::parse($shareMeta['renewal_date'])->format('d M Y') : 'N/A' }}</p>
                                    </div>
                                    <div>
                                        <p class="text-teal-100 text-[10px] font-bold uppercase tracking-widest">Nominee</p>
                                        <p class="text-sm font-semibold">{{ $shareMeta['nominee'] ?? 'N/A' }}</p>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="flex flex-col gap-3">
                            <button type="button"
                                @click="
                                    const text = `Policy: {{ $shareAccount->name }}\nInsurer: {{ $shareMeta['provider'] ?? 'N/A' }}\nPolicy No: {{ $shareMeta['policy_number'] ?? 'N/A' }}\nHolders: {{ $shareAccount->holder_names }}\nSum Assured: {{ !empty($shareMeta['sum_assured']) ? '₹' . number_format((float) $shareMeta['sum_assured'], 0) : 'N/A' }}\nRenewal: {{ $shareMeta['renewal_date'] ?? 'N/A' }}`;
                                    navigator.clipboard.writeText(text);
                                    copying = true;
                                    setTimeout(() => copying = false, 2000);
                                "
                                class="w-full py-3.5 rounded-2xl font-bold flex items-center justify-center gap-2.5 transition-all border-2 border-dashed border-teal-200 text-teal-700 hover:bg-teal-50 text-sm">
                                <span x-text="copying ? 'Copied to Clipboard!' : 'Copy Policy Details'"></span>
                            </button>
                            <button type="button" onclick="downloadCard()"
                                class="w-full py-3.5 bg-teal-600 text-white rounded-2xl font-bold flex items-center justify-center gap-2.5 hover:bg-teal-700 transition-all shadow-lg shadow-teal-100 text-sm">
                                Save as Image
                            </button>
                        </div>
                    @else
                        <div id="share-card" class="bg-gradient-to-br from-indigo-500 to-purple-600 px-6 pt-6 rounded-2xl text-white shadow-lg space-y-4 relative overflow-hidden" style="padding-bottom: 40px; min-height: 100%;">
                            <div class="absolute -top-10 -right-10 w-40 h-40 bg-white/10 rounded-full blur-2xl"></div>
                            <div class="absolute -bottom-10 -left-10 w-40 h-40 bg-white/10 rounded-full blur-2xl"></div>
                            <div class="flex justify-between items-start relative z-10">
                                <div>
                                    <p class="text-indigo-100 text-xs font-bold uppercase tracking-widest">Bank Name</p>
                                    <p class="text-xl font-black">{{ $shareAccount->bank_name ?? $shareAccount->name }}</p>
                                </div>
                                <div class="bg-white/20 p-2 rounded-lg backdrop-blur-sm">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z" />
                                    </svg>
                                </div>
                            </div>
                            <div class="space-y-3 pt-2 relative z-10">
                                <div>
                                    <p class="text-indigo-100 text-[10px] font-bold uppercase tracking-widest">Account Holder{{ $shareAccount->is_joint ? 's (Joint)' : '' }}</p>
                                    <p class="font-bold">{{ $shareAccount->account_holder_name ?: $shareAccount->holder_names }}</p>
                                </div>
                                <div class="grid grid-cols-2 gap-4">
                                    <div>
                                        <p class="text-indigo-100 text-[10px] font-bold uppercase tracking-widest">Account Number</p>
                                        <p class="font-mono font-bold tracking-wider">{{ $shareAccount->account_number ?? 'N/A' }}</p>
                                    </div>
                                    <div>
                                        <p class="text-indigo-100 text-[10px] font-bold uppercase tracking-widest">IFSC Code</p>
                                        <p class="font-mono font-bold tracking-wider">{{ $shareAccount->ifsc_code ?? 'N/A' }}</p>
                                    </div>
                                </div>
                                <div>
                                    <p class="text-indigo-100 text-[10px] font-bold uppercase tracking-widest">Branch</p>
                                    <p class="text-sm font-medium whitespace-nowrap overflow-hidden text-ellipsis block">{{ $shareAccount->branch_address ?? 'N/A' }}</p>
                                </div>
                            </div>
                        </div>

                        <div class="flex flex-col gap-3">
                            <button type="button"
                                @click="
                                    const text = `Bank: {{ $shareAccount->bank_name }}\nHolder: {{ $shareAccount->account_holder_name ?: $shareAccount->holder_names }}\nA/C: {{ $shareAccount->account_number }}\nIFSC: {{ $shareAccount->ifsc_code }}`;
                                    navigator.clipboard.writeText(text);
                                    copying = true;
                                    setTimeout(() => copying = false, 2000);
                                "
                                class="w-full py-3.5 rounded-2xl font-bold flex items-center justify-center gap-2.5 transition-all border-2 border-dashed border-indigo-200 text-indigo-600 hover:bg-indigo-50 text-sm">
                                <svg x-show="!copying" xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 5H6a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2v-1M8 5a2 2 0 002 2h2a2 2 0 002-2M8 5a2 2 0 012-2h2a2 2 0 012 2m0 0h2a2 2 0 012 2v3m2 4H10m0 0l3-3m-3 3l3 3" />
                                </svg>
                                <svg x-show="copying" xmlns="http://www.w3.org/2000/svg" class="h-5 w-5 text-emerald-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="display: none;">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                </svg>
                                <span x-text="copying ? 'Copied to Clipboard!' : 'Copy Text Details'"></span>
                            </button>

                            <button type="button" onclick="downloadCard()"
                                class="w-full py-3.5 bg-indigo-600 text-white rounded-2xl font-bold flex items-center justify-center gap-2.5 hover:bg-indigo-700 transition-all shadow-lg shadow-indigo-100 text-sm">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                </svg>
                                Save as Image
                            </button>
                        </div>
                    @endif
                </div>
            </div>
        </div>
        @endteleport
    @endif

    <script src="https://html2canvas.hertzen.com/dist/html2canvas.min.js"></script>
    <script>
        function downloadCard() {
            const card = document.getElementById('share-card');
            if (!card) return;
            const bounds = card.getBoundingClientRect();
            html2canvas(card, {
                scale: 2,
                backgroundColor: null,
                useCORS: true,
                width: bounds.width,
                height: bounds.height,
                windowWidth: bounds.width,
                windowHeight: bounds.height
            }).then(canvas => {
                const link = document.createElement('a');
                link.download = 'account-details.png';
                link.href = canvas.toDataURL('image/png');
                link.click();
            });
        }
    </script>
</div>
