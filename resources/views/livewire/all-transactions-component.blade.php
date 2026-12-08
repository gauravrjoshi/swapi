<?php

use Livewire\Volt\Component;
use App\Models\PersonalSubscription;
use App\Models\RecurringBill;
use App\Models\Transaction;
use Carbon\Carbon;
use Livewire\WithPagination;
use Livewire\Attributes\Url;

new class extends Component {
    use WithPagination;

    #[Url]
    public $search = '';
    #[Url]
    public $typeFilter = '';
    #[Url]
    public $userFilter = '';
    #[Url]
    public $accountFilter = '';
    #[Url]
    public $fromDate = '';
    #[Url]
    public $toDate = '';
    #[Url]
    public $tagFilter = '';
    public $confirmingTransactionDeletionId = null;
    public $selectedTransactions = [];
    public $selectAll = false;
    public $confirmingBulkDeletion = false;

    // Make Recurring Modal State
    public $showMakeRecurringModal = false;
    public $recurringTxId = null;
    public $recurringTxDate = '';
    public $recurringName = '';
    public $recurringKind = 'bill'; // subscription | bill | income
    public $recurringAmount = '';
    public $recurringFrequency = 'monthly'; // daily | weekly | monthly | yearly
    public $recurringNextDate = '';
    public $recurringIsActive = true;

    public function resetSelection()
    {
        $this->selectedTransactions = [];
        $this->selectAll = false;
    }

    public function updatingSearch()
    {
        $this->resetPage();
        $this->resetSelection();
    }

    public function updatingTypeFilter()
    {
        $this->resetPage();
        $this->resetSelection();
    }

    public function updatingUserFilter()
    {
        $this->resetPage();
        $this->resetSelection();
    }

    public function updatingAccountFilter()
    {
        $this->resetPage();
        $this->resetSelection();
    }

    public function updatingFromDate()
    {
        $this->resetPage();
        $this->resetSelection();
    }

    public function updatingToDate()
    {
        $this->resetPage();
        $this->resetSelection();
    }

    public function updatingTagFilter()
    {
        $this->resetPage();
        $this->resetSelection();
    }

    public function applyDatePreset(string $preset): void
    {
        $today = Carbon::today();

        match ($preset) {
            'today' => [
                $this->fromDate = $today->toDateString(),
                $this->toDate = $today->toDateString(),
            ],
            'yesterday' => [
                $this->fromDate = $today->copy()->subDay()->toDateString(),
                $this->toDate = $today->copy()->subDay()->toDateString(),
            ],
            'last_7' => [
                $this->fromDate = $today->copy()->subDays(6)->toDateString(),
                $this->toDate = $today->toDateString(),
            ],
            'this_month' => [
                $this->fromDate = $today->copy()->startOfMonth()->toDateString(),
                $this->toDate = $today->copy()->endOfMonth()->toDateString(),
            ],
            'last_month' => [
                $this->fromDate = $today->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(),
                $this->toDate = $today->copy()->subMonthNoOverflow()->endOfMonth()->toDateString(),
            ],
            'this_year' => [
                $this->fromDate = $today->copy()->startOfYear()->toDateString(),
                $this->toDate = $today->copy()->endOfYear()->toDateString(),
            ],
            default => [
                $this->fromDate = '',
                $this->toDate = '',
            ],
        };

        $this->resetPage();
        $this->resetSelection();
    }

    public function setSingleDate(?string $date): void
    {
        $clean = trim((string) $date);
        if ($clean === '') {
            $this->fromDate = '';
            $this->toDate = '';
        } else {
            $this->fromDate = $clean;
            $this->toDate = $clean;
        }

        $this->resetPage();
        $this->resetSelection();
    }

    public function stepDate(int $days): void
    {
        $base = $this->fromDate ?: ($this->toDate ?: Carbon::today()->toDateString());
        $next = Carbon::parse($base)->addDays($days)->toDateString();

        $this->fromDate = $next;
        $this->toDate = $next;
        $this->resetPage();
        $this->resetSelection();
    }

    public function clearDates(): void
    {
        $this->fromDate = '';
        $this->toDate = '';
        $this->resetPage();
        $this->resetSelection();
    }

    public function toggleTypeFilter(string $type): void
    {
        $current = $this->parseCsv($this->typeFilter);
        if (in_array($type, $current, true)) {
            $current = array_values(array_diff($current, [$type]));
        } else {
            $current[] = $type;
        }
        $this->typeFilter = implode(',', $current);
        $this->resetPage();
        $this->resetSelection();
    }

    public function clearTypeFilter(): void
    {
        $this->typeFilter = '';
        $this->resetPage();
        $this->resetSelection();
    }

    public function toggleAccountFilter(string $accountId): void
    {
        $current = $this->parseCsv($this->accountFilter);
        if (in_array($accountId, $current, true)) {
            $current = array_values(array_diff($current, [$accountId]));
        } else {
            $current[] = $accountId;
        }
        $this->accountFilter = implode(',', $current);
        $this->resetPage();
        $this->resetSelection();
    }

    public function clearAccountFilter(): void
    {
        $this->accountFilter = '';
        $this->resetPage();
        $this->resetSelection();
    }

    public function toggleTagFilter(string $tagName): void
    {
        $current = $this->parseTagList($this->tagFilter);
        if (in_array($tagName, $current, true)) {
            $current = array_values(array_diff($current, [$tagName]));
        } else {
            $current[] = $tagName;
        }
        $this->tagFilter = implode('||', $current);
        $this->resetPage();
        $this->resetSelection();
    }

    public function clearTagFilter(): void
    {
        $this->tagFilter = '';
        $this->resetPage();
        $this->resetSelection();
    }

    protected function parseCsv($value): array
    {
        if (is_array($value)) {
            return array_values(array_unique(array_filter(array_map('trim', $value), fn ($v) => $v !== '')));
        }
        return array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $value)), fn ($v) => $v !== '')));
    }

    protected function parseTagList($value): array
    {
        if (is_array($value)) {
            return array_values(array_unique(array_filter(array_map('trim', $value), fn ($v) => $v !== '')));
        }
        return array_values(array_unique(array_filter(array_map('trim', explode('||', (string) $value)), fn ($v) => $v !== '')));
    }

    public function resetFilters()
    {
        $this->reset(['fromDate', 'toDate', 'typeFilter', 'userFilter', 'accountFilter', 'search', 'tagFilter']);
        $this->resetSelection();
        $this->resetPage();
    }

    public function updatedSelectAll($value)
    {
        if ($value) {
            $service = app(App\Services\TransactionService::class);
            $txs = $service->getTransactions(auth()->id(), [
                'search' => $this->search,
                'type' => $this->typeFilter,
                'user_id' => $this->userFilter,
                'account_id' => $this->accountFilter,
                'from_date' => $this->fromDate,
                'to_date' => $this->toDate,
                'tag_id' => $this->tagFilter,
            ], 20);

            $this->selectedTransactions = collect($txs->items())
                ->filter(fn($tx) => $tx->canBeManagedBy(auth()->id()))
                ->pluck('id')
                ->map(fn($id) => (string)$id)
                ->toArray();
        } else {
            $this->selectedTransactions = [];
        }
    }

    public function updatedSelectedTransactions($value)
    {
        $this->selectAll = false;
    }

    public function confirmTransactionDelete($id)
    {
        $this->confirmingTransactionDeletionId = $id;
    }

    public function cancelTransactionDelete()
    {
        $this->confirmingTransactionDeletionId = null;
    }

    public function deleteTransaction(App\Services\TransactionService $service)
    {
        $transaction = Transaction::findOrFail($this->confirmingTransactionDeletionId);

        if (!$transaction->canBeManagedBy(auth()->id())) {
            $this->confirmingTransactionDeletionId = null;
            session()->flash('message', 'You do not have permission to delete this transaction.');
            return;
        }

        $service->deleteTransaction($transaction);

        $this->confirmingTransactionDeletionId = null;
        $this->selectedTransactions = array_diff($this->selectedTransactions, [$transaction->id]);
        session()->flash('message', 'Transaction deleted successfully.');
    }

    public function confirmBulkDelete()
    {
        $this->confirmingBulkDeletion = true;
    }

    public function cancelBulkDelete()
    {
        $this->confirmingBulkDeletion = false;
    }

    public function deleteSelectedTransactions(App\Services\TransactionService $service)
    {
        $count = 0;
        foreach ($this->selectedTransactions as $id) {
            $transaction = Transaction::find($id);
            if ($transaction && $transaction->canBeManagedBy(auth()->id())) {
                $service->deleteTransaction($transaction);
                $count++;
            }
        }

        $this->selectedTransactions = [];
        $this->selectAll = false;
        $this->confirmingBulkDeletion = false;
        session()->flash('message', "{$count} transactions deleted successfully.");
    }

    protected function computeUpcomingDate(string $baseDate, string $frequency): string
    {
        $today = Carbon::today();
        $date = Carbon::parse($baseDate)->startOfDay();

        $step = function (Carbon $d) use ($frequency): Carbon {
            return match ($frequency) {
                'daily' => $d->addDay(),
                'weekly' => $d->addWeek(),
                'yearly' => $d->addYearNoOverflow(),
                default => $d->addMonthNoOverflow(),
            };
        };

        // Advance at least one cycle, and keep advancing if marking an older transaction
        $date = $step($date);
        $guard = 0;
        while ($date->lt($today) && $guard < 400) {
            $date = $step($date);
            $guard++;
        }

        return $date->toDateString();
    }

    public function updatedRecurringFrequency($value)
    {
        if ($this->showMakeRecurringModal && $this->recurringTxDate) {
            $this->recurringNextDate = $this->computeUpcomingDate($this->recurringTxDate, $value);
        }
    }

    public function openMakeRecurringModal($id)
    {
        $tx = Transaction::findOrFail($id);
        if ($tx->type === 'transfer' || !$tx->canBeManagedBy(auth()->id())) {
            return;
        }

        $this->resetValidation();
        $this->recurringTxId = $tx->id;
        $this->recurringTxDate = $tx->date->format('Y-m-d');
        $this->recurringName = trim((string) ($tx->description ?: $tx->transaction_details ?: 'Recurring Item'));
        $this->recurringKind = $tx->type === 'credit' ? 'income' : 'bill';
        $this->recurringAmount = $tx->amount;
        $this->recurringFrequency = 'monthly';
        $this->recurringNextDate = $this->computeUpcomingDate($this->recurringTxDate, 'monthly');
        $this->recurringIsActive = true;
        $this->showMakeRecurringModal = true;
    }

    public function closeMakeRecurringModal()
    {
        $this->resetValidation();
        $this->showMakeRecurringModal = false;
        $this->recurringTxId = null;
    }

    public function saveMakeRecurring()
    {
        $this->validate([
            'recurringName' => 'required|string|max:255',
            'recurringKind' => 'required|in:subscription,bill,income',
            'recurringAmount' => 'required|numeric|min:0.01',
            'recurringFrequency' => 'required|in:daily,weekly,monthly,yearly',
            'recurringNextDate' => 'required|date|after_or_equal:today',
        ], [], [
            'recurringName' => 'name',
            'recurringKind' => 'type',
            'recurringAmount' => 'amount',
            'recurringFrequency' => 'cycle',
            'recurringNextDate' => 'next due date',
        ]);

        if ($this->recurringKind === 'subscription') {
            PersonalSubscription::create([
                'user_id' => auth()->id(),
                'name' => $this->recurringName,
                'amount' => $this->recurringAmount,
                'billing_cycle' => $this->recurringFrequency,
                'next_renewal_date' => $this->recurringNextDate,
                'is_active' => $this->recurringIsActive,
            ]);
        } else {
            RecurringBill::create([
                'user_id' => auth()->id(),
                'name' => $this->recurringName,
                'amount' => $this->recurringAmount,
                'type' => $this->recurringKind === 'income' ? 'income' : 'expense',
                'frequency' => $this->recurringFrequency,
                'next_due_date' => $this->recurringNextDate,
                'is_active' => $this->recurringIsActive,
            ]);
        }

        $name = $this->recurringName;
        $freq = $this->recurringFrequency;
        $this->closeMakeRecurringModal();
        session()->flash('message', "Marked \"{$name}\" as {$freq} recurring.");
    }

    public function with(App\Services\TransactionService $service)
    {
        $recurringNames = PersonalSubscription::pluck('name')
            ->concat(RecurringBill::pluck('name'))
            ->map(fn ($n) => mb_strtolower(trim((string) $n)))
            ->filter()
            ->unique()
            ->flip()
            ->all();

        $canViewAllTransactions = auth()->user()->canViewAllTransactions();

        return [
            'transactions' => $service->getTransactions(auth()->id(), [
                'search' => $this->search,
                'type' => $this->typeFilter,
                'user_id' => $canViewAllTransactions ? $this->userFilter : '',
                'account_id' => $this->accountFilter,
                'from_date' => $this->fromDate,
                'to_date' => $this->toDate,
                'tag_id' => $this->tagFilter,
            ], 20),
            'canViewAllTransactions' => $canViewAllTransactions,
            'users' => $canViewAllTransactions ? \App\Models\User::orderBy('name')->get() : collect(),
            'accounts' => \App\Models\Account::with(['user', 'holders'])->orderBy('name')->get(),
            'tags' => app(App\Services\TagService::class)->getTags(auth()->id()),
            'recurringNames' => $recurringNames,
            'selectedTypes' => $this->parseCsv($this->typeFilter),
            'selectedAccountIds' => $this->parseCsv($this->accountFilter),
            'selectedTags' => $this->parseTagList($this->tagFilter),
        ];
    }
};
?>

