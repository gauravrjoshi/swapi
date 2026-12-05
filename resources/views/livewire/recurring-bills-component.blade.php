<?php

use Livewire\Volt\Component;
use App\Models\RecurringBill;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Carbon\Carbon;

new class extends Component {
    public $name = '';
    public $amount = '';
    public $type = 'expense'; // income, expense
    public $frequency = 'monthly'; // daily, weekly, monthly, yearly
    public $next_due_date = '';
    public $is_active = true;

    public $search = '';
    public $filterTab = 'all'; // all | expense | income | due_soon | paused
    public $frequencyFilter = 'all'; // all | daily | weekly | monthly | yearly
    public $sortBy = 'due_asc'; // due_asc | monthly_desc | amount_desc | name_asc

    public $showBillModal = false;
    public $editingBillId = null;
    public $editName = '';
    public $editAmount = '';
    public $editType = 'expense';
    public $editFrequency = 'monthly';
    public $editNextDueDate = '';
    public $editIsActive = true;

    public $confirmingDeleteId = null;

    public function openCreateModal()
    {
        $this->resetValidation();
        $this->reset([
            'editingBillId', 'editName', 'editAmount', 'editType', 'editFrequency', 'editNextDueDate', 'editIsActive',
            'name', 'amount', 'type', 'frequency', 'next_due_date', 'is_active',
        ]);
        $this->type = 'expense';
        $this->frequency = 'monthly';
        $this->is_active = true;
        $this->showBillModal = true;
    }

    public function closeModal()
    {
        $this->resetValidation();
        $this->reset([
            'editingBillId', 'editName', 'editAmount', 'editType', 'editFrequency', 'editNextDueDate', 'editIsActive',
            'name', 'amount', 'type', 'frequency', 'next_due_date', 'is_active', 'showBillModal',
        ]);
        $this->type = 'expense';
        $this->frequency = 'monthly';
        $this->is_active = true;
    }

    public function createBill()
    {
        $userId = Auth::id();

        $this->validate([
            'name' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0.01',
            'type' => 'required|string|in:income,expense',
            'frequency' => 'required|string|in:daily,weekly,monthly,yearly',
            'next_due_date' => 'required|date|after_or_equal:today',
        ]);

        RecurringBill::create([
            'user_id' => $userId,
            'name' => $this->name,
            'amount' => $this->amount,
            'type' => $this->type,
            'frequency' => $this->frequency,
            'next_due_date' => $this->next_due_date,
            'is_active' => $this->is_active,
        ]);

        $this->closeModal();
        session()->flash('bill-message', 'Recurring bill/credit created successfully.');
    }

    public function editBill($id)
    {
        $bill = RecurringBill::findOrFail($id);
        $this->resetValidation();
        $this->editingBillId = $bill->id;
        $this->editName = $bill->name;
        $this->editAmount = $bill->amount;
        $this->editType = $bill->type;
        $this->editFrequency = $bill->frequency;
        $this->editNextDueDate = $bill->next_due_date->format('Y-m-d');
        $this->editIsActive = $bill->is_active;
        $this->showBillModal = true;
    }

    public function updateBill()
    {
        $this->validate([
            'editName' => 'required|string|max:255',
            'editAmount' => 'required|numeric|min:0.01',
            'editType' => 'required|string|in:income,expense',
            'editFrequency' => 'required|string|in:daily,weekly,monthly,yearly',
            'editNextDueDate' => 'required|date',
        ]);

        $bill = RecurringBill::findOrFail($this->editingBillId);
        $bill->update([
            'name' => $this->editName,
            'amount' => $this->editAmount,
            'type' => $this->editType,
            'frequency' => $this->editFrequency,
            'next_due_date' => $this->editNextDueDate,
            'is_active' => $this->editIsActive,
        ]);

        $this->cancelEdit();
        session()->flash('bill-message', 'Recurring bill/credit updated successfully.');
    }

    public function confirmDelete($id)
    {
        $this->confirmingDeleteId = $id;
    }

    public function cancelDelete()
    {
        $this->confirmingDeleteId = null;
    }

    public function deleteBill($id = null)
    {
        $targetId = $id ?? $this->confirmingDeleteId;
        if (!$targetId) {
            return;
        }

        RecurringBill::findOrFail($targetId)->delete();
        $this->confirmingDeleteId = null;
        session()->flash('bill-message', 'Recurring bill/credit deleted successfully.');
    }

    public function toggleActive($id)
    {
        $bill = RecurringBill::findOrFail($id);
        $bill->update([
            'is_active' => !$bill->is_active,
        ]);
    }

    public function cancelEdit()
    {
        $this->closeModal();
    }

    public function resetFilters()
    {
        $this->search = '';
        $this->filterTab = 'all';
        $this->frequencyFilter = 'all';
        $this->sortBy = 'due_asc';
    }

    public function with()
    {
        $allBills = RecurringBill::with('user:id,name')->get();

        $totalActive = 0;
        $totalMonthlyIncome = 0.0;
        $totalMonthlyExpense = 0.0;
        $nextDueBill = null;
        $closestDiffDays = null;

        $filterCounts = [
            'all' => $allBills->count(),
            'expense' => 0,
            'income' => 0,
            'due_soon' => 0,
            'paused' => 0,
        ];

        $today = Carbon::today();

        foreach ($allBills as $b) {
            $dueDate = Carbon::parse($b->next_due_date)->startOfDay();
            $b->days_left = $today->diffInDays($dueDate, false);

            $monthlyEquivalent = match ($b->frequency) {
                'daily' => (float) $b->amount * 30,
                'weekly' => (float) $b->amount * 52 / 12,
                'yearly' => (float) $b->amount / 12,
                default => (float) $b->amount,
            };
            $b->monthly_equivalent = $monthlyEquivalent;

            if ($b->type === 'income') {
                $filterCounts['income']++;
            } else {
                $filterCounts['expense']++;
            }

            if ($b->is_active) {
                $totalActive++;

                if ($b->type === 'income') {
                    $totalMonthlyIncome += $monthlyEquivalent;
                } else {
                    $totalMonthlyExpense += $monthlyEquivalent;
                }

                if ($b->days_left <= 7) {
                    $filterCounts['due_soon']++;
                }

                if ($b->days_left >= 0) {
                    if ($nextDueBill === null || $b->days_left < $closestDiffDays) {
                        $nextDueBill = $b;
                        $closestDiffDays = $b->days_left;
                    }
                }
            } else {
                $filterCounts['paused']++;
            }
        }

        $searchTerm = mb_strtolower(trim((string) $this->search));
        $filtered = $allBills->filter(function ($b) use ($searchTerm) {
            if ($searchTerm !== '') {
                $matchesName = str_contains(mb_strtolower((string) $b->name), $searchTerm);
                $matchesCreator = str_contains(mb_strtolower((string) $b->creator_name), $searchTerm);
                if (!$matchesName && !$matchesCreator) {
                    return false;
                }
            }

            if ($this->filterTab === 'expense' && $b->type !== 'expense') {
                return false;
            }
            if ($this->filterTab === 'income' && $b->type !== 'income') {
                return false;
            }
            if ($this->filterTab === 'due_soon' && (!$b->is_active || $b->days_left > 7)) {
                return false;
            }
            if ($this->filterTab === 'paused' && $b->is_active) {
                return false;
            }

            if ($this->frequencyFilter !== 'all' && $b->frequency !== $this->frequencyFilter) {
                return false;
            }

            return true;
        });

        $filtered = match ($this->sortBy) {
            'monthly_desc' => $filtered->sortByDesc('monthly_equivalent'),
            'amount_desc' => $filtered->sortByDesc(fn ($b) => (float) $b->amount),
            'name_asc' => $filtered->sortBy(fn ($b) => mb_strtolower((string) $b->name)),
            default => $filtered->sortBy(fn ($b) => ($b->is_active ? 0 : 1000000) + $b->days_left),
        };

        $deletingBill = $this->confirmingDeleteId
            ? $allBills->firstWhere('id', $this->confirmingDeleteId)
            : null;

        return [
            'bills' => $filtered->values(),
            'totalBillsCount' => $allBills->count(),
            'totalActive' => $totalActive,
            'filterCounts' => $filterCounts,
            'totalMonthlyIncome' => (float) $totalMonthlyIncome,
            'totalMonthlyExpense' => (float) $totalMonthlyExpense,
            'netMonthlyCashflow' => (float) ($totalMonthlyIncome - $totalMonthlyExpense),
            'nextDueBill' => $nextDueBill,
            'deletingBill' => $deletingBill,
        ];
    }
};
?>

