<?php

use Livewire\Volt\Component;
use Livewire\Attributes\Url;
use App\Models\Account;
use App\Models\Transaction;
use App\Services\AccountService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

new class extends Component
{
    // Filter & View state
    public string $search = '';
    #[Url]
    public string $typeFilter = 'all'; // all | salary | general | savings | cash | investment | liability
    public string $sortBy = 'name_asc'; // name_asc | balance_desc | balance_asc
    public bool $grouped = true;

    // Modal state
    public bool $showModal = false;
    public bool $isEdit = false;

    // Form fields
    public $formAccountId = null;
    public $name;
    public $initial_balance = 0;
    public $balance = 0;
    public $account_type = 'savings';
    public $bank_name;
    public $account_holder_name;
    public $account_number;
    public $ifsc_code;
    public $branch_address;
    public $remarks;

    // Other modals
    public $sharingAccountId = null;
    public $confirmingDeletionId = null;

    public function openCreate($defaultType = null)
    {
        $this->resetValidation();
        $this->reset(['formAccountId', 'name', 'initial_balance', 'balance', 'account_type', 'bank_name', 'account_holder_name', 'account_number', 'ifsc_code', 'branch_address', 'remarks']);
        $this->account_type = in_array($defaultType, Account::TYPES, true)
            ? $defaultType
            : (in_array($this->typeFilter, Account::TYPES, true) ? $this->typeFilter : 'general');
        $this->isEdit = false;
        $this->showModal = true;
    }

    public function openEdit($id)
    {
        $account = Account::findOrFail($id);
        if ($account->user_id != Auth::id() && !Auth::user()->is_admin) {
            session()->flash('account-error', 'No permission to edit this account.');
            return;
        }
        $this->resetValidation();
        $this->formAccountId = $account->id;
        $this->name = $account->name;
        $this->balance = $account->balance;
        $this->initial_balance = $account->initial_balance ?? 0;
        $this->account_type = $this->resolveAccountType($account);
        $this->bank_name = $account->bank_name;
        $this->account_holder_name = $account->account_holder_name;
        $this->account_number = $account->account_number;
        $this->ifsc_code = $account->ifsc_code;
        $this->branch_address = $account->branch_address;
        $this->remarks = $account->remarks;
        $this->isEdit = true;
        $this->showModal = true;
    }

    public function save(AccountService $accountService)
    {
        if ($this->isEdit) {
            $this->validate([
                'name' => ['required', 'string', 'max:255', Rule::unique('accounts', 'name')->where(fn ($q) => $q->where('user_id', Auth::id()))->ignore($this->formAccountId)],
                'balance' => 'required|numeric',
                'account_type' => 'required|in:salary,general,savings,cash,investment,liability',
                'bank_name' => 'nullable|string|max:255',
                'account_holder_name' => 'nullable|string|max:255',
                'account_number' => 'nullable|string|max:255',
                'ifsc_code' => 'nullable|string|max:255',
                'branch_address' => 'nullable|string|max:500',
                'remarks' => 'nullable|string|max:1000',
            ]);
            $account = Account::findOrFail($this->formAccountId);
            $accountService->updateAccount($account, [
                'name' => $this->name,
                'balance' => $this->balance,
                'account_type' => $this->account_type,
                'bank_name' => $this->bank_name,
                'account_holder_name' => $this->account_holder_name,
                'account_number' => $this->account_number,
                'ifsc_code' => $this->ifsc_code,
                'branch_address' => $this->branch_address,
                'remarks' => $this->remarks,
            ]);
            session()->flash('account-message', 'Account updated successfully.');
        } else {
            $this->validate([
                'name' => ['required', 'string', 'max:255', Rule::unique('accounts', 'name')->where(fn ($q) => $q->where('user_id', Auth::id()))],
                'initial_balance' => 'required|numeric',
                'account_type' => 'required|in:salary,general,savings,cash,investment,liability',
                'bank_name' => 'nullable|string|max:255',
                'account_holder_name' => 'nullable|string|max:255',
                'account_number' => 'nullable|string|max:255',
                'ifsc_code' => 'nullable|string|max:255',
                'branch_address' => 'nullable|string|max:500',
                'remarks' => 'nullable|string|max:1000',
            ]);
            $accountService->createAccount([
                'name' => $this->name,
                'initial_balance' => $this->initial_balance,
                'account_type' => $this->account_type,
                'bank_name' => $this->bank_name,
                'account_holder_name' => $this->account_holder_name,
                'account_number' => $this->account_number,
                'ifsc_code' => $this->ifsc_code,
                'branch_address' => $this->branch_address,
                'remarks' => $this->remarks,
                'user_id' => Auth::id(),
            ]);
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

    public function toggleGrouped()
    {
        $this->grouped = !$this->grouped;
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

    public function with(AccountService $accountService)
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
        ];
        $typeCounts = [
            'all' => $allAccounts->count(),
            'salary' => 0,
            'general' => 0,
            'cash' => 0,
            'savings' => 0,
            'investment' => 0,
            'liability' => 0,
        ];

        foreach ($allAccounts as $acc) {
            $resolvedType = $this->resolveAccountType($acc);
            $acc->resolved_type = $resolvedType;
            $acc->tx_count = (int) ($txCounts[$acc->id] ?? 0);

            $typeTotals[$resolvedType] += (float) $acc->balance;
            $typeCounts[$resolvedType]++;
        }

        $totalLiquid = $typeTotals['salary'] + $typeTotals['general'] + $typeTotals['cash'];
        $totalWealth = $typeTotals['savings'] + $typeTotals['investment'];
        $totalAssets = $totalLiquid + $totalWealth;
        $netWorth = $totalAssets - $typeTotals['liability'];

        $searchTerm = mb_strtolower(trim($this->search));
        $filtered = $allAccounts->filter(function ($acc) use ($searchTerm) {
            if ($this->typeFilter !== 'all' && $acc->resolved_type !== $this->typeFilter) {
                return false;
            }

            if ($searchTerm !== '') {
                $haystack = mb_strtolower(implode(' ', array_filter([
                    $acc->name,
                    $acc->bank_name,
                    $acc->account_holder_name,
                    $acc->account_number,
                    $acc->ifsc_code,
                    $acc->remarks,
                    $acc->user?->name,
                ])));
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
            'liability' => $filtered->where('resolved_type', 'liability')->values(),
        ];

        $deletingAccount = $this->confirmingDeletionId
            ? $allAccounts->firstWhere('id', $this->confirmingDeletionId)
            : null;

        $shareAccount = $this->sharingAccountId
            ? ($allAccounts->firstWhere('id', $this->sharingAccountId) ?? Account::find($this->sharingAccountId))
            : null;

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
            <p class="text-slate-500 mt-1">Manage your salary, general, cash, savings, investment, and liability accounts by type</p>
        </div>

        <button type="button" wire:click="openCreate"
            class="bg-indigo-600 hover:bg-indigo-700 text-white px-5 py-3 rounded-2xl font-bold transition-all shadow-lg shadow-indigo-100 flex items-center gap-2 shrink-0 active:scale-95">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                <path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd" />
            </svg>
            New Account
        </button>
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
                    placeholder="Search account name, bank, IFSC, or holder..."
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
                            'liability' => ['label' => 'Liabilities', 'count' => $typeCounts['liability'], 'active' => 'bg-rose-600 text-white border-rose-600'],
                        ];
                    @endphp
                    @foreach($filterOptions as $key => $opt)
                        <button type="button" wire:click="$set('typeFilter', '{{ $key }}')"
                            class="px-3.5 py-2 rounded-xl text-xs font-bold border transition-all whitespace-nowrap flex items-center gap-1.5 {{ $typeFilter === $key ? $opt['active'] . ' shadow-sm' : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50 hover:text-slate-900' }}">
                            <span>{{ $opt['label'] }}</span>
                            <span class="px-1.5 py-0.5 rounded-md text-[10px] font-black {{ $typeFilter === $key ? 'bg-white/20 text-white' : 'bg-slate-100 text-slate-500' }}">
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
                    class="px-3.5 py-2 rounded-xl border text-xs font-bold transition-all whitespace-nowrap {{ $grouped ? 'bg-indigo-50 text-indigo-700 border-indigo-200' : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50' }}">
                    {{ $grouped ? 'Grouped by Type' : 'Flat Table' }}
                </button>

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
                ],
                'general' => [
                    'title' => 'General & Operating Accounts',
                    'label' => 'General',
                    'dot' => 'bg-sky-500',
                    'text' => 'text-sky-700',
                    'pill' => 'bg-sky-50 text-sky-700 border-sky-200/70',
                    'headerBg' => 'bg-sky-50/40',
                ],
                'cash' => [
                    'title' => 'Cash & Wallets',
                    'label' => 'Cash / Wallet',
                    'dot' => 'bg-amber-500',
                    'text' => 'text-amber-700',
                    'pill' => 'bg-amber-50 text-amber-700 border-amber-200/70',
                    'headerBg' => 'bg-amber-50/40',
                ],
                'savings' => [
                    'title' => 'Savings & Reserve Accounts',
                    'label' => 'Savings',
                    'dot' => 'bg-emerald-500',
                    'text' => 'text-emerald-700',
                    'pill' => 'bg-emerald-50 text-emerald-700 border-emerald-200/70',
                    'headerBg' => 'bg-emerald-50/40',
                ],
                'investment' => [
                    'title' => 'Investment Accounts',
                    'label' => 'Investment',
                    'dot' => 'bg-purple-500',
                    'text' => 'text-purple-700',
                    'pill' => 'bg-purple-50 text-purple-700 border-purple-200/70',
                    'headerBg' => 'bg-purple-50/40',
                ],
                'liability' => [
                    'title' => 'Liabilities & Owed',
                    'label' => 'Liability',
                    'dot' => 'bg-rose-500',
                    'text' => 'text-rose-700',
                    'pill' => 'bg-rose-50 text-rose-600 border-rose-200/70',
                    'headerBg' => 'bg-rose-50/40',
                ],
            ];
        @endphp

        @if($accounts->isNotEmpty())
            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse min-w-[780px]">
                    <thead>
                        <tr class="bg-slate-50/70 border-b border-slate-100">
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Account &amp; Bank</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Type</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Owner</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest text-right">Current Balance</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @if($grouped)
                            @foreach(['salary', 'general', 'cash', 'savings', 'investment', 'liability'] as $groupKey)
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
                                            $txUrl = '/transactions?accountFilter=' . $account->id;
                                        @endphp
                                        <tr wire:key="account-row-{{ $account->id }}" class="group hover:bg-slate-50/80 transition-colors">
                                            <!-- Account & Bank -->
                                            <td class="px-6 py-4">
                                                <div class="flex items-center gap-3.5">
                                                    <span class="h-3.5 w-3.5 rounded-full shrink-0 ring-4 ring-slate-100 {{ $meta['dot'] }}"></span>
                                                    <div class="min-w-0">
                                                        <div class="text-sm font-bold text-slate-900 truncate">{{ $account->name }}</div>
                                                        <div class="flex flex-wrap items-center gap-1.5 text-xs text-slate-400 mt-0.5">
                                                            @if($account->bank_name)
                                                                <span class="font-medium text-slate-500">{{ $account->bank_name }}</span>
                                                                <span>&bull;</span>
                                                            @endif
                                                            @if($maskedNum)
                                                                <span class="font-mono text-slate-500">{{ $maskedNum }}</span>
                                                                <span>&bull;</span>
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

                                            <!-- Owner -->
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                <span class="px-2.5 py-1 bg-slate-100 text-slate-600 text-xs font-bold rounded-xl border border-slate-200/70">
                                                    {{ $account->user ? strtok($account->user->name, ' ') : 'System' }}
                                                </span>
                                            </td>

                                            <!-- Current Balance -->
                                            <td class="px-6 py-4 text-right whitespace-nowrap">
                                                <div class="text-sm font-black tabular-nums {{ $isLiability ? 'text-rose-600' : ($account->balance < 0 ? 'text-rose-600' : 'text-slate-900') }}"
                                                    x-text="showBalances ? '{{ ($isLiability && $account->balance > 0) || $account->balance < 0 ? '-' : '' }}₹{{ number_format(abs($account->balance), 2) }}' : '₹ ••••'"></div>
                                                <div class="text-[11px] font-semibold text-slate-400 tabular-nums mt-0.5"
                                                    x-text="showBalances ? 'Init: ₹{{ number_format($account->initial_balance ?? 0, 2) }}' : 'Init: ₹ ••••'"></div>
                                            </td>

                                            <!-- Actions -->
                                            <td class="px-6 py-4 text-right whitespace-nowrap">
                                                <div class="inline-flex items-center justify-end gap-1">
                                                    <a href="{{ $txUrl }}"
                                                        class="p-2 text-slate-400 hover:text-slate-700 hover:bg-slate-100 rounded-xl transition-all"
                                                        title="View account transactions">
                                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
                                                        </svg>
                                                    </a>
                                                    <button type="button" wire:click="shareAccount({{ $account->id }})"
                                                        class="p-2 text-slate-400 hover:text-emerald-600 hover:bg-emerald-50 rounded-xl transition-all"
                                                        title="Share bank details">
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
                                    $txUrl = '/transactions?accountFilter=' . $account->id;
                                @endphp
                                <tr wire:key="account-flat-{{ $account->id }}" class="group hover:bg-slate-50/80 transition-colors">
                                    <td class="px-6 py-4">
                                        <div class="flex items-center gap-3.5">
                                            <span class="h-3.5 w-3.5 rounded-full shrink-0 ring-4 ring-slate-100 {{ $meta['dot'] }}"></span>
                                            <div class="min-w-0">
                                                <div class="text-sm font-bold text-slate-900 truncate">{{ $account->name }}</div>
                                                <div class="flex flex-wrap items-center gap-1.5 text-xs text-slate-400 mt-0.5">
                                                    @if($account->bank_name)
                                                        <span class="font-medium text-slate-500">{{ $account->bank_name }}</span>
                                                        <span>&bull;</span>
                                                    @endif
                                                    @if($maskedNum)
                                                        <span class="font-mono text-slate-500">{{ $maskedNum }}</span>
                                                        <span>&bull;</span>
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
                                        <span class="px-2.5 py-1 bg-slate-100 text-slate-600 text-xs font-bold rounded-xl border border-slate-200/70">
                                            {{ $account->user ? strtok($account->user->name, ' ') : 'System' }}
                                        </span>
                                    </td>
                                    <td class="px-6 py-4 text-right whitespace-nowrap">
                                        <div class="text-sm font-black tabular-nums {{ $isLiability ? 'text-rose-600' : ($account->balance < 0 ? 'text-rose-600' : 'text-slate-900') }}"
                                            x-text="showBalances ? '{{ ($isLiability && $account->balance > 0) || $account->balance < 0 ? '-' : '' }}₹{{ number_format(abs($account->balance), 2) }}' : '₹ ••••'"></div>
                                        <div class="text-[11px] font-semibold text-slate-400 tabular-nums mt-0.5"
                                            x-text="showBalances ? 'Init: ₹{{ number_format($account->initial_balance ?? 0, 2) }}' : 'Init: ₹ ••••'"></div>
                                    </td>
                                    <td class="px-6 py-4 text-right whitespace-nowrap">
                                        <div class="inline-flex items-center justify-end gap-1">
                                            <a href="{{ $txUrl }}"
                                                class="p-2 text-slate-400 hover:text-slate-700 hover:bg-slate-100 rounded-xl transition-all"
                                                title="View account transactions">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
                                                </svg>
                                            </a>
                                            <button type="button" wire:click="shareAccount({{ $account->id }})"
                                                class="p-2 text-slate-400 hover:text-emerald-600 hover:bg-emerald-50 rounded-xl transition-all"
                                                title="Share bank details">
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
                            <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Account Name <span class="text-rose-500">*</span></label>
                            <input type="text" wire:model="name" required placeholder="e.g. HDFC Savings"
                                class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all text-sm font-semibold text-slate-800">
                            @error('name') <span class="text-xs text-rose-500 font-semibold ml-1 block">{{ $message }}</span> @enderror
                        </div>
                        <div class="space-y-1.5">
                            <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Account Type <span class="text-rose-500">*</span></label>
                            <select wire:model="account_type" required
                                class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all text-sm font-semibold text-slate-800">
                                <option value="salary">Salary</option>
                                <option value="general">General</option>
                                <option value="cash">Cash / Wallet</option>
                                <option value="savings">Savings</option>
                                <option value="investment">Investment</option>
                                <option value="liability">Liability (Owed)</option>
                            </select>
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        @if($isEdit)
                            <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Current Balance (₹) <span class="text-rose-500">*</span></label>
                            <input type="number" step="0.01" wire:model="balance" required
                                class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all text-sm font-semibold text-slate-900 tabular-nums">
                            @error('balance') <span class="text-xs text-rose-500 font-semibold ml-1 block">{{ $message }}</span> @enderror
                        @else
                            <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Initial Balance (₹) <span class="text-rose-500">*</span></label>
                            <input type="number" step="0.01" wire:model="initial_balance" required
                                class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all text-sm font-semibold text-slate-900 tabular-nums">
                            @error('initial_balance') <span class="text-xs text-rose-500 font-semibold ml-1 block">{{ $message }}</span> @enderror
                        @endif
                    </div>

                    <div class="border-t border-slate-100 pt-5">
                        <p class="text-xs font-bold text-slate-400 uppercase tracking-wider mb-4">Bank Details (Optional)</p>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Bank Name</label>
                                <input type="text" wire:model="bank_name" placeholder="e.g. HDFC Bank"
                                    class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all text-sm">
                            </div>
                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Account Holder</label>
                                <input type="text" wire:model="account_holder_name" placeholder="Full name"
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
                            <div class="space-y-1.5 md:col-span-2">
                                <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Remarks</label>
                                <textarea wire:model="remarks" rows="2" placeholder="Optional notes (e.g. Nominee, auto-debit info, lock-in period, billing date)..."
                                    class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all text-sm resize-none"></textarea>
                                @error('remarks') <span class="text-xs text-rose-500 font-semibold ml-1 block">{{ $message }}</span> @enderror
                            </div>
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
                                <p class="text-indigo-100 text-[10px] font-bold uppercase tracking-widest">Account Holder</p>
                                <p class="font-bold">{{ $shareAccount->account_holder_name ?? 'N/A' }}</p>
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
                                const text = `Bank: {{ $shareAccount->bank_name }}\nHolder: {{ $shareAccount->account_holder_name }}\nA/C: {{ $shareAccount->account_number }}\nIFSC: {{ $shareAccount->ifsc_code }}`;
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