<div class="p-6 w-full mx-auto space-y-6" x-data="{ showNewEntryModal: false }"
    @transaction-saved.window="showNewEntryModal = false; $wire.$refresh()">
    <header class="flex justify-between items-center bg-white p-8 rounded-3xl shadow-sm border border-slate-100">
        <div>
            <h1 class="text-3xl font-bold text-slate-900 tracking-tight">All Transactions</h1>
            <p class="text-slate-500 mt-1">View and manage every financial record in the system</p>
        </div>
        @php
            $targetLogDate = $fromDate ?: $toDate;
            $targetLogDateLabel = null;
            if ($targetLogDate) {
                try {
                    $targetLogDateLabel = \Carbon\Carbon::parse($targetLogDate)->format('d M, Y');
                } catch (\Throwable $e) {
                    $targetLogDate = null;
                }
            }
        @endphp
        <div class="flex flex-wrap gap-3">
            @if(count($selectedAccountIds) === 1)
                <a href="/accounts?reconcile={{ $selectedAccountIds[0] }}"
                    class="bg-teal-50 border border-teal-200 text-teal-700 px-5 py-3 rounded-2xl font-bold hover:bg-teal-100 transition-all flex items-center gap-2 shadow-sm"
                    title="Align this account's balance with your real bank statement">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                    Reconcile
                </a>
            @endif
            <a href="{{ route('transactions.download', ['search' => $search, 'type' => $typeFilter, 'user' => $canViewAllTransactions ? $userFilter : null, 'account' => $accountFilter, 'tag' => $tagFilter, 'from' => $fromDate, 'to' => $toDate]) }}"
                class="bg-white border border-slate-200 text-slate-600 px-5 py-3 rounded-2xl font-bold hover:bg-slate-50 transition-all flex items-center gap-2 shadow-sm">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24"
                    stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                </svg>
                Download PDF
            </a>
            @if($targetLogDate && $targetLogDateLabel)
                <button type="button"
                    @click="showNewEntryModal = true; $dispatch('new-transaction', { date: '{{ $targetLogDate }}', accountId: '{{ count($selectedAccountIds) === 1 ? $selectedAccountIds[0] : '' }}' })"
                    class="bg-[#ed760e] hover:bg-[#d8690d] text-white px-5 py-3 rounded-2xl font-bold transition-all shadow-lg shadow-orange-100 flex items-center gap-2 cursor-pointer">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2"
                            d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                    </svg>
                    Log for {{ $targetLogDateLabel }}
                </button>
            @endif
            <button type="button" @click="showNewEntryModal = true; $dispatch('new-transaction')"
                class="bg-indigo-600 hover:bg-indigo-700 text-white px-6 py-3 rounded-2xl font-bold transition-all shadow-lg shadow-indigo-100 flex items-center gap-2 cursor-pointer">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                    <path fill-rule="evenodd"
                        d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z"
                        clip-rule="evenodd" />
                </svg>
                New Entry
            </button>
        </div>
    </header>

    <div class="bg-white rounded-3xl shadow-xl border border-slate-100">
        <!-- Filters Bar -->
        <div class="p-6 border-b border-slate-50 bg-slate-50/50 rounded-t-3xl flex flex-col md:flex-row gap-4 items-center">
            <div class="relative flex-1">
                <span class="absolute left-4 top-1/2 -translate-y-1/2 text-slate-400">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24"
                        stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                    </svg>
                </span>
                <input type="text" wire:model.live.debounce.300ms="search"
                    placeholder="Search by description, category or details..."
                    class="w-full pl-12 pr-4 py-3 bg-white border border-slate-200 rounded-2xl text-sm focus:ring-4 focus:ring-indigo-50 focus:border-indigo-500 transition-all font-medium">
            </div>

            <div class="flex flex-wrap gap-3 w-full md:w-auto items-center">
                @php
                    $isSingleDayFilter = $fromDate && $fromDate === $toDate;
                    $hasDateFilter = (bool) ($fromDate || $toDate);
                    $dateFilterSummary = 'All Dates';
                    if ($isSingleDayFilter) {
                        try {
                            $dateFilterSummary = \Carbon\Carbon::parse($fromDate)->format('d M, Y');
                        } catch (\Throwable $e) {
                            $dateFilterSummary = $fromDate;
                        }
                    } elseif ($fromDate && $toDate) {
                        try {
                            $dateFilterSummary = \Carbon\Carbon::parse($fromDate)->format('d M') . ' – ' . \Carbon\Carbon::parse($toDate)->format('d M, Y');
                        } catch (\Throwable $e) {
                            $dateFilterSummary = $fromDate . ' – ' . $toDate;
                        }
                    } elseif ($fromDate) {
                        try {
                            $dateFilterSummary = 'From ' . \Carbon\Carbon::parse($fromDate)->format('d M, Y');
                        } catch (\Throwable $e) {
                            $dateFilterSummary = 'From ' . $fromDate;
                        }
                    } elseif ($toDate) {
                        try {
                            $dateFilterSummary = 'Until ' . \Carbon\Carbon::parse($toDate)->format('d M, Y');
                        } catch (\Throwable $e) {
                            $dateFilterSummary = 'Until ' . $toDate;
                        }
                    }
                @endphp

                <!-- Smart Date Filter Popover + Quick Day Stepper -->
                <div class="relative flex items-center"
                    x-data="{ open: false }"
                    @click.away="open = false"
                    @keydown.escape.window="open = false">
                    <div class="inline-flex items-center rounded-2xl border transition-all bg-white {{ $hasDateFilter ? 'border-indigo-300 ring-2 ring-indigo-50' : 'border-slate-200' }}">
                        @if($isSingleDayFilter)
                            <button type="button" wire:click="stepDate(-1)"
                                class="px-2.5 py-3 text-slate-400 hover:text-indigo-600 hover:bg-indigo-50/70 rounded-l-2xl transition-colors cursor-pointer"
                                title="Previous Day">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M15 19l-7-7 7-7" />
                                </svg>
                            </button>
                        @endif

                        <button type="button" @click="open = !open"
                            class="px-4 py-3 text-sm font-bold flex items-center gap-2 cursor-pointer transition-colors {{ $hasDateFilter ? 'text-indigo-700' : 'text-slate-700 hover:text-slate-900' }} {{ $isSingleDayFilter ? '' : 'rounded-2xl' }}">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 {{ $hasDateFilter ? 'text-indigo-500' : 'text-slate-400' }}" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                            </svg>
                            <span class="whitespace-nowrap">{{ $dateFilterSummary }}</span>
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5 text-slate-400 transition-transform" :class="open ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M19 9l-7 7-7-7" />
                            </svg>
                        </button>

                        @if($isSingleDayFilter)
                            <button type="button" wire:click="stepDate(1)"
                                class="px-2.5 py-3 text-slate-400 hover:text-indigo-600 hover:bg-indigo-50/70 rounded-r-2xl transition-colors cursor-pointer"
                                title="Next Day">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M9 5l7 7-7 7" />
                                </svg>
                            </button>
                        @endif
                    </div>

                    <!-- Date Popover -->
                    <div x-show="open" x-transition
                        class="absolute left-0 md:right-0 md:left-auto top-full mt-2 w-80 sm:w-96 bg-white rounded-2xl shadow-2xl border border-slate-200 z-50 p-4 space-y-4"
                        style="display: none;">
                        <!-- Quick Presets -->
                        <div class="space-y-2">
                            <div class="flex items-center justify-between">
                                <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Quick Select</p>
                                @if($hasDateFilter)
                                    <button type="button" wire:click="clearDates" @click="open = false"
                                        class="text-[11px] font-bold text-rose-500 hover:text-rose-700 cursor-pointer">
                                        Clear
                                    </button>
                                @endif
                            </div>
                            <div class="grid grid-cols-3 gap-1.5">
                                <button type="button" wire:click="applyDatePreset('today')" @click="open = false"
                                    class="px-2.5 py-2 rounded-xl text-xs font-bold bg-slate-50 hover:bg-indigo-50 text-slate-700 hover:text-indigo-700 border border-slate-200/70 transition-all cursor-pointer">
                                    Today
                                </button>
                                <button type="button" wire:click="applyDatePreset('yesterday')" @click="open = false"
                                    class="px-2.5 py-2 rounded-xl text-xs font-bold bg-slate-50 hover:bg-indigo-50 text-slate-700 hover:text-indigo-700 border border-slate-200/70 transition-all cursor-pointer">
                                    Yesterday
                                </button>
                                <button type="button" wire:click="applyDatePreset('last_7')" @click="open = false"
                                    class="px-2.5 py-2 rounded-xl text-xs font-bold bg-slate-50 hover:bg-indigo-50 text-slate-700 hover:text-indigo-700 border border-slate-200/70 transition-all cursor-pointer">
                                    Last 7 Days
                                </button>
                                <button type="button" wire:click="applyDatePreset('this_month')" @click="open = false"
                                    class="px-2.5 py-2 rounded-xl text-xs font-bold bg-slate-50 hover:bg-indigo-50 text-slate-700 hover:text-indigo-700 border border-slate-200/70 transition-all cursor-pointer">
                                    This Month
                                </button>
                                <button type="button" wire:click="applyDatePreset('last_month')" @click="open = false"
                                    class="px-2.5 py-2 rounded-xl text-xs font-bold bg-slate-50 hover:bg-indigo-50 text-slate-700 hover:text-indigo-700 border border-slate-200/70 transition-all cursor-pointer">
                                    Last Month
                                </button>
                                <button type="button" wire:click="applyDatePreset('this_year')" @click="open = false"
                                    class="px-2.5 py-2 rounded-xl text-xs font-bold bg-slate-50 hover:bg-indigo-50 text-slate-700 hover:text-indigo-700 border border-slate-200/70 transition-all cursor-pointer">
                                    This Year
                                </button>
                            </div>
                        </div>

                        <!-- Single Specific Day Picker (1-click From=To) -->
                        <div class="pt-3 border-t border-slate-100 space-y-1.5">
                            <label class="text-[10px] font-black text-indigo-600 uppercase tracking-widest block">
                                Jump to Specific Date (Single Day)
                            </label>
                            <input type="date"
                                value="{{ $isSingleDayFilter ? $fromDate : '' }}"
                                @change="$wire.setSingleDate($event.target.value); open = false"
                                class="w-full px-3.5 py-2.5 bg-indigo-50/40 border border-indigo-200 rounded-xl text-sm font-bold text-slate-800 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none cursor-pointer">
                        </div>

                        <!-- Custom From / To Range -->
                        <div class="pt-3 border-t border-slate-100 space-y-2">
                            <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Custom Date Range</p>
                            <div class="grid grid-cols-2 gap-2.5">
                                <div class="space-y-1">
                                    <label class="text-[10px] font-bold text-slate-400 uppercase">From</label>
                                    <input type="date" wire:model.live="fromDate"
                                        class="w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold text-slate-800 focus:ring-2 focus:ring-indigo-500 outline-none cursor-pointer">
                                </div>
                                <div class="space-y-1">
                                    <label class="text-[10px] font-bold text-slate-400 uppercase">To</label>
                                    <input type="date" wire:model.live="toDate"
                                        class="w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold text-slate-800 focus:ring-2 focus:ring-indigo-500 outline-none cursor-pointer">
                                </div>
                            </div>
                        </div>

                        <div class="pt-2 flex justify-end">
                            <button type="button" @click="open = false"
                                class="px-4 py-1.5 bg-slate-900 hover:bg-slate-800 text-white rounded-xl text-xs font-bold cursor-pointer">
                                Done
                            </button>
                        </div>
                    </div>
                </div>

                @php
                    $typeOptions = [
                        ['value' => 'credit', 'label' => 'Income (Credit)', 'dot' => 'bg-emerald-500'],
                        ['value' => 'debit', 'label' => 'Expense (Debit)', 'dot' => 'bg-rose-500'],
                        ['value' => 'transfer', 'label' => 'Transfer', 'dot' => 'bg-indigo-500'],
                    ];
                    $typeLabelMap = ['credit' => 'Income (Credit)', 'debit' => 'Expense (Debit)', 'transfer' => 'Transfer'];
                    $typeTriggerLabel = empty($selectedTypes)
                        ? 'All Types'
                        : (count($selectedTypes) === 1 ? ($typeLabelMap[$selectedTypes[0]] ?? ucfirst($selectedTypes[0])) : count($selectedTypes) . ' Types');

                    $accountOptions = $accounts->map(fn ($a) => [
                        'id' => (string) $a->id,
                        'name' => (string) $a->name,
                        'bank' => (string) ($a->bank_name ?? ($a->meta['provider'] ?? '')),
                        'type' => (string) ($a->account_type ?? 'general'),
                        'is_joint' => (bool) $a->is_joint,
                    ])->values();

                    $categoryOptions = $tags->map(fn ($t) => [
                        'name' => (string) $t->name,
                        'color' => (string) ($t->color ?? '#6366f1'),
                    ])->values();

                    $selectedAccountObjs = $accounts->filter(fn ($a) => in_array((string) $a->id, $selectedAccountIds, true))->values();
                    $accountTriggerLabel = $selectedAccountObjs->isEmpty()
                        ? 'All Accounts'
                        : ($selectedAccountObjs->count() === 1 ? $selectedAccountObjs->first()->name : $selectedAccountObjs->count() . ' Accounts');

                    $selectedCategoryObj = count($selectedTags) === 1 ? $tags->firstWhere('name', $selectedTags[0]) : null;
                    $categoryTriggerLabel = empty($selectedTags)
                        ? 'All Category'
                        : (count($selectedTags) === 1 ? $selectedTags[0] : count($selectedTags) . ' Categories');
                @endphp

                <!-- Multi-Select Transaction Type Dropdown -->
                <div class="relative"
                    x-data="{ open: false }"
                    @click.away="open = false"
                    @keydown.escape.window="open = false">
                    <button type="button" @click="open = !open"
                        class="bg-white border {{ !empty($selectedTypes) ? 'border-indigo-300 ring-2 ring-indigo-50 text-indigo-700' : 'border-slate-200 text-slate-800' }} rounded-2xl px-4 py-3 text-sm font-bold hover:border-slate-300 transition-all outline-none flex items-center justify-between gap-2.5 min-w-[155px] cursor-pointer">
                        <span class="truncate">{{ $typeTriggerLabel }}</span>
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 text-slate-400 shrink-0 transition-transform" :class="{ 'rotate-180': open }" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                        </svg>
                    </button>

                    <div x-show="open" x-transition
                        style="display: none;"
                        class="absolute left-0 sm:right-0 sm:left-auto mt-2 w-56 bg-white rounded-2xl shadow-xl border border-slate-200 z-50 overflow-hidden">
                        <div class="px-3.5 py-2.5 border-b border-slate-100 bg-slate-50/60 flex items-center justify-between">
                            <span class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Select Types</span>
                            @if(!empty($selectedTypes))
                                <button type="button" wire:click="clearTypeFilter" class="text-[11px] font-bold text-rose-500 hover:text-rose-700 cursor-pointer">Clear</button>
                            @endif
                        </div>
                        <div class="p-1.5 space-y-0.5">
                            @foreach($typeOptions as $opt)
                                @php $isChecked = in_array($opt['value'], $selectedTypes, true); @endphp
                                <button type="button" wire:click="toggleTypeFilter('{{ $opt['value'] }}')"
                                    class="w-full px-3 py-2 rounded-xl text-left text-xs font-bold flex items-center justify-between gap-2 transition-colors cursor-pointer {{ $isChecked ? 'bg-indigo-50 text-indigo-700' : 'text-slate-700 hover:bg-slate-50' }}">
                                    <span class="flex items-center gap-2.5">
                                        <span class="h-4 w-4 rounded border flex items-center justify-center text-[10px] {{ $isChecked ? 'bg-indigo-600 border-indigo-600 text-white' : 'border-slate-300 bg-white' }}">
                                            @if($isChecked) ✓ @endif
                                        </span>
                                        <span class="h-2 w-2 rounded-full {{ $opt['dot'] }}"></span>
                                        <span>{{ $opt['label'] }}</span>
                                    </span>
                                </button>
                            @endforeach
                        </div>
                        <div class="px-3 py-2 border-t border-slate-100 bg-slate-50/40 flex justify-end">
                            <button type="button" @click="open = false" class="px-3 py-1 bg-slate-900 text-white rounded-lg text-[11px] font-bold cursor-pointer">Done</button>
                        </div>
                    </div>
                </div>

                @if($canViewAllTransactions)
                    <select wire:model.live="userFilter"
                        class="bg-white border border-slate-200 rounded-2xl px-4 py-3 text-sm font-bold focus:ring-4 focus:ring-indigo-50 transition-all outline-none">
                        <option value="">All Users</option>
                        @foreach($users as $user)
                            <option value="{{ $user->id }}">{{ $user->name }}</option>
                        @endforeach
                    </select>
                @endif

                <!-- Multi-Select Searchable Accounts Dropdown -->
                <div class="relative"
                    x-data="{
                        open: false,
                        query: '',
                        items: {{ \Illuminate\Support\Js::from($accountOptions) }},
                        get selectedIds() {
                            return String($wire.accountFilter || '').split(',').map(s => s.trim()).filter(Boolean);
                        },
                        isSelected(id) {
                            return this.selectedIds.includes(String(id));
                        },
                        get filtered() {
                            const q = this.query.trim().toLowerCase();
                            if (!q) return this.items;
                            return this.items.filter(i =>
                                i.name.toLowerCase().includes(q) ||
                                i.bank.toLowerCase().includes(q) ||
                                i.type.toLowerCase().includes(q) ||
                                (i.is_joint && 'joint'.includes(q))
                            );
                        }
                    }"
                    @click.away="open = false"
                    @keydown.escape.window="open = false">
                    <button type="button"
                        @click="open = !open; if (open) $nextTick(() => $refs.accSearch.focus())"
                        class="bg-white border {{ !empty($selectedAccountIds) ? 'border-indigo-300 ring-2 ring-indigo-50 text-indigo-700' : 'border-slate-200 text-slate-800' }} rounded-2xl px-4 py-3 text-sm font-bold hover:border-slate-300 transition-all outline-none flex items-center justify-between gap-2.5 min-w-[175px] cursor-pointer">
                        <span class="truncate max-w-[155px]">{{ $accountTriggerLabel }}</span>
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 text-slate-400 shrink-0 transition-transform" :class="{ 'rotate-180': open }" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                        </svg>
                    </button>

                    <div x-show="open"
                        x-transition:enter="transition ease-out duration-100"
                        x-transition:enter-start="opacity-0 scale-95"
                        x-transition:enter-end="opacity-100 scale-100"
                        x-transition:leave="transition ease-in duration-75"
                        x-transition:leave-start="opacity-100 scale-100"
                        x-transition:leave-end="opacity-0 scale-95"
                        style="display: none;"
                        class="absolute left-0 sm:right-0 sm:left-auto mt-2 w-72 bg-white rounded-2xl shadow-xl border border-slate-200 z-50 overflow-hidden">
                        <div class="p-2.5 border-b border-slate-100 bg-slate-50/60 space-y-2">
                            <div class="flex items-center justify-between px-1">
                                <span class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Select Accounts (Multi)</span>
                                @if(!empty($selectedAccountIds))
                                    <button type="button" wire:click="clearAccountFilter" class="text-[11px] font-bold text-rose-500 hover:text-rose-700 cursor-pointer">Clear ({{ count($selectedAccountIds) }})</button>
                                @endif
                            </div>
                            <div class="relative">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                </svg>
                                <input x-ref="accSearch" type="text" x-model="query"
                                    @keydown.enter.prevent="if (filtered.length > 0) $wire.toggleAccountFilter(filtered[0].id)"
                                    placeholder="Search accounts..."
                                    class="w-full pl-9 pr-3 py-2 bg-white border border-slate-200 rounded-xl text-xs font-semibold text-slate-800 focus:ring-2 focus:ring-indigo-500/30 focus:border-indigo-500 outline-none">
                            </div>
                        </div>
                        <div class="max-h-60 overflow-y-auto py-1.5 px-1.5 space-y-0.5">
                            <template x-for="acc in filtered" :key="acc.id">
                                <button type="button" @click="$wire.toggleAccountFilter(acc.id)"
                                    class="w-full px-3 py-2 rounded-xl text-left text-xs flex items-center gap-2.5 transition-colors cursor-pointer"
                                    :class="isSelected(acc.id) ? 'bg-indigo-50 text-indigo-700 font-bold' : 'text-slate-700 font-semibold hover:bg-slate-50'">
                                    <span class="h-4 w-4 rounded border flex items-center justify-center text-[10px] shrink-0"
                                        :class="isSelected(acc.id) ? 'bg-indigo-600 border-indigo-600 text-white' : 'border-slate-300 bg-white'"
                                        x-text="isSelected(acc.id) ? '✓' : ''"></span>
                                    <div class="min-w-0 flex-1">
                                        <div class="truncate" x-text="acc.name + (acc.is_joint ? ' [Joint]' : '')"></div>
                                        <div class="text-[10px] text-slate-400 uppercase tracking-wider truncate" x-text="acc.bank ? acc.bank + ' · ' + acc.type : acc.type"></div>
                                    </div>
                                </button>
                            </template>
                            <div x-show="filtered.length === 0" class="px-3.5 py-4 text-center text-xs text-slate-400 font-medium">
                                No matching accounts
                            </div>
                        </div>
                        <div class="px-3 py-2 border-t border-slate-100 bg-slate-50/40 flex justify-end">
                            <button type="button" @click="open = false" class="px-3 py-1 bg-slate-900 text-white rounded-lg text-[11px] font-bold cursor-pointer">Done</button>
                        </div>
                    </div>
                </div>

                <!-- Multi-Select Searchable Category Dropdown -->
                <div class="relative"
                    x-data="{
                        open: false,
                        query: '',
                        items: {{ \Illuminate\Support\Js::from($categoryOptions) }},
                        get selectedTags() {
                            return String($wire.tagFilter || '').split('||').map(s => s.trim()).filter(Boolean);
                        },
                        isSelected(name) {
                            return this.selectedTags.includes(String(name));
                        },
                        get filtered() {
                            const q = this.query.trim().toLowerCase();
                            if (!q) return this.items;
                            return this.items.filter(i => i.name.toLowerCase().includes(q));
                        }
                    }"
                    @click.away="open = false"
                    @keydown.escape.window="open = false">
                    <button type="button"
                        @click="open = !open; if (open) $nextTick(() => $refs.catSearch.focus())"
                        class="bg-white border {{ !empty($selectedTags) ? 'border-indigo-300 ring-2 ring-indigo-50 text-indigo-700' : 'border-slate-200 text-slate-800' }} rounded-2xl px-4 py-3 text-sm font-bold hover:border-slate-300 transition-all outline-none flex items-center justify-between gap-2.5 min-w-[175px] cursor-pointer">
                        <span class="flex items-center gap-2 truncate max-w-[155px]">
                            @if($selectedCategoryObj)
                                <span class="h-2.5 w-2.5 rounded-full shrink-0" style="background-color: {{ $selectedCategoryObj->color ?? '#6366f1' }}"></span>
                            @endif
                            <span class="truncate">{{ $categoryTriggerLabel }}</span>
                        </span>
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 text-slate-400 shrink-0 transition-transform" :class="{ 'rotate-180': open }" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                        </svg>
                    </button>

                    <div x-show="open"
                        x-transition:enter="transition ease-out duration-100"
                        x-transition:enter-start="opacity-0 scale-95"
                        x-transition:enter-end="opacity-100 scale-100"
                        x-transition:leave="transition ease-in duration-75"
                        x-transition:leave-start="opacity-100 scale-100"
                        x-transition:leave-end="opacity-0 scale-95"
                        style="display: none;"
                        class="absolute left-0 sm:right-0 sm:left-auto mt-2 w-72 bg-white rounded-2xl shadow-xl border border-slate-200 z-50 overflow-hidden">
                        <div class="p-2.5 border-b border-slate-100 bg-slate-50/60 space-y-2">
                            <div class="flex items-center justify-between px-1">
                                <span class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Select Categories (Multi)</span>
                                @if(!empty($selectedTags))
                                    <button type="button" wire:click="clearTagFilter" class="text-[11px] font-bold text-rose-500 hover:text-rose-700 cursor-pointer">Clear ({{ count($selectedTags) }})</button>
                                @endif
                            </div>
                            <div class="relative">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                </svg>
                                <input x-ref="catSearch" type="text" x-model="query"
                                    @keydown.enter.prevent="if (filtered.length > 0) $wire.toggleTagFilter(filtered[0].name)"
                                    placeholder="Search category..."
                                    class="w-full pl-9 pr-3 py-2 bg-white border border-slate-200 rounded-xl text-xs font-semibold text-slate-800 focus:ring-2 focus:ring-indigo-500/30 focus:border-indigo-500 outline-none">
                            </div>
                        </div>
                        <div class="max-h-60 overflow-y-auto py-1.5 px-1.5 space-y-0.5">
                            <template x-for="cat in filtered" :key="cat.name">
                                <button type="button" @click="$wire.toggleTagFilter(cat.name)"
                                    class="w-full px-3 py-2 rounded-xl text-left text-xs flex items-center gap-2.5 transition-colors cursor-pointer"
                                    :class="isSelected(cat.name) ? 'bg-indigo-50 text-indigo-700 font-bold' : 'text-slate-700 font-semibold hover:bg-slate-50'">
                                    <span class="h-4 w-4 rounded border flex items-center justify-center text-[10px] shrink-0"
                                        :class="isSelected(cat.name) ? 'bg-indigo-600 border-indigo-600 text-white' : 'border-slate-300 bg-white'"
                                        x-text="isSelected(cat.name) ? '✓' : ''"></span>
                                    <span class="h-2.5 w-2.5 rounded-full shrink-0" :style="'background-color: ' + cat.color"></span>
                                    <span class="truncate" x-text="cat.name"></span>
                                </button>
                            </template>
                            <div x-show="filtered.length === 0" class="px-3.5 py-4 text-center text-xs text-slate-400 font-medium">
                                No matching categories
                            </div>
                        </div>
                        <div class="px-3 py-2 border-t border-slate-100 bg-slate-50/40 flex justify-end">
                            <button type="button" @click="open = false" class="px-3 py-1 bg-slate-900 text-white rounded-lg text-[11px] font-bold cursor-pointer">Done</button>
                        </div>
                    </div>
                </div>

                @if($fromDate || $toDate || $typeFilter || $userFilter || $accountFilter || $search || $tagFilter)
                    <button wire:click="resetFilters"
                        class="px-4 py-3 bg-slate-100 text-slate-500 rounded-2xl font-bold hover:bg-slate-200 transition-all text-xs uppercase tracking-widest cursor-pointer">
                        Reset
                    </button>
                @endif
            </div>
        </div>

        @if(count($selectedTypes) > 1 || count($selectedAccountIds) > 1 || count($selectedTags) > 1)
            <div class="px-6 py-3 border-b border-slate-100 bg-indigo-50/30 flex flex-wrap items-center gap-2">
                <span class="text-[10px] font-black text-slate-400 uppercase tracking-widest mr-1">Active Filters:</span>
                @foreach($selectedTypes as $st)
                    <button type="button" wire:click="toggleTypeFilter('{{ $st }}')"
                        class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-white border border-indigo-200 text-indigo-700 text-xs font-bold hover:bg-rose-50 hover:text-rose-600 hover:border-rose-200 transition-colors cursor-pointer">
                        <span>{{ $typeLabelMap[$st] ?? ucfirst($st) }}</span>
                        <span class="text-slate-400">&times;</span>
                    </button>
                @endforeach
                @foreach($selectedAccountObjs as $sAcc)
                    <button type="button" wire:click="toggleAccountFilter('{{ $sAcc->id }}')"
                        class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-white border border-sky-200 text-sky-700 text-xs font-bold hover:bg-rose-50 hover:text-rose-600 hover:border-rose-200 transition-colors cursor-pointer">
                        <span>{{ $sAcc->name }}</span>
                        <span class="text-slate-400">&times;</span>
                    </button>
                @endforeach
                @foreach($selectedTags as $sTag)
                    <button type="button" wire:click="toggleTagFilter('{{ addslashes($sTag) }}')"
                        class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-white border border-purple-200 text-purple-700 text-xs font-bold hover:bg-rose-50 hover:text-rose-600 hover:border-rose-200 transition-colors cursor-pointer">
                        <span>{{ $sTag }}</span>
                        <span class="text-slate-400">&times;</span>
                    </button>
                @endforeach
            </div>
        @endif


        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse">
                <thead>
                    <tr class="bg-slate-50/50 border-b border-slate-100">
                        <th class="px-6 py-4 w-12 text-left">
                            <input type="checkbox" wire:model.live="selectAll"
                                class="rounded border-slate-200 text-indigo-600 focus:ring-4 focus:ring-indigo-50 focus:border-indigo-500 h-4 w-4 transition-all cursor-pointer">
                        </th>
                        <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Date &amp; Time</th>
                        <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">
                            Description</th>
                        <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Category
                        </th>
                        <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Account
                        </th>
                        <th
                            class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest text-right">
                            Amount</th>
                        <th
                            class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest text-right">
                            Balance After</th>
                        <th
                            class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest text-right">
                            Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-50">
                    @forelse($transactions as $tx)
                        <tr class="group hover:bg-slate-50/80 transition-all">
                            <td class="px-6 py-5 whitespace-nowrap w-12">
                                @if($tx->canBeManagedBy(auth()->id()))
                                    <input type="checkbox" wire:model.live="selectedTransactions" value="{{ $tx->id }}"
                                        class="rounded border-slate-200 text-indigo-600 focus:ring-4 focus:ring-indigo-50 focus:border-indigo-500 h-4 w-4 transition-all cursor-pointer">
                                @else
                                    <div class="h-4 w-4 bg-slate-100 rounded border border-slate-200 cursor-not-allowed"
                                        title="{{ $tx->isReceivedTransferLeg() ? 'Read-only: Credited transfer — edit or delete from the sender\'s debit entry' : 'Read-only: You do not own this account' }}"></div>
                                @endif
                            </td>
                            <td class="px-6 py-5 whitespace-nowrap">
                                @php
                                    $formattedTime = null;
                                    if (!empty($tx->time)) {
                                        try {
                                            $formattedTime = \Carbon\Carbon::parse($tx->time)->format('h:i A');
                                        } catch (\Throwable $e) {
                                            $formattedTime = $tx->time;
                                        }
                                    }
                                @endphp
                                <p class="text-sm font-bold text-slate-900">{{ $tx->date->format('d M, Y') }}</p>
                                <p class="text-[10px] text-slate-400 font-medium uppercase mt-0.5 flex items-center gap-1.5">
                                    @if($formattedTime)
                                        <span class="font-bold text-slate-500">{{ $formattedTime }}</span>
                                        <span>&bull;</span>
                                    @endif
                                    <span>{{ $tx->user?->name ?? 'System' }}</span>
                                </p>
                            </td>
                            <td class="px-6 py-5">
                                @php
                                    $txLabel = $tx->description ?? ($tx->transaction_details ?? 'Unspecified');
                                    $isTrackedRecurring = $tx->type !== 'transfer' && isset($recurringNames[mb_strtolower(trim((string) $txLabel))]);
                                @endphp
                                <div class="flex flex-wrap items-center gap-2">
                                    <p class="text-sm font-bold text-slate-800">
                                        {{ $txLabel }}
                                    </p>
                                    @if($tx->is_reconciliation)
                                        <span
                                            class="inline-flex items-center gap-1 px-2 py-0.5 rounded-lg bg-teal-50 text-teal-700 border border-teal-200/70 text-[10px] font-black uppercase tracking-wider shrink-0"
                                            title="{{ $tx->exclude_from_stats ? 'Balance reconciliation adjustment (excluded from monthly stats & budgets)' : 'Balance reconciliation adjustment' }}">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-3 w-3" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                            </svg>
                                            Reconciled
                                        </span>
                                    @endif
                                    @if($tx->exclude_from_stats)
                                        <span
                                            class="inline-flex items-center px-2 py-0.5 rounded-lg bg-slate-100 text-slate-500 border border-slate-200/70 text-[10px] font-bold shrink-0"
                                            title="Excluded from Dashboard Expense/Income charts and Budgets">
                                            Excluded from stats
                                        </span>
                                    @endif
                                    @if($isTrackedRecurring)
                                        <a href="/recurring"
                                            class="inline-flex items-center gap-1 px-2 py-0.5 rounded-lg bg-purple-50 text-purple-600 hover:bg-purple-600 hover:text-white border border-purple-200/60 transition-all text-[10px] font-black uppercase tracking-wider shrink-0"
                                            title="Tracked in Recurring">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-3 w-3" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                                            </svg>
                                            Recurring
                                        </a>
                                    @endif
                                    @if($tx->hasMedia('receipt'))
                                        <a href="{{ route('transactions.receipt', $tx->id) }}" target="_blank"
                                            class="inline-flex items-center gap-1 px-2 py-0.5 rounded-lg bg-orange-50 text-[#ed760e] hover:bg-[#ed760e] hover:text-white border border-orange-200/60 transition-all text-[10px] font-black uppercase tracking-wider shrink-0 shadow-2xs"
                                            title="View attached receipt / invoice">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5" fill="none"
                                                viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2"
                                                    d="M15.172 7l-6.586 6.586a2 2 0 102.828 2.828l6.414-6.586a4 4 0 00-5.656-5.656l-6.415 6.585a6 6 0 108.486 8.486L20.5 13" />
                                            </svg>
                                            Receipt
                                        </a>
                                    @endif
                                </div>
                            </td>
                            <td class="px-6 py-5">
                                @if($tx->splits->isNotEmpty())
                                    @php
                                        $selectedTagsLower = array_map('mb_strtolower', $selectedTags);
                                        $hasMatchingSplit = !empty($selectedTagsLower) && $tx->splits->contains(
                                            fn ($s) => in_array(mb_strtolower((string) $s->tag), $selectedTagsLower, true)
                                        );
                                        $splitTooltip = $tx->splits->map(fn ($s) => ($s->tag ?: 'Uncategorized') . ': ₹' . number_format((float) $s->amount, 2))->implode(' · ');
                                    @endphp
                                    <div x-data="{ open: {{ $hasMatchingSplit ? 'true' : 'false' }} }" class="space-y-1.5">
                                        <button type="button" @click="open = !open" title="{{ $splitTooltip }}"
                                            class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-[10px] font-black uppercase tracking-tight bg-purple-50 hover:bg-purple-100 text-purple-700 border border-purple-200/70 transition-colors cursor-pointer">
                                            <span>Split ({{ $tx->splits->count() }})</span>
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-3 w-3 transition-transform" :class="open ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M19 9l-7 7-7-7" />
                                            </svg>
                                        </button>
                                        <div x-show="open" x-transition class="space-y-1 pt-0.5" style="display: none;">
                                            @foreach($tx->splits as $split)
                                                @php
                                                    $isHighlighted = !empty($selectedTagsLower) && in_array(mb_strtolower((string) $split->tag), $selectedTagsLower, true);
                                                @endphp
                                                <div class="flex items-center justify-between gap-2 text-[11px] px-2 py-1 rounded-lg border {{ $isHighlighted ? 'bg-indigo-50 border-indigo-200 text-indigo-800 font-bold' : 'bg-slate-50 border-slate-200/60 text-slate-600 font-semibold' }}">
                                                    <span class="truncate max-w-[140px]" title="{{ $split->note ? ($split->tag . ' — ' . $split->note) : $split->tag }}">
                                                        {{ $split->tag ?: 'Uncategorized' }}
                                                        @if($split->note)
                                                            <span class="text-[10px] text-slate-400 font-normal">({{ $split->note }})</span>
                                                        @endif
                                                    </span>
                                                    <span class="tabular-nums shrink-0 font-bold">₹{{ number_format((float) $split->amount, 2) }}</span>
                                                </div>
                                            @endforeach
                                        </div>
                                    </div>
                                @elseif($tx->tag)
                                    <span
                                        class="inline-flex items-center px-2.5 py-1 rounded-lg text-[10px] font-black uppercase tracking-tight bg-indigo-50 text-indigo-600">
                                        {{ $tx->tag }}
                                    </span>
                                @else
                                    <span class="text-slate-300 text-xs">-</span>
                                @endif
                            </td>
                            <td class="px-6 py-5">
                                @php
                                    $hasLinkedTransferAccounts = $tx->from_account_id && $tx->to_account_id && $tx->fromAccount && $tx->toAccount;
                                    $isLegacyFamilyTransfer = !$hasLinkedTransferAccounts && $tx->other_transaction_details && str_starts_with((string) $tx->ref_no, 'trf_');
                                @endphp
                                <div class="flex items-start gap-2">
                                    <div
                                        class="h-2 w-2 rounded-full mt-1 shrink-0 {{ $tx->type === 'credit' ? 'bg-emerald-500' : ($tx->type === 'debit' ? 'bg-rose-500' : 'bg-indigo-500') }}">
                                    </div>
                                    <div class="min-w-0">
                                        <span class="text-xs font-bold text-slate-600 block">
                                            @if($tx->type === 'transfer' || $hasLinkedTransferAccounts)
                                                {{ $tx->fromAccount?->name }} &rarr; {{ $tx->toAccount?->name }}
                                            @elseif($isLegacyFamilyTransfer)
                                                @if($tx->type === 'credit')
                                                    {{ $tx->other_transaction_details }} &rarr; {{ $tx->mainAccount?->name ?? 'Default' }}
                                                @else
                                                    {{ $tx->mainAccount?->name ?? 'Default' }} &rarr; {{ $tx->other_transaction_details }}
                                                @endif
                                            @else
                                                {{ $tx->mainAccount?->name ?? 'Default' }}
                                            @endif
                                        </span>
                                        @if($hasLinkedTransferAccounts && $tx->type !== 'transfer')
                                            <span class="text-[10px] font-semibold text-indigo-500 block mt-0.5">
                                                @if($tx->type === 'credit')
                                                    From {{ $tx->fromAccount->holder_names }}
                                                @else
                                                    To {{ $tx->toAccount->holder_names }}
                                                @endif
                                            </span>
                                        @elseif($isLegacyFamilyTransfer)
                                            <span class="text-[10px] font-semibold text-indigo-500 block mt-0.5">
                                                Family Transfer
                                            </span>
                                        @endif
                                    </div>
                                </div>
                            </td>
                            <td class="px-6 py-5 text-right whitespace-nowrap">
                                <span
                                    class="text-sm font-black 
                                                                    {{ $tx->type === 'credit' ? 'text-emerald-600' : '' }}
                                                                    {{ $tx->type === 'debit' ? 'text-rose-600' : '' }}
                                                                    {{ $tx->type === 'transfer' ? 'text-indigo-600' : '' }}">
                                    {{ $tx->type === 'debit' ? '-' : '' }}₹{{ number_format($tx->amount, 2) }}
                                </span>
                            </td>
                            <td class="px-6 py-5 text-right whitespace-nowrap">
                                @if($tx->type === 'transfer')
                                    <div class="flex flex-col items-end gap-1">
                                        <div class="flex items-center gap-1.5">
                                            <span class="text-[9px] font-bold text-slate-400 uppercase">Src:</span>
                                            <span
                                                class="text-xs font-black text-slate-600">₹{{ number_format($tx->from_account_running_balance ?? 0, 2) }}</span>
                                        </div>
                                        <div class="flex items-center gap-1.5">
                                            <span class="text-[9px] font-bold text-slate-400 uppercase">Dst:</span>
                                            <span
                                                class="text-xs font-black text-slate-600">₹{{ number_format($tx->to_account_running_balance ?? 0, 2) }}</span>
                                        </div>
                                    </div>
                                @else
                                    <span class="text-sm font-black text-slate-600">
                                        ₹{{ number_format($tx->running_balance ?? 0, 2) }}
                                    </span>
                                @endif
                            </td>
                            <td class="px-6 py-5 text-right whitespace-nowrap">
                                <div
                                    class="flex items-center justify-end gap-1 opacity-0 group-hover:opacity-100 transition-all">
                                    @if($tx->canBeManagedBy(auth()->id()))
                                        @if($tx->type !== 'transfer')
                                            <button type="button" wire:click="openMakeRecurringModal({{ $tx->id }})"
                                                class="p-2 text-slate-400 hover:text-purple-600 hover:bg-white rounded-xl transition-all shadow-sm"
                                                title="Make Recurring">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none"
                                                    viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                        d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                                                </svg>
                                            </button>
                                        @endif
                                        <button
                                            @click="showNewEntryModal = true; $dispatch('edit-transaction', { id: {{ $tx->id }} })"
                                            class="p-2 text-slate-400 hover:text-indigo-600 hover:bg-white rounded-xl transition-all shadow-sm"
                                            title="Edit Transaction">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none"
                                                viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                    d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                                            </svg>
                                        </button>
                                        <button wire:click="confirmTransactionDelete({{ $tx->id }})"
                                            class="p-2 text-slate-400 hover:text-rose-600 hover:bg-white rounded-xl transition-all shadow-sm"
                                            title="Delete Transaction">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none"
                                                viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                    d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                            </svg>
                                        </button>
                                    @else
                                        <div class="p-2 text-slate-300"
                                            title="{{ $tx->isReceivedTransferLeg() ? 'Read-only: Credited transfer — edit or delete from the sender\'s debit entry' : 'Read-only: You do not own this account' }}">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none"
                                                viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                    d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                                            </svg>
                                        </div>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="px-6 py-20 text-center">
                                <div class="flex flex-col items-center">
                                    <div class="h-16 w-16 bg-slate-50 rounded-full flex items-center justify-center mb-4">
                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-8 w-8 text-slate-300" fill="none"
                                            viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2" />
                                        </svg>
                                    </div>
                                    <p class="text-slate-400 font-bold uppercase tracking-widest text-xs">No transactions
                                        found</p>
                                    @if($targetLogDate && $targetLogDateLabel)
                                        <button type="button"
                                            @click="showNewEntryModal = true; $dispatch('new-transaction', { date: '{{ $targetLogDate }}', accountId: '{{ count($selectedAccountIds) === 1 ? $selectedAccountIds[0] : '' }}' })"
                                            class="mt-4 px-5 py-2.5 bg-[#ed760e] hover:bg-[#d8690d] text-white rounded-2xl font-bold text-xs shadow-md shadow-orange-100 transition-all inline-flex items-center gap-2 cursor-pointer">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor">
                                                <path fill-rule="evenodd"
                                                    d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z"
                                                    clip-rule="evenodd" />
                                            </svg>
                                            Log Transaction for {{ $targetLogDateLabel }}
                                        </button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="p-6 border-t border-slate-50 bg-slate-50/30 rounded-b-3xl">
            {{ $transactions->links() }}
        </div>
    </div>

    <!-- Delete Modal -->
    @if($confirmingTransactionDeletionId)
        <div class="fixed inset-0 z-[99999] flex items-center justify-center p-4"
            style="background-color: rgba(0, 0, 0, 0.7); backdrop-filter: blur(4px);">
            <div
                class="bg-white rounded-[2.5rem] shadow-2xl max-w-sm w-full p-10 space-y-8 animate-in fade-in zoom-in duration-200">
                <div class="h-24 w-24 flex items-center justify-center mx-auto rounded-full bg-rose-50">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-12 w-12 text-rose-600" fill="none" viewBox="0 0 24 24"
                        stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                    </svg>
                </div>
                <div class="text-center">
                    <h3 class="text-3xl font-black text-slate-900">Are you sure?</h3>
                    <p class="text-slate-500 mt-4 leading-relaxed font-medium">This transaction will be permanently deleted
                        and account balances will be adjusted.</p>
                </div>
                <div class="flex gap-4">
                    <button wire:click="cancelTransactionDelete"
                        class="flex-1 py-4 bg-slate-100 text-slate-700 rounded-2xl font-black hover:bg-slate-200 transition-all active:scale-95">
                        Cancel
                    </button>
                    <button wire:click="deleteTransaction"
                        class="flex-1 py-4 bg-rose-600 text-white rounded-2xl font-black hover:bg-rose-700 transition-all shadow-xl shadow-rose-200 active:scale-95">
                        Delete
                    </button>
                </div>
            </div>
        </div>
    @endif

    @if (session()->has('message'))
        <div
            class="fixed bottom-8 right-8 z-[100] bg-emerald-600 text-white px-8 py-4 rounded-2xl font-black shadow-2xl animate-in slide-in-from-bottom duration-300 flex items-center gap-3">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
            </svg>
            {{ session('message') }}
        </div>
    @endif

    <!-- New Entry Modal -->
    <div x-show="showNewEntryModal" style="display: none;" class="fixed inset-0 z-[100] overflow-y-auto"
        aria-labelledby="modal-title" role="dialog" aria-modal="true">

        <div class="flex items-end justify-center min-h-screen pt-4 px-4 pb-20 text-center sm:block sm:p-0">
            <!-- Background overlay -->
            <div x-show="showNewEntryModal" x-transition:enter="ease-out duration-300"
                x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100"
                x-transition:leave="ease-in duration-200" x-transition:leave-start="opacity-100"
                x-transition:leave-end="opacity-0"
                class="fixed inset-0 bg-slate-900/70 backdrop-blur-sm transition-opacity"
                @click="showNewEntryModal = false" aria-hidden="true"></div>

            <!-- This element is to trick the browser into centering the modal contents. -->
            <span class="hidden sm:inline-block sm:align-middle sm:h-screen" aria-hidden="true">&#8203;</span>

            <!-- Modal panel -->
            <div x-show="showNewEntryModal" x-transition:enter="ease-out duration-300"
                x-transition:enter-start="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95"
                x-transition:enter-end="opacity-100 translate-y-0 sm:scale-100"
                x-transition:leave="ease-in duration-200"
                x-transition:leave-start="opacity-100 translate-y-0 sm:scale-100"
                x-transition:leave-end="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95"
                class="inline-block align-bottom bg-transparent rounded-[2.5rem] text-left overflow-hidden transform transition-all sm:my-8 sm:align-middle sm:max-w-4xl sm:w-full relative">

                <div class="bg-transparent p-0">
                    <livewire:transaction-form-component :isModal="true" />
                </div>
            </div>
        </div>
    </div>

    <!-- Bulk Actions Floating Bar -->
    @if(count($selectedTransactions) > 0)
        <div class="fixed bottom-6 left-1/2 -translate-x-1/2 z-50 bg-slate-900 text-white px-6 py-4 rounded-2xl flex items-center gap-6 shadow-2xl animate-in slide-in-from-bottom duration-300 border border-slate-800">
            <div class="flex items-center gap-2">
                <span class="bg-indigo-600 text-xs font-black px-2.5 py-1 rounded-full text-white">
                    {{ count($selectedTransactions) }}
                </span>
                <span class="text-sm font-bold text-slate-300">selected</span>
            </div>
            
            <div class="h-6 w-px bg-slate-800"></div>
            
            <div class="flex items-center gap-3">
                <button wire:click="confirmBulkDelete"
                    class="text-xs font-black uppercase tracking-wider bg-rose-600/20 text-rose-400 hover:bg-rose-600 hover:text-white px-4 py-2.5 rounded-xl transition-all flex items-center gap-1.5 active:scale-95">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                    </svg>
                    Delete Selected
                </button>
            </div>
            
            <div class="h-6 w-px bg-slate-800"></div>
            
            <button wire:click="resetSelection"
                class="text-xs font-bold text-slate-400 hover:text-white transition-all active:scale-95">
                Clear
            </button>
        </div>
    @endif

    <!-- Make Recurring Modal -->
    @if($showMakeRecurringModal)
        <div class="fixed inset-0 z-[100] flex items-center justify-center p-4 bg-slate-900/60 backdrop-blur-sm"
            role="dialog" aria-modal="true" wire:click.self="closeMakeRecurringModal" @keydown.escape.window="$wire.closeMakeRecurringModal()">
            <div class="bg-white rounded-3xl shadow-2xl border border-slate-100 max-w-md w-full overflow-hidden">
                <div class="p-6 text-white flex items-start justify-between gap-4"
                    style="background: linear-gradient(to bottom right, #4f46e5, #6366f1);">
                    <div>
                        <h3 class="text-lg font-bold">Make Recurring</h3>
                        <p class="text-xs text-indigo-100 mt-1">Turn this transaction into a scheduled recurring item</p>
                    </div>
                    <button type="button" wire:click="closeMakeRecurringModal"
                        class="p-1.5 rounded-xl text-indigo-100 hover:text-white hover:bg-white/15 transition-all">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <form wire:submit="saveMakeRecurring" class="p-6 space-y-4">
                    <div class="space-y-1.5">
                        <label class="text-xs font-bold text-slate-500 uppercase ml-1">Item Name</label>
                        <input type="text" wire:model="recurringName"
                            class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-800"
                            placeholder="e.g. Netflix, Home Rent, Salary">
                        @error('recurringName') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                    </div>

                    <div class="space-y-1.5">
                        <label class="text-xs font-bold text-slate-500 uppercase ml-1">Type</label>
                        <select wire:model="recurringKind"
                            class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-800">
                            <option value="subscription">Subscription (Auto-Debit / Membership)</option>
                            <option value="bill">Recurring Bill (Expense / EMI / Rent)</option>
                            <option value="income">Recurring Income (Salary / Credit)</option>
                        </select>
                        @error('recurringKind') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div class="space-y-1.5">
                            <label class="text-xs font-bold text-slate-500 uppercase ml-1">Amount (₹)</label>
                            <input type="number" step="0.01" min="0.01" wire:model="recurringAmount"
                                class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-900 tabular-nums">
                            @error('recurringAmount') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                        </div>

                        <div class="space-y-1.5">
                            <label class="text-xs font-bold text-slate-500 uppercase ml-1">Cycle</label>
                            <select wire:model.live="recurringFrequency"
                                class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-800">
                                <option value="daily">Daily</option>
                                <option value="weekly">Weekly</option>
                                <option value="monthly">Monthly</option>
                                <option value="yearly">Yearly</option>
                            </select>
                            @error('recurringFrequency') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        <label class="text-xs font-bold text-slate-500 uppercase ml-1">Next Due / Renewal Date</label>
                        <input type="date" wire:model="recurringNextDate"
                            class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-800">
                        @error('recurringNextDate') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                    </div>

                    <div class="flex items-center gap-2.5 pt-1">
                        <input type="checkbox" wire:model="recurringIsActive" id="txRecurringActive"
                            class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500 h-4 w-4">
                        <label for="txRecurringActive" class="text-sm font-bold text-slate-600 select-none cursor-pointer">Active (Send reminders)</label>
                    </div>

                    <div class="flex gap-2.5 pt-2">
                        <button type="button" wire:click="closeMakeRecurringModal"
                            class="px-5 py-3 bg-slate-100 border border-slate-200 text-slate-600 rounded-xl font-bold hover:bg-slate-200 transition-all">
                            Cancel
                        </button>
                        <button type="submit" wire:loading.attr="disabled"
                            class="flex-1 py-3 bg-indigo-600 text-white rounded-xl font-bold hover:bg-indigo-700 transition-all shadow-lg shadow-indigo-100 disabled:opacity-60">
                            <span wire:loading.remove wire:target="saveMakeRecurring">Save Recurring</span>
                            <span wire:loading wire:target="saveMakeRecurring">Saving...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- Bulk Delete Modal -->
    @if($confirmingBulkDeletion)
        <div class="fixed inset-0 z-[99999] flex items-center justify-center p-4"
            style="background-color: rgba(0, 0, 0, 0.7); backdrop-filter: blur(4px);">
            <div
                class="bg-white rounded-[2.5rem] shadow-2xl max-w-sm w-full p-10 space-y-8 animate-in fade-in zoom-in duration-200">
                <div class="h-24 w-24 flex items-center justify-center mx-auto rounded-full bg-rose-50">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-12 w-12 text-rose-600" fill="none" viewBox="0 0 24 24"
                        stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                    </svg>
                </div>
                <div class="text-center">
                    <h3 class="text-3xl font-black text-slate-900">Are you sure?</h3>
                    <p class="text-slate-500 mt-4 leading-relaxed font-medium">
                        You are about to delete {{ count($selectedTransactions) }} selected transactions. This action cannot be undone and balances will be adjusted.
                    </p>
                </div>
                <div class="flex gap-4">
                    <button wire:click="cancelBulkDelete"
                        class="flex-1 py-4 bg-slate-100 text-slate-700 rounded-2xl font-black hover:bg-slate-200 transition-all active:scale-95">
                        Cancel
                    </button>
                    <button wire:click="deleteSelectedTransactions"
                        class="flex-1 py-4 bg-rose-600 text-white rounded-2xl font-black hover:bg-rose-700 transition-all shadow-xl shadow-rose-200 active:scale-95">
                        Delete All
                    </button>
                </div>
            </div>
        </div>
    @endif
</div>