<?php

use Livewire\Volt\Component;
use App\Models\Budget;
use App\Models\Transaction;
use App\Services\TagService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

new class extends Component {
    public $tag = '';
    public $amount = '';
    public $search = '';
    public $statusFilter = 'all';
    public $sortBy = 'percent_desc';

    public $showBudgetModal = false;
    public $editingBudgetId = null;
    public $editTag = '';
    public $editAmount = '';

    public $confirmingDeleteId = null;

    public function openCreateModal()
    {
        $this->resetValidation();
        $this->reset(['editingBudgetId', 'editTag', 'editAmount', 'tag', 'amount']);
        $this->showBudgetModal = true;
    }

    public function closeModal()
    {
        $this->resetValidation();
        $this->reset(['editingBudgetId', 'editTag', 'editAmount', 'tag', 'amount', 'showBudgetModal']);
    }

    public function createBudget(TagService $tagService)
    {
        $userId = Auth::id();

        $this->validate([
            'tag' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0.01',
        ]);

        $exists = Budget::where('tag', $this->tag)->exists();
        if ($exists) {
            $this->addError('tag', 'Budget already exists for this category.');
            return;
        }

        $tagModel = $tagService->resolveTag($userId, null, $this->tag);
        $tagId = $tagModel?->id;

        Budget::create([
            'user_id' => $userId,
            'tag' => $this->tag,
            'tag_id' => $tagId,
            'amount' => $this->amount,
        ]);

        $this->closeModal();
        session()->flash('budget-message', 'Budget created successfully.');
    }

    public function editBudget($id)
    {
        $budget = Budget::findOrFail($id);
        $this->resetValidation();
        $this->editingBudgetId = $budget->id;
        $this->editTag = $budget->tag;
        $this->editAmount = $budget->amount;
        $this->showBudgetModal = true;
    }

    public function updateBudget(TagService $tagService)
    {
        $userId = Auth::id();

        $this->validate([
            'editTag' => 'required|string|max:255',
            'editAmount' => 'required|numeric|min:0.01',
        ]);

        $duplicate = Budget::where('tag', $this->editTag)
            ->where('id', '!=', $this->editingBudgetId)
            ->first();

        if ($duplicate) {
            $this->addError('editTag', 'Budget already exists for this category.');
            return;
        }

        $tagModel = $tagService->resolveTag($userId, null, $this->editTag);
        $tagId = $tagModel?->id;

        $budget = Budget::findOrFail($this->editingBudgetId);
        $budget->update([
            'tag' => $this->editTag,
            'tag_id' => $tagId,
            'amount' => $this->editAmount,
        ]);

        $this->cancelEdit();
        session()->flash('budget-message', 'Budget updated successfully.');
    }

    public function confirmDelete($id)
    {
        $this->confirmingDeleteId = $id;
    }

    public function cancelDelete()
    {
        $this->confirmingDeleteId = null;
    }

    public function deleteBudget($id = null)
    {
        $targetId = $id ?? $this->confirmingDeleteId;
        if (!$targetId) {
            return;
        }

        Budget::findOrFail($targetId)->delete();
        $this->confirmingDeleteId = null;
        session()->flash('budget-message', 'Budget deleted successfully.');
    }

    public function cancelEdit()
    {
        $this->closeModal();
    }

    public function resetFilters()
    {
        $this->search = '';
        $this->statusFilter = 'all';
        $this->sortBy = 'percent_desc';
    }

    public function with(TagService $tagService)
    {
        $userId = Auth::id();
        $allBudgets = Budget::with('user')->get();

        $startOfMonth = now()->startOfMonth()->toDateString();
        $endOfMonth = now()->endOfMonth()->toDateString();

        $monthlyDebits = Transaction::with('splits')
            ->where('type', 'debit')
            ->where('exclude_from_stats', false)
            ->whereBetween('date', [$startOfMonth, $endOfMonth])
            ->get(['id', 'amount', 'tag', 'tag_id']);

        $statusCounts = [
            'all' => $allBudgets->count(),
            'exceeded' => 0,
            'warning' => 0,
            'on_track' => 0,
        ];

        foreach ($allBudgets as $b) {
            $budgetTagLower = mb_strtolower((string) $b->tag);
            $spent = 0.0;
            $txCount = 0;

            foreach ($monthlyDebits as $tx) {
                if ($tx->splits->isNotEmpty()) {
                    $splitMatchTotal = 0.0;
                    $matched = false;
                    foreach ($tx->splits as $split) {
                        if (
                            mb_strtolower((string) $split->tag) === $budgetTagLower
                            || ($b->tag_id !== null && $split->tag_id !== null && (int) $split->tag_id === (int) $b->tag_id)
                        ) {
                            $splitMatchTotal += (float) $split->amount;
                            $matched = true;
                        }
                    }
                    if ($matched) {
                        $spent += $splitMatchTotal;
                        $txCount++;
                    }
                } elseif (
                    mb_strtolower((string) $tx->tag) === $budgetTagLower
                    || ($b->tag_id !== null && $tx->tag_id !== null && (int) $tx->tag_id === (int) $b->tag_id)
                ) {
                    $spent += (float) $tx->amount;
                    $txCount++;
                }
            }

            $b->spent = (float) $spent;
            $b->tx_count = $txCount;
            $b->percent = $b->amount > 0 ? ($b->spent / (float) $b->amount) * 100 : 0.0;
            $b->remaining = (float) $b->amount - $b->spent;
            $b->status = $b->percent >= 100 ? 'exceeded' : ($b->percent >= 80 ? 'warning' : 'on_track');

            $statusCounts[$b->status]++;
        }

        $totalBudgetLimit = (float) $allBudgets->sum('amount');
        $totalBudgetSpent = (float) $allBudgets->sum('spent');
        $totalBudgetRemaining = $totalBudgetLimit - $totalBudgetSpent;
        $overallPercent = $totalBudgetLimit > 0 ? ($totalBudgetSpent / $totalBudgetLimit) * 100 : 0.0;

        $searchTerm = mb_strtolower(trim((string) $this->search));
        $filteredBudgets = $allBudgets->filter(function ($b) use ($searchTerm) {
            if ($searchTerm !== '') {
                $matchesTag = str_contains(mb_strtolower((string) $b->tag), $searchTerm);
                $matchesCreator = str_contains(mb_strtolower((string) $b->creator_name), $searchTerm);
                if (!$matchesTag && !$matchesCreator) {
                    return false;
                }
            }

            if ($this->statusFilter !== 'all' && $b->status !== $this->statusFilter) {
                return false;
            }

            return true;
        });

        $filteredBudgets = match ($this->sortBy) {
            'spent_desc' => $filteredBudgets->sortByDesc('spent'),
            'amount_desc' => $filteredBudgets->sortByDesc(fn ($b) => (float) $b->amount),
            'name_asc' => $filteredBudgets->sortBy(fn ($b) => mb_strtolower((string) $b->tag)),
            default => $filteredBudgets->sortByDesc('percent'),
        };

        $tags = $tagService->getTags($userId);
        $tagColorMap = $tags->pluck('color', 'name')->all();

        $deletingBudget = $this->confirmingDeleteId
            ? $allBudgets->firstWhere('id', $this->confirmingDeleteId)
            : null;

        return [
            'budgets' => $filteredBudgets->values(),
            'totalBudgetsCount' => $allBudgets->count(),
            'statusCounts' => $statusCounts,
            'tags' => $tags,
            'tagColorMap' => $tagColorMap,
            'totalBudgetLimit' => $totalBudgetLimit,
            'totalBudgetSpent' => $totalBudgetSpent,
            'totalBudgetRemaining' => $totalBudgetRemaining,
            'overallPercent' => $overallPercent,
            'startOfMonth' => $startOfMonth,
            'endOfMonth' => $endOfMonth,
            'deletingBudget' => $deletingBudget,
        ];
    }
};
?>