<div class="p-6 w-full mx-auto space-y-6 bg-slate-50 min-h-screen">
    <!-- Header Summary Section -->
    <header class="flex flex-col sm:flex-row justify-between items-start sm:items-center bg-white p-6 lg:p-7 rounded-3xl shadow-sm border border-slate-100 gap-4">
        <div>
            <div class="flex flex-wrap items-center gap-3">
                <h1 class="text-3xl font-bold text-slate-900 tracking-tight">Recurring Bills &amp; Credits</h1>
                <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-bold bg-indigo-50 text-indigo-600 border border-indigo-100">
                    {{ $totalActive }} Active
                </span>
            </div>
            <p class="text-slate-500 mt-1">Track and manage your scheduled income and periodic utility bills</p>
        </div>

        <button type="button" wire:click="openCreateModal"
            class="bg-indigo-600 hover:bg-indigo-700 text-white px-5 py-3 rounded-2xl font-bold transition-all shadow-lg shadow-indigo-100 flex items-center gap-2 shrink-0 active:scale-95">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                <path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd" />
            </svg>
            Add Recurring Item
        </button>
    </header>

    <!-- Flash Notifications -->
    @if(session()->has('bill-message'))
        <div class="p-4 bg-emerald-50 text-emerald-700 rounded-2xl text-sm font-semibold border border-emerald-100 flex items-center gap-2.5 shadow-sm">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5 text-emerald-500 shrink-0" viewBox="0 0 20 20" fill="currentColor">
                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd" />
            </svg>
            <span>{{ session('bill-message') }}</span>
        </div>
    @endif

    <!-- Metrics Summary Widgets -->
    <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
        <div class="bg-white p-6 rounded-2xl shadow-sm border border-slate-100 border-l-4 border-l-emerald-500">
            <div class="flex items-center justify-between gap-2">
                <p class="text-xs font-bold text-slate-500 uppercase tracking-wider">Est. Monthly Income</p>
                <span class="text-xs font-semibold text-slate-400">
                    {{ $filterCounts['income'] }} {{ Str::plural('credit', $filterCounts['income']) }}
                </span>
            </div>
            <p class="text-2xl font-bold text-emerald-600 mt-2 tabular-nums"
                x-text="showBalances ? '₹{{ number_format($totalMonthlyIncome, 2) }}' : '₹ ••••'"></p>
        </div>

        <div class="bg-white p-6 rounded-2xl shadow-sm border border-slate-100 border-l-4 border-l-rose-500">
            <div class="flex items-center justify-between gap-2">
                <p class="text-xs font-bold text-slate-500 uppercase tracking-wider">Est. Monthly Bills</p>
                <span class="text-xs font-semibold text-slate-400">
                    {{ $filterCounts['expense'] }} {{ Str::plural('bill', $filterCounts['expense']) }}
                </span>
            </div>
            <p class="text-2xl font-bold text-rose-600 mt-2 tabular-nums"
                x-text="showBalances ? '₹{{ number_format($totalMonthlyExpense, 2) }}' : '₹ ••••'"></p>
        </div>

        <div class="bg-white p-6 rounded-2xl shadow-sm border border-slate-100 border-l-4 border-l-amber-500">
            <div class="flex items-center justify-between gap-2">
                <p class="text-xs font-bold text-slate-500 uppercase tracking-wider">Next Upcoming Bill / Credit</p>
                @if($filterCounts['due_soon'] > 0)
                    <span class="text-xs font-bold text-amber-600">{{ $filterCounts['due_soon'] }} due soon</span>
                @endif
            </div>
            @if($nextDueBill)
                <div class="mt-2 flex items-center justify-between gap-3">
                    <div class="min-w-0">
                        <p class="text-base font-bold text-slate-900 truncate">{{ $nextDueBill->name }}</p>
                        <p class="text-xs font-semibold text-slate-500 mt-0.5">
                            @if($nextDueBill->days_left == 0)
                                Due today!
                            @elseif($nextDueBill->days_left == 1)
                                Due tomorrow
                            @else
                                In {{ $nextDueBill->days_left }} days ({{ $nextDueBill->next_due_date->format('M d, Y') }})
                            @endif
                        </p>
                    </div>
                    <span class="px-2.5 py-1 rounded-xl border text-xs font-bold capitalize shrink-0 {{ $nextDueBill->type === 'income' ? 'bg-emerald-50 text-emerald-700 border-emerald-200/70' : 'bg-rose-50 text-rose-600 border-rose-200/70' }}">
                        {{ $nextDueBill->type }}
                    </span>
                </div>
            @else
                <p class="text-sm font-semibold text-slate-400 mt-2.5">No upcoming bills found</p>
            @endif
        </div>
    </div>

    <!-- Full-Width Recurring Items Ledger Table Card -->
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
                    placeholder="Search bills or credits by name or member..."
                    class="w-full pl-11 pr-4 py-2.5 bg-white border border-slate-200 rounded-2xl text-sm font-medium text-slate-800 focus:ring-4 focus:ring-indigo-50 focus:border-indigo-500 transition-all">
            </div>

            <!-- Filter Pills, Frequency & Sort -->
            <div class="flex flex-wrap items-center gap-2.5">
                <div class="flex items-center gap-1.5 overflow-x-auto pb-0.5 sm:pb-0">
                    @php
                        $filterOptions = [
                            'all' => ['label' => 'All', 'count' => $filterCounts['all'], 'active' => 'bg-slate-900 text-white border-slate-900'],
                            'expense' => ['label' => 'Expenses', 'count' => $filterCounts['expense'], 'active' => 'bg-rose-600 text-white border-rose-600'],
                            'income' => ['label' => 'Income', 'count' => $filterCounts['income'], 'active' => 'bg-emerald-600 text-white border-emerald-600'],
                            'due_soon' => ['label' => 'Due Soon', 'count' => $filterCounts['due_soon'], 'active' => 'bg-amber-500 text-white border-amber-500'],
                            'paused' => ['label' => 'Paused', 'count' => $filterCounts['paused'], 'active' => 'bg-slate-600 text-white border-slate-600'],
                        ];
                    @endphp
                    @foreach($filterOptions as $key => $opt)
                        <button type="button" wire:click="$set('filterTab', '{{ $key }}')"
                            class="px-3.5 py-2 rounded-xl text-xs font-bold border transition-all whitespace-nowrap flex items-center gap-1.5 {{ $filterTab === $key ? $opt['active'] . ' shadow-sm' : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50 hover:text-slate-900' }}">
                            <span>{{ $opt['label'] }}</span>
                            <span class="px-1.5 py-0.5 rounded-md text-[10px] font-black {{ $filterTab === $key ? 'bg-white/20 text-white' : 'bg-slate-100 text-slate-500' }}">
                                {{ $opt['count'] }}
                            </span>
                        </button>
                    @endforeach
                </div>

                <select wire:model.live="frequencyFilter"
                    class="bg-white border border-slate-200 rounded-xl px-3.5 py-2 text-xs font-bold text-slate-700 focus:ring-4 focus:ring-indigo-50 focus:border-indigo-500 transition-all outline-none cursor-pointer">
                    <option value="all">All Frequencies</option>
                    <option value="daily">Daily</option>
                    <option value="weekly">Weekly</option>
                    <option value="monthly">Monthly</option>
                    <option value="yearly">Yearly</option>
                </select>

                <select wire:model.live="sortBy"
                    class="bg-white border border-slate-200 rounded-xl px-3.5 py-2 text-xs font-bold text-slate-700 focus:ring-4 focus:ring-indigo-50 focus:border-indigo-500 transition-all outline-none cursor-pointer">
                    <option value="due_asc">Sort: Next Due</option>
                    <option value="monthly_desc">Sort: Highest Monthly Equiv.</option>
                    <option value="amount_desc">Sort: Highest Amount</option>
                    <option value="name_asc">Sort: Name A–Z</option>
                </select>

                @if($search !== '' || $filterTab !== 'all' || $frequencyFilter !== 'all' || $sortBy !== 'due_asc')
                    <button type="button" wire:click="resetFilters"
                        class="px-3.5 py-2 bg-slate-100 text-slate-600 rounded-xl font-bold hover:bg-slate-200 transition-all text-xs uppercase tracking-wider">
                        Reset
                    </button>
                @endif
            </div>
        </div>

        <!-- Table Content -->
        @if($bills->isNotEmpty())
            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse min-w-[820px]">
                    <thead>
                        <tr class="bg-slate-50/70 border-b border-slate-100">
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Item</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Type</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Frequency</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest text-right">Amount</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest text-right">Monthly Equiv.</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Next Due</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Status</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($bills as $b)
                            @php
                                $isIncome = $b->type === 'income';
                                $freqPill = match ($b->frequency) {
                                    'yearly' => 'bg-purple-50 text-purple-700 border-purple-200/70',
                                    'monthly' => 'bg-indigo-50 text-indigo-700 border-indigo-200/70',
                                    'weekly' => 'bg-sky-50 text-sky-700 border-sky-200/70',
                                    default => 'bg-slate-100 text-slate-600 border-slate-200/70',
                                };
                            @endphp
                            <tr wire:key="bill-row-{{ $b->id }}" class="group hover:bg-slate-50/80 transition-colors {{ !$b->is_active ? 'opacity-70' : '' }}">
                                <!-- Item Name -->
                                <td class="px-6 py-4">
                                    <div class="flex items-center gap-3">
                                        <span class="h-3.5 w-3.5 rounded-full shrink-0 ring-4 ring-slate-100 {{ $b->is_active ? ($isIncome ? 'bg-emerald-500' : 'bg-rose-500') : 'bg-slate-300' }}"></span>
                                        <div class="min-w-0">
                                            <div class="text-sm font-bold text-slate-900 truncate">{{ $b->name }}</div>
                                            @if($b->creator_name)
                                                <div class="text-xs text-slate-400 mt-0.5">By {{ $b->creator_name }}</div>
                                            @endif
                                        </div>
                                    </div>
                                </td>

                                <!-- Type -->
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-xl border text-xs font-bold capitalize {{ $isIncome ? 'bg-emerald-50 text-emerald-700 border-emerald-200/70' : 'bg-rose-50 text-rose-600 border-rose-200/70' }}">
                                        {{ $isIncome ? 'Income' : 'Expense' }}
                                    </span>
                                </td>

                                <!-- Frequency -->
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <span class="inline-flex items-center px-2.5 py-1 rounded-xl border text-[11px] font-bold capitalize {{ $b->is_active ? $freqPill : 'bg-slate-100 text-slate-500 border-slate-200/70' }}">
                                        {{ $b->frequency }}
                                    </span>
                                </td>

                                <!-- Amount -->
                                <td class="px-6 py-4 text-right whitespace-nowrap">
                                    <span class="text-sm font-black tabular-nums {{ $isIncome ? 'text-emerald-600' : 'text-rose-600' }}"
                                        x-text="showBalances ? '{{ $isIncome ? '+' : '-' }}₹{{ number_format($b->amount, 2) }}' : '₹ ••••'"></span>
                                </td>

                                <!-- Monthly Equivalent -->
                                <td class="px-6 py-4 text-right whitespace-nowrap">
                                    <span class="text-sm font-semibold text-slate-500 tabular-nums"
                                        x-text="showBalances ? '₹{{ number_format($b->monthly_equivalent, 2) }}/mo' : '₹ ••••'"></span>
                                </td>

                                <!-- Next Due -->
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <div class="text-sm font-bold text-slate-800">{{ $b->next_due_date->format('M d, Y') }}</div>
                                    <div class="text-xs font-semibold mt-0.5">
                                        @if(!$b->is_active)
                                            <span class="text-slate-400">Suspended</span>
                                        @elseif($b->days_left < 0)
                                            <span class="text-rose-600">Overdue ({{ abs($b->days_left) }}d)</span>
                                        @elseif($b->days_left == 0)
                                            <span class="text-rose-600">Due today!</span>
                                        @elseif($b->days_left == 1)
                                            <span class="text-amber-600">Due tomorrow</span>
                                        @elseif($b->days_left <= 7)
                                            <span class="text-amber-600">In {{ $b->days_left }} days</span>
                                        @else
                                            <span class="text-slate-400">In {{ $b->days_left }} days</span>
                                        @endif
                                    </div>
                                </td>

                                <!-- Status Toggle Pill -->
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <button type="button" wire:click="toggleActive({{ $b->id }})"
                                        title="{{ $b->is_active ? 'Click to pause reminders' : 'Click to resume reminders' }}"
                                        class="inline-flex items-center gap-1.5 px-3 py-1 rounded-xl border text-xs font-bold transition-all cursor-pointer {{ $b->is_active ? 'bg-emerald-50 text-emerald-700 border-emerald-200/70 hover:bg-emerald-100' : 'bg-slate-100 text-slate-500 border-slate-200 hover:bg-slate-200' }}">
                                        <span class="h-1.5 w-1.5 rounded-full {{ $b->is_active ? 'bg-emerald-500' : 'bg-slate-400' }}"></span>
                                        {{ $b->is_active ? 'Active' : 'Paused' }}
                                    </button>
                                </td>

                                <!-- Actions -->
                                <td class="px-6 py-4 text-right whitespace-nowrap">
                                    <div class="inline-flex items-center justify-end gap-1">
                                        <button type="button" wire:click="editBill({{ $b->id }})"
                                            class="p-2 text-slate-400 hover:text-indigo-600 hover:bg-indigo-50 rounded-xl transition-all"
                                            title="Edit recurring item">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                                            </svg>
                                        </button>
                                        <button type="button" wire:click="confirmDelete({{ $b->id }})"
                                            class="p-2 text-slate-400 hover:text-rose-600 hover:bg-rose-50 rounded-xl transition-all"
                                            title="Delete recurring item">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                            </svg>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <!-- Table Footer -->
            <div class="px-6 py-3.5 border-t border-slate-100 bg-slate-50/40 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-2 text-xs font-semibold text-slate-500">
                <span>Showing {{ $bills->count() }} of {{ $totalBillsCount }} recurring {{ Str::plural('item', $totalBillsCount) }}</span>
                <span class="tabular-nums {{ $netMonthlyCashflow >= 0 ? 'text-emerald-600' : 'text-rose-600' }}"
                    x-text="showBalances ? 'Est. net monthly cashflow: {{ $netMonthlyCashflow >= 0 ? '+' : '-' }}₹{{ number_format(abs($netMonthlyCashflow), 2) }}' : 'Est. net monthly cashflow: ₹ ••••'"></span>
            </div>
        @elseif($totalBillsCount > 0)
            <!-- Filtered Empty State -->
            <div class="p-12 text-center flex flex-col items-center justify-center">
                <div class="h-14 w-14 rounded-2xl bg-slate-100 text-slate-400 flex items-center justify-center mb-4">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                    </svg>
                </div>
                <h4 class="text-lg font-bold text-slate-800">No matching recurring items found</h4>
                <p class="text-sm text-slate-500 mt-1 max-w-sm">Try adjusting your search or resetting the type and frequency filters.</p>
                <button type="button" wire:click="resetFilters"
                    class="mt-4 px-5 py-2.5 bg-slate-900 text-white rounded-xl text-xs font-bold hover:bg-slate-800 transition-all">
                    Reset Filters
                </button>
            </div>
        @else
            <!-- Zero Items Empty State -->
            <div class="p-14 text-center flex flex-col items-center justify-center">
                <div class="h-16 w-16 rounded-2xl bg-indigo-50 text-indigo-500 flex items-center justify-center mb-4">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-8 w-8" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.6" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" />
                    </svg>
                </div>
                <h4 class="text-lg font-bold text-slate-800">No recurring bills or credits yet</h4>
                <p class="text-sm text-slate-500 mt-1 max-w-sm">Schedule your rent, utility bills, EMIs, or monthly salary to track upcoming due dates and monthly cashflow.</p>
                <button type="button" wire:click="openCreateModal"
                    class="mt-5 px-5 py-3 bg-indigo-600 hover:bg-indigo-700 text-white rounded-2xl text-sm font-bold shadow-lg shadow-indigo-100 transition-all flex items-center gap-2">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor">
                        <path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd" />
                    </svg>
                    Add Your First Recurring Item
                </button>
            </div>
        @endif
    </div>

    <!-- Create / Edit Recurring Item Modal -->
    @if($showBillModal)
        <div class="fixed inset-0 z-[100] flex items-center justify-center p-4 bg-slate-900/60 backdrop-blur-sm"
            role="dialog" aria-modal="true" wire:click.self="closeModal" @keydown.escape.window="$wire.closeModal()">
            <div class="bg-white rounded-3xl shadow-2xl border border-slate-100 max-w-md w-full overflow-hidden">
                <div class="p-6 text-white flex items-start justify-between gap-4"
                    style="background: linear-gradient(to bottom right, #4f46e5, #6366f1);">
                    <div>
                        <h3 class="text-lg font-bold">{{ $editingBillId ? 'Edit Recurring Item' : 'Add Recurring Item' }}</h3>
                        <p class="text-xs text-indigo-100 mt-1">Schedule recurring expenses and periodic credits</p>
                    </div>
                    <button type="button" wire:click="closeModal"
                        class="p-1.5 rounded-xl text-indigo-100 hover:text-white hover:bg-white/15 transition-all">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <div class="p-6">
                    @if($editingBillId)
                        <form wire:submit="updateBill" class="space-y-4">
                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-slate-500 uppercase ml-1">Item Name</label>
                                <input type="text" wire:model="editName"
                                    class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-800"
                                    placeholder="e.g. Rent, Salary, Electricity">
                                @error('editName') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase ml-1">Amount (₹)</label>
                                    <input type="number" step="0.01" min="0.01" wire:model="editAmount"
                                        class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-900 tabular-nums"
                                        placeholder="e.g. 15000">
                                    @error('editAmount') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                                </div>

                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase ml-1">Transaction Type</label>
                                    <select wire:model="editType"
                                        class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-800">
                                        <option value="expense">Expense (Bill)</option>
                                        <option value="income">Income (Credit)</option>
                                    </select>
                                    @error('editType') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                                </div>
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase ml-1">Frequency</label>
                                    <select wire:model="editFrequency"
                                        class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-800">
                                        <option value="daily">Daily</option>
                                        <option value="weekly">Weekly</option>
                                        <option value="monthly">Monthly</option>
                                        <option value="yearly">Yearly</option>
                                    </select>
                                    @error('editFrequency') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                                </div>

                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase ml-1">Next Due Date</label>
                                    <input type="date" wire:model="editNextDueDate"
                                        class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-800">
                                    @error('editNextDueDate') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                                </div>
                            </div>

                            <div class="flex items-center gap-2.5 pt-1">
                                <input type="checkbox" wire:model="editIsActive" id="editBillIsActive"
                                    class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500 h-4 w-4">
                                <label for="editBillIsActive" class="text-sm font-bold text-slate-600 select-none cursor-pointer">Active (Send reminders)</label>
                            </div>

                            <div class="flex gap-2.5 pt-3">
                                <button type="button" wire:click="cancelEdit"
                                    class="px-5 py-3 bg-slate-100 border border-slate-200 text-slate-600 rounded-xl font-bold hover:bg-slate-200 transition-all">
                                    Cancel
                                </button>
                                <button type="submit" wire:loading.attr="disabled"
                                    class="flex-1 py-3 bg-indigo-600 text-white rounded-xl font-bold hover:bg-indigo-700 transition-all shadow-md shadow-indigo-100 disabled:opacity-60">
                                    <span wire:loading.remove wire:target="updateBill">Update Item</span>
                                    <span wire:loading wire:target="updateBill">Updating...</span>
                                </button>
                            </div>
                        </form>
                    @else
                        <form wire:submit="createBill" class="space-y-4">
                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-slate-500 uppercase ml-1">Item Name</label>
                                <input type="text" wire:model="name"
                                    class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-800"
                                    placeholder="e.g. Broadband, Rent, Salary">
                                @error('name') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase ml-1">Amount (₹)</label>
                                    <input type="number" step="0.01" min="0.01" wire:model="amount"
                                        class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-900 tabular-nums"
                                        placeholder="e.g. 1500">
                                    @error('amount') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                                </div>

                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase ml-1">Transaction Type</label>
                                    <select wire:model="type"
                                        class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-800">
                                        <option value="expense">Expense (Bill)</option>
                                        <option value="income">Income (Credit)</option>
                                    </select>
                                    @error('type') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                                </div>
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase ml-1">Frequency</label>
                                    <select wire:model="frequency"
                                        class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-800">
                                        <option value="daily">Daily</option>
                                        <option value="weekly">Weekly</option>
                                        <option value="monthly">Monthly</option>
                                        <option value="yearly">Yearly</option>
                                    </select>
                                    @error('frequency') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                                </div>

                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase ml-1">Next Due Date</label>
                                    <input type="date" wire:model="next_due_date"
                                        class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-800">
                                    @error('next_due_date') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                                </div>
                            </div>

                            <div class="flex items-center gap-2.5 pt-1">
                                <input type="checkbox" wire:model="is_active" id="createBillIsActive"
                                    class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500 h-4 w-4">
                                <label for="createBillIsActive" class="text-sm font-bold text-slate-600 select-none cursor-pointer">Active (Send reminders)</label>
                            </div>

                            <div class="flex gap-2.5 pt-3">
                                <button type="button" wire:click="closeModal"
                                    class="px-5 py-3 bg-slate-100 border border-slate-200 text-slate-600 rounded-xl font-bold hover:bg-slate-200 transition-all">
                                    Cancel
                                </button>
                                <button type="submit" wire:loading.attr="disabled"
                                    class="flex-1 py-3 bg-indigo-600 text-white rounded-xl font-bold hover:bg-indigo-700 transition-all shadow-lg shadow-indigo-100 disabled:opacity-60">
                                    <span wire:loading.remove wire:target="createBill">Add Recurring Item</span>
                                    <span wire:loading wire:target="createBill">Saving...</span>
                                </button>
                            </div>
                        </form>
                    @endif
                </div>
            </div>
        </div>
    @endif

    <!-- Delete Confirmation Modal -->
    @if($confirmingDeleteId)
        <div class="fixed inset-0 z-[100] flex items-center justify-center p-4 bg-slate-900/60 backdrop-blur-sm"
            role="dialog" aria-modal="true" wire:click.self="cancelDelete" @keydown.escape.window="$wire.cancelDelete()">
            <div class="bg-white rounded-3xl shadow-2xl border border-slate-100 max-w-sm w-full p-7 space-y-5">
                <div class="h-14 w-14 flex items-center justify-center mx-auto rounded-2xl bg-rose-50 text-rose-600">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                    </svg>
                </div>
                <div class="text-center">
                    <h3 class="text-xl font-bold text-slate-900">Delete Recurring Item?</h3>
                    <p class="text-sm text-slate-500 mt-2">
                        @if($deletingBill)
                            Remove <span class="font-bold text-slate-800">{{ $deletingBill->name }}</span> from your recurring bills &amp; credits?
                        @else
                            Are you sure you want to delete this recurring item?
                        @endif
                    </p>
                </div>
                <div class="flex gap-3 pt-1">
                    <button type="button" wire:click="cancelDelete"
                        class="flex-1 py-3 bg-slate-100 text-slate-700 rounded-xl font-bold hover:bg-slate-200 transition-all">
                        Cancel
                    </button>
                    <button type="button" wire:click="deleteBill"
                        class="flex-1 py-3 bg-rose-600 text-white rounded-xl font-bold hover:bg-rose-700 transition-all shadow-md shadow-rose-100">
                        Delete
                    </button>
                </div>
            </div>
        </div>
    @endif
</div>