<div class="p-6 w-full mx-auto space-y-6 bg-slate-50 min-h-screen">

    <!-- Header Summary Section -->
    <header class="flex flex-col sm:flex-row justify-between items-start sm:items-center bg-white p-6 lg:p-7 rounded-3xl shadow-sm border border-slate-100 gap-4">
        <div>
            <div class="flex flex-wrap items-center gap-3">
                <h1 class="text-3xl font-bold text-slate-900 tracking-tight">Budgets Overview</h1>
                <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-bold bg-indigo-50 text-indigo-600 border border-indigo-100">
                    {{ now()->format('F Y') }}
                </span>
            </div>
            <p class="text-slate-500 mt-1">Manage monthly spending targets and limits for your categories</p>
        </div>

        <button type="button" wire:click="openCreateModal"
            class="bg-indigo-600 hover:bg-indigo-700 text-white px-5 py-3 rounded-2xl font-bold transition-all shadow-lg shadow-indigo-100 flex items-center gap-2 shrink-0 active:scale-95">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                <path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd" />
            </svg>
            Set Budget Limit
        </button>
    </header>

    <!-- Flash Notifications -->
    @if(session()->has('budget-message'))
        <div class="p-4 bg-emerald-50 text-emerald-700 rounded-2xl text-sm font-semibold border border-emerald-100 flex items-center gap-2.5 shadow-sm">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5 text-emerald-500 shrink-0" viewBox="0 0 20 20" fill="currentColor">
                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd" />
            </svg>
            <span>{{ session('budget-message') }}</span>
        </div>
    @endif
    @if(session()->has('budget-error'))
        <div class="p-4 bg-rose-50 text-rose-700 rounded-2xl text-sm font-semibold border border-rose-100 flex items-center gap-2.5 shadow-sm">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5 text-rose-500 shrink-0" viewBox="0 0 20 20" fill="currentColor">
                <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7 4a1 1 0 11-2 0 1 1 0 012 0zm-1-9a1 1 0 00-1 1v4a1 1 0 102 0V6a1 1 0 00-1-1z" clip-rule="evenodd" />
            </svg>
            <span>{{ session('budget-error') }}</span>
        </div>
    @endif

    <!-- Metrics Summary Widgets -->
    @php
        $overallBarColor = $overallPercent >= 100 ? 'bg-rose-500' : ($overallPercent >= 80 ? 'bg-amber-500' : 'bg-emerald-500');
        $overallTextColor = $overallPercent >= 100 ? 'text-rose-600' : ($overallPercent >= 80 ? 'text-amber-600' : 'text-emerald-600');
    @endphp
    <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
        <div class="bg-white p-6 rounded-2xl shadow-sm border border-slate-100 border-l-4 border-l-indigo-500">
            <div class="flex items-center justify-between gap-2">
                <p class="text-xs font-bold text-slate-500 uppercase tracking-wider">Total Monthly Limit</p>
                <span class="text-xs font-semibold text-slate-400">
                    {{ $totalBudgetsCount }} {{ Str::plural('category', $totalBudgetsCount) }}
                </span>
            </div>
            <p class="text-2xl font-bold text-slate-900 mt-2 tabular-nums"
                x-text="showBalances ? '₹{{ number_format($totalBudgetLimit, 2) }}' : '₹ ••••'"></p>
        </div>

        <div class="bg-white p-6 rounded-2xl shadow-sm border border-slate-100 border-l-4 border-l-rose-500">
            <div class="flex items-center justify-between gap-2">
                <p class="text-xs font-bold text-slate-500 uppercase tracking-wider">Total Budgeted Spent</p>
                <span class="text-xs font-bold {{ $overallTextColor }} tabular-nums">
                    {{ number_format($overallPercent, 0) }}% used
                </span>
            </div>
            <p class="text-2xl font-bold text-slate-900 mt-2 tabular-nums"
                x-text="showBalances ? '₹{{ number_format($totalBudgetSpent, 2) }}' : '₹ ••••'"></p>
            <div class="w-full bg-slate-100 h-1.5 rounded-full overflow-hidden mt-3">
                <div class="{{ $overallBarColor }} h-full rounded-full transition-all duration-500"
                    style="width: {{ min($overallPercent, 100) }}%"></div>
            </div>
        </div>

        <div class="bg-white p-6 rounded-2xl shadow-sm border border-slate-100 border-l-4 border-l-emerald-500">
            <div class="flex items-center justify-between gap-2">
                <p class="text-xs font-bold text-slate-500 uppercase tracking-wider">Total Remaining</p>
                @if($statusCounts['exceeded'] > 0)
                    <span class="text-xs font-bold text-rose-600">
                        {{ $statusCounts['exceeded'] }} over limit
                    </span>
                @elseif($statusCounts['warning'] > 0)
                    <span class="text-xs font-bold text-amber-600">
                        {{ $statusCounts['warning'] }} near limit
                    </span>
                @elseif($totalBudgetsCount > 0)
                    <span class="text-xs font-bold text-emerald-600">All on track</span>
                @endif
            </div>
            <p class="text-2xl font-bold text-slate-900 mt-2 tabular-nums"
                :class="showBalances ? '{{ $totalBudgetRemaining >= 0 ? 'text-emerald-600' : 'text-rose-600' }}' : 'text-slate-900'"
                x-text="showBalances ? '{{ $totalBudgetRemaining < 0 ? '-' : '' }}₹{{ number_format(abs($totalBudgetRemaining), 2) }}' : '₹ ••••'"></p>
        </div>
    </div>

    <!-- Full-Width Budgets Ledger Table Card -->
    <div class="bg-white rounded-3xl shadow-sm border border-slate-100 overflow-hidden">
        <!-- Toolbar: Search, Status Pills, Sort -->
        <div class="p-5 border-b border-slate-100 bg-slate-50/50 flex flex-col xl:flex-row gap-4 xl:items-center justify-between">
            <!-- Search Input -->
            <div class="relative flex-1 max-w-md">
                <span class="absolute left-4 top-1/2 -translate-y-1/2 text-slate-400">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                    </svg>
                </span>
                <input type="text" wire:model.live.debounce.250ms="search"
                    placeholder="Search budgets by tag or member..."
                    class="w-full pl-11 pr-4 py-2.5 bg-white border border-slate-200 rounded-2xl text-sm font-medium text-slate-800 focus:ring-4 focus:ring-indigo-50 focus:border-indigo-500 transition-all">
            </div>

            <!-- Filter Pills & Sort -->
            <div class="flex flex-wrap items-center gap-2.5">
                <div class="flex items-center gap-1.5 overflow-x-auto pb-0.5 sm:pb-0">
                    @php
                        $filterOptions = [
                            'all' => ['label' => 'All', 'count' => $statusCounts['all'], 'active' => 'bg-slate-900 text-white border-slate-900'],
                            'exceeded' => ['label' => 'Exceeded', 'count' => $statusCounts['exceeded'], 'active' => 'bg-rose-600 text-white border-rose-600'],
                            'warning' => ['label' => '80%+', 'count' => $statusCounts['warning'], 'active' => 'bg-amber-500 text-white border-amber-500'],
                            'on_track' => ['label' => 'On Track', 'count' => $statusCounts['on_track'], 'active' => 'bg-emerald-600 text-white border-emerald-600'],
                        ];
                    @endphp
                    @foreach($filterOptions as $key => $opt)
                        <button type="button" wire:click="$set('statusFilter', '{{ $key }}')"
                            class="px-3.5 py-2 rounded-xl text-xs font-bold border transition-all whitespace-nowrap flex items-center gap-1.5 {{ $statusFilter === $key ? $opt['active'] . ' shadow-sm' : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50 hover:text-slate-900' }}">
                            <span>{{ $opt['label'] }}</span>
                            <span class="px-1.5 py-0.5 rounded-md text-[10px] font-black {{ $statusFilter === $key ? 'bg-white/20 text-white' : 'bg-slate-100 text-slate-500' }}">
                                {{ $opt['count'] }}
                            </span>
                        </button>
                    @endforeach
                </div>

                <select wire:model.live="sortBy"
                    class="bg-white border border-slate-200 rounded-xl px-3.5 py-2 text-xs font-bold text-slate-700 focus:ring-4 focus:ring-indigo-50 focus:border-indigo-500 transition-all outline-none cursor-pointer">
                    <option value="percent_desc">Sort: Highest % Used</option>
                    <option value="spent_desc">Sort: Highest Spent</option>
                    <option value="amount_desc">Sort: Highest Limit</option>
                    <option value="name_asc">Sort: Category A–Z</option>
                </select>

                @if($search !== '' || $statusFilter !== 'all' || $sortBy !== 'percent_desc')
                    <button type="button" wire:click="resetFilters"
                        class="px-3.5 py-2 bg-slate-100 text-slate-600 rounded-xl font-bold hover:bg-slate-200 transition-all text-xs uppercase tracking-wider">
                        Reset
                    </button>
                @endif
            </div>
        </div>

        <!-- Table Content -->
        @if($budgets->isNotEmpty())
            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse min-w-[780px]">
                    <thead>
                        <tr class="bg-slate-50/70 border-b border-slate-100">
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Category</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest w-60">Utilization</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest text-right">Spent</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest text-right">Monthly Limit</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest text-right">Remaining</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Status</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($budgets as $b)
                            @php
                                $tagColor = $tagColorMap[$b->tag] ?? '#6366f1';
                                $percent = $b->percent;
                                $clampedPercent = min($percent, 100);
                                $barColor = $percent >= 100 ? 'bg-rose-500' : ($percent >= 80 ? 'bg-amber-500' : 'bg-emerald-500');
                                $textColor = $percent >= 100 ? 'text-rose-600' : ($percent >= 80 ? 'text-amber-600' : 'text-emerald-600');
                                $pillClass = $percent >= 100
                                    ? 'bg-rose-50 text-rose-600 border-rose-200/70'
                                    : ($percent >= 80
                                        ? 'bg-amber-50 text-amber-700 border-amber-200/70'
                                        : 'bg-emerald-50 text-emerald-700 border-emerald-200/70');
                                $statusLabel = $percent >= 100 ? 'Exceeded' : ($percent >= 80 ? 'Near Limit' : 'On Track');
                                $txUrl = '/transactions?' . http_build_query([
                                    'tagFilter' => $b->tag,
                                    'typeFilter' => 'debit',
                                    'fromDate' => $startOfMonth,
                                    'toDate' => $endOfMonth,
                                ]);
                            @endphp
                            <tr wire:key="budget-row-{{ $b->id }}" class="group hover:bg-slate-50/80 transition-colors">
                                <!-- Category -->
                                <td class="px-6 py-4">
                                    <div class="flex items-center gap-3">
                                        <span class="h-3.5 w-3.5 rounded-full shrink-0 ring-4 ring-slate-100"
                                            style="background-color: {{ $tagColor }}"></span>
                                        <div class="min-w-0">
                                            <div class="text-sm font-bold text-slate-900 truncate">{{ $b->tag }}</div>
                                            <div class="flex items-center gap-2 text-xs text-slate-400 mt-0.5">
                                                @if($b->creator_name)
                                                    <span>By {{ $b->creator_name }}</span>
                                                    <span>&bull;</span>
                                                @endif
                                                <a href="{{ $txUrl }}"
                                                    class="font-semibold text-slate-500 hover:text-indigo-600 hover:underline transition-colors">
                                                    {{ $b->tx_count }} {{ Str::plural('txn', $b->tx_count) }} this month
                                                </a>
                                            </div>
                                        </div>
                                    </div>
                                </td>

                                <!-- Utilization Bar -->
                                <td class="px-6 py-4">
                                    <div class="flex items-center gap-3">
                                        <div class="flex-1 bg-slate-100 h-2.5 rounded-full overflow-hidden">
                                            <div class="{{ $barColor }} h-full rounded-full transition-all duration-500"
                                                style="width: {{ $clampedPercent }}%"></div>
                                        </div>
                                        <span class="text-xs font-black {{ $textColor }} tabular-nums w-11 text-right">
                                            {{ number_format($percent, 0) }}%
                                        </span>
                                    </div>
                                </td>

                                <!-- Spent -->
                                <td class="px-6 py-4 text-right whitespace-nowrap">
                                    <span class="text-sm font-black text-slate-900 tabular-nums"
                                        x-text="showBalances ? '₹{{ number_format($b->spent, 2) }}' : '₹ ••••'"></span>
                                </td>

                                <!-- Monthly Limit -->
                                <td class="px-6 py-4 text-right whitespace-nowrap">
                                    <span class="text-sm font-semibold text-slate-500 tabular-nums"
                                        x-text="showBalances ? '₹{{ number_format($b->amount, 2) }}' : '₹ ••••'"></span>
                                </td>

                                <!-- Remaining / Exceeded -->
                                <td class="px-6 py-4 text-right whitespace-nowrap">
                                    @if($b->remaining >= 0)
                                        <span class="text-sm font-bold text-emerald-600 tabular-nums"
                                            x-text="showBalances ? '₹{{ number_format($b->remaining, 2) }}' : '₹ ••••'"></span>
                                    @else
                                        <div class="flex flex-col items-end">
                                            <span class="text-sm font-bold text-rose-600 tabular-nums"
                                                x-text="showBalances ? '-₹{{ number_format(abs($b->remaining), 2) }}' : '₹ ••••'"></span>
                                            <span class="text-[10px] font-bold uppercase tracking-wider text-rose-400">Over limit</span>
                                        </div>
                                    @endif
                                </td>

                                <!-- Status Pill -->
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-xl border text-xs font-bold {{ $pillClass }}">
                                        <span class="h-1.5 w-1.5 rounded-full {{ $barColor }}"></span>
                                        {{ $statusLabel }}
                                    </span>
                                </td>

                                <!-- Actions -->
                                <td class="px-6 py-4 text-right whitespace-nowrap">
                                    <div class="inline-flex items-center justify-end gap-1">
                                        <a href="{{ $txUrl }}"
                                            class="p-2 text-slate-400 hover:text-slate-700 hover:bg-slate-100 rounded-xl transition-all"
                                            title="View matching transactions">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
                                            </svg>
                                        </a>
                                        <button type="button" wire:click="editBudget({{ $b->id }})"
                                            class="p-2 text-slate-400 hover:text-indigo-600 hover:bg-indigo-50 rounded-xl transition-all"
                                            title="Edit budget limit">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                                            </svg>
                                        </button>
                                        <button type="button" wire:click="confirmDelete({{ $b->id }})"
                                            class="p-2 text-slate-400 hover:text-rose-600 hover:bg-rose-50 rounded-xl transition-all"
                                            title="Delete budget">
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
                <span>Showing {{ $budgets->count() }} of {{ $totalBudgetsCount }} {{ Str::plural('budget', $totalBudgetsCount) }}</span>
                <span>Period: {{ now()->startOfMonth()->format('d M') }} – {{ now()->endOfMonth()->format('d M, Y') }}</span>
            </div>
        @elseif($totalBudgetsCount > 0)
            <!-- Filtered Empty State -->
            <div class="p-12 text-center flex flex-col items-center justify-center">
                <div class="h-14 w-14 rounded-2xl bg-slate-100 text-slate-400 flex items-center justify-center mb-4">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                    </svg>
                </div>
                <h4 class="text-lg font-bold text-slate-800">No matching budgets found</h4>
                <p class="text-sm text-slate-500 mt-1 max-w-sm">Try adjusting your search query or switching back to all statuses.</p>
                <button type="button" wire:click="resetFilters"
                    class="mt-4 px-5 py-2.5 bg-slate-900 text-white rounded-xl text-xs font-bold hover:bg-slate-800 transition-all">
                    Reset Filters
                </button>
            </div>
        @else
            <!-- Zero Budgets Empty State -->
            <div class="p-14 text-center flex flex-col items-center justify-center">
                <div class="h-16 w-16 rounded-2xl bg-indigo-50 text-indigo-500 flex items-center justify-center mb-4">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-8 w-8" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.6" d="M9 7h6m0 10v-3m-3 3h.01M9 17h.01M9 14h.01M12 14h.01M15 11h.01M12 11h.01M9 11h.01M7 21h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z" />
                    </svg>
                </div>
                <h4 class="text-lg font-bold text-slate-800">No active budgets yet</h4>
                <p class="text-sm text-slate-500 mt-1 max-w-sm">Set monthly spending targets per category tag to track utilization and get alerts before overspending.</p>
                <button type="button" wire:click="openCreateModal"
                    class="mt-5 px-5 py-3 bg-indigo-600 hover:bg-indigo-700 text-white rounded-2xl text-sm font-bold shadow-lg shadow-indigo-100 transition-all flex items-center gap-2">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor">
                        <path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd" />
                    </svg>
                    Create Your First Budget
                </button>
            </div>
        @endif
    </div>

    <!-- Create / Edit Budget Modal -->
    @if($showBudgetModal)
        <div class="fixed inset-0 z-[100] flex items-center justify-center p-4 bg-slate-900/60 backdrop-blur-sm"
            role="dialog" aria-modal="true" wire:click.self="closeModal" @keydown.escape.window="$wire.closeModal()">
            <div class="bg-white rounded-3xl shadow-2xl border border-slate-100 max-w-md w-full overflow-hidden">
                <div class="p-6 text-white flex items-start justify-between gap-4"
                    style="background: linear-gradient(to bottom right, #4f46e5, #6366f1);">
                    <div>
                        <h3 class="text-lg font-bold">{{ $editingBudgetId ? 'Edit Budget Target' : 'Create Budget Target' }}</h3>
                        <p class="text-xs text-indigo-100 mt-1">Assign a maximum monthly limit to a specific category tag</p>
                    </div>
                    <button type="button" wire:click="closeModal"
                        class="p-1.5 rounded-xl text-indigo-100 hover:text-white hover:bg-white/15 transition-all">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <div class="p-6">
                    @if($editingBudgetId)
                        <form wire:submit="updateBudget" class="space-y-4">
                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-slate-500 uppercase ml-1">Select Tag</label>
                                <select wire:model="editTag"
                                    class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-medium text-slate-800">
                                    <option value="">Select a tag...</option>
                                    @if($editTag && !$tags->contains('name', $editTag))
                                        <option value="{{ $editTag }}">{{ $editTag }}</option>
                                    @endif
                                    @foreach($tags as $t)
                                        <option value="{{ $t->name }}">{{ $t->name }}</option>
                                    @endforeach
                                </select>
                                @error('editTag') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                            </div>

                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-slate-500 uppercase ml-1">Monthly Amount Limit (₹)</label>
                                <input type="number" step="0.01" min="0.01" wire:model="editAmount"
                                    class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-900 tabular-nums"
                                    placeholder="e.g. 5000">
                                @error('editAmount') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                            </div>

                            <div class="flex gap-2.5 pt-3">
                                <button type="button" wire:click="cancelEdit"
                                    class="px-5 py-3 bg-slate-100 border border-slate-200 text-slate-600 rounded-xl font-bold hover:bg-slate-200 transition-all">
                                    Cancel
                                </button>
                                <button type="submit" wire:loading.attr="disabled"
                                    class="flex-1 py-3 bg-indigo-600 text-white rounded-xl font-bold hover:bg-indigo-700 transition-all shadow-md shadow-indigo-100 disabled:opacity-60">
                                    <span wire:loading.remove wire:target="updateBudget">Update Budget</span>
                                    <span wire:loading wire:target="updateBudget">Updating...</span>
                                </button>
                            </div>
                        </form>
                    @else
                        <form wire:submit="createBudget" class="space-y-4">
                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-slate-500 uppercase ml-1">Select Tag</label>
                                <select wire:model="tag"
                                    class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-medium text-slate-800">
                                    <option value="">Select a tag...</option>
                                    @foreach($tags as $t)
                                        <option value="{{ $t->name }}">{{ $t->name }}</option>
                                    @endforeach
                                </select>
                                @error('tag') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                            </div>

                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-slate-500 uppercase ml-1">Monthly Amount Limit (₹)</label>
                                <input type="number" step="0.01" min="0.01" wire:model="amount"
                                    class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-900 tabular-nums"
                                    placeholder="e.g. 15000">
                                @error('amount') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                            </div>

                            <div class="flex gap-2.5 pt-3">
                                <button type="button" wire:click="closeModal"
                                    class="px-5 py-3 bg-slate-100 border border-slate-200 text-slate-600 rounded-xl font-bold hover:bg-slate-200 transition-all">
                                    Cancel
                                </button>
                                <button type="submit" wire:loading.attr="disabled"
                                    class="flex-1 py-3 bg-indigo-600 text-white rounded-xl font-bold hover:bg-indigo-700 transition-all shadow-lg shadow-indigo-100 disabled:opacity-60">
                                    <span wire:loading.remove wire:target="createBudget">Set Budget Limit</span>
                                    <span wire:loading wire:target="createBudget">Saving...</span>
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
                    <h3 class="text-xl font-bold text-slate-900">Delete Budget?</h3>
                    <p class="text-sm text-slate-500 mt-2">
                        @if($deletingBudget)
                            Remove the monthly budget limit for <span class="font-bold text-slate-800">{{ $deletingBudget->tag }}</span>? Existing transactions will not be affected.
                        @else
                            Are you sure you want to delete this budget limit? Existing transactions will not be affected.
                        @endif
                    </p>
                </div>
                <div class="flex gap-3 pt-1">
                    <button type="button" wire:click="cancelDelete"
                        class="flex-1 py-3 bg-slate-100 text-slate-700 rounded-xl font-bold hover:bg-slate-200 transition-all">
                        Cancel
                    </button>
                    <button type="button" wire:click="deleteBudget"
                        class="flex-1 py-3 bg-rose-600 text-white rounded-xl font-bold hover:bg-rose-700 transition-all shadow-md shadow-rose-100">
                        Delete
                    </button>
                </div>
            </div>
        </div>
    @endif
</div>
