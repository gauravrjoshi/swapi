<?php

use Livewire\Volt\Component;
use App\Models\PersonalSubscription;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Carbon\Carbon;

new class extends Component {
    public $name = '';
    public $amount = '';
    public $billing_cycle = 'monthly';
    public $next_renewal_date = '';
    public $is_active = true;

    public $search = '';
    public $statusFilter = 'all'; // all | active | due_soon | paused
    public $cycleFilter = 'all';  // all | daily | weekly | monthly | yearly
    public $sortBy = 'renewal_asc'; // renewal_asc | monthly_desc | amount_desc | name_asc

    public $showSubscriptionModal = false;
    public $editingSubscriptionId = null;
    public $editName = '';
    public $editAmount = '';
    public $editBillingCycle = 'monthly';
    public $editNextRenewalDate = '';
    public $editIsActive = true;

    public $confirmingDeleteId = null;

    public function openCreateModal()
    {
        $this->resetValidation();
        $this->reset([
            'editingSubscriptionId', 'editName', 'editAmount', 'editBillingCycle', 'editNextRenewalDate', 'editIsActive',
            'name', 'amount', 'billing_cycle', 'next_renewal_date', 'is_active',
        ]);
        $this->billing_cycle = 'monthly';
        $this->is_active = true;
        $this->showSubscriptionModal = true;
    }

    public function closeModal()
    {
        $this->resetValidation();
        $this->reset([
            'editingSubscriptionId', 'editName', 'editAmount', 'editBillingCycle', 'editNextRenewalDate', 'editIsActive',
            'name', 'amount', 'billing_cycle', 'next_renewal_date', 'is_active', 'showSubscriptionModal',
        ]);
        $this->billing_cycle = 'monthly';
        $this->is_active = true;
    }

    public function createSubscription()
    {
        $userId = Auth::id();

        $this->validate([
            'name' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0.01',
            'billing_cycle' => 'required|string|in:daily,weekly,monthly,yearly',
            'next_renewal_date' => 'required|date|after_or_equal:today',
        ]);

        PersonalSubscription::create([
            'user_id' => $userId,
            'name' => $this->name,
            'amount' => $this->amount,
            'billing_cycle' => $this->billing_cycle,
            'next_renewal_date' => $this->next_renewal_date,
            'is_active' => $this->is_active,
        ]);

        $this->closeModal();
        session()->flash('subscription-message', 'Subscription created successfully.');
    }

    public function editSubscription($id)
    {
        $sub = PersonalSubscription::findOrFail($id);
        $this->resetValidation();
        $this->editingSubscriptionId = $sub->id;
        $this->editName = $sub->name;
        $this->editAmount = $sub->amount;
        $this->editBillingCycle = $sub->billing_cycle;
        $this->editNextRenewalDate = $sub->next_renewal_date->format('Y-m-d');
        $this->editIsActive = $sub->is_active;
        $this->showSubscriptionModal = true;
    }

    public function updateSubscription()
    {
        $this->validate([
            'editName' => 'required|string|max:255',
            'editAmount' => 'required|numeric|min:0.01',
            'editBillingCycle' => 'required|string|in:daily,weekly,monthly,yearly',
            'editNextRenewalDate' => 'required|date',
        ]);

        $sub = PersonalSubscription::findOrFail($this->editingSubscriptionId);
        $sub->update([
            'name' => $this->editName,
            'amount' => $this->editAmount,
            'billing_cycle' => $this->editBillingCycle,
            'next_renewal_date' => $this->editNextRenewalDate,
            'is_active' => $this->editIsActive,
        ]);

        $this->cancelEdit();
        session()->flash('subscription-message', 'Subscription updated successfully.');
    }

    public function confirmDelete($id)
    {
        $this->confirmingDeleteId = $id;
    }

    public function cancelDelete()
    {
        $this->confirmingDeleteId = null;
    }

    public function deleteSubscription($id = null)
    {
        $targetId = $id ?? $this->confirmingDeleteId;
        if (!$targetId) {
            return;
        }

        PersonalSubscription::findOrFail($targetId)->delete();
        $this->confirmingDeleteId = null;
        session()->flash('subscription-message', 'Subscription deleted successfully.');
    }

    public function toggleActive($id)
    {
        $sub = PersonalSubscription::findOrFail($id);
        $sub->update([
            'is_active' => !$sub->is_active,
        ]);
    }

    public function cancelEdit()
    {
        $this->closeModal();
    }

    public function resetFilters()
    {
        $this->search = '';
        $this->statusFilter = 'all';
        $this->cycleFilter = 'all';
        $this->sortBy = 'renewal_asc';
    }

    public function with()
    {
        $allSubscriptions = PersonalSubscription::with('user:id,name')->get();

        $totalActive = 0;
        $totalMonthlyCost = 0.0;
        $upcomingRenewal = null;
        $closestDiffDays = null;

        $statusCounts = [
            'all' => $allSubscriptions->count(),
            'active' => 0,
            'due_soon' => 0,
            'paused' => 0,
        ];

        $today = Carbon::today();

        foreach ($allSubscriptions as $s) {
            $renewalDate = Carbon::parse($s->next_renewal_date)->startOfDay();
            $s->days_left = $today->diffInDays($renewalDate, false);

            $monthlyEquivalent = match ($s->billing_cycle) {
                'daily' => (float) $s->amount * 30,
                'weekly' => (float) $s->amount * 52 / 12,
                'yearly' => (float) $s->amount / 12,
                default => (float) $s->amount,
            };
            $s->monthly_equivalent = $monthlyEquivalent;

            if ($s->is_active) {
                $totalActive++;
                $statusCounts['active']++;
                $totalMonthlyCost += $monthlyEquivalent;

                if ($s->days_left <= 7) {
                    $statusCounts['due_soon']++;
                }

                if ($s->days_left >= 0) {
                    if ($upcomingRenewal === null || $s->days_left < $closestDiffDays) {
                        $upcomingRenewal = $s;
                        $closestDiffDays = $s->days_left;
                    }
                }
            } else {
                $statusCounts['paused']++;
            }
        }

        $searchTerm = mb_strtolower(trim((string) $this->search));
        $filtered = $allSubscriptions->filter(function ($s) use ($searchTerm) {
            if ($searchTerm !== '') {
                $matchesName = str_contains(mb_strtolower((string) $s->name), $searchTerm);
                $matchesCreator = str_contains(mb_strtolower((string) $s->creator_name), $searchTerm);
                if (!$matchesName && !$matchesCreator) {
                    return false;
                }
            }

            if ($this->statusFilter === 'active' && !$s->is_active) {
                return false;
            }
            if ($this->statusFilter === 'paused' && $s->is_active) {
                return false;
            }
            if ($this->statusFilter === 'due_soon' && (!$s->is_active || $s->days_left > 7)) {
                return false;
            }

            if ($this->cycleFilter !== 'all' && $s->billing_cycle !== $this->cycleFilter) {
                return false;
            }

            return true;
        });

        $filtered = match ($this->sortBy) {
            'monthly_desc' => $filtered->sortByDesc('monthly_equivalent'),
            'amount_desc' => $filtered->sortByDesc(fn ($s) => (float) $s->amount),
            'name_asc' => $filtered->sortBy(fn ($s) => mb_strtolower((string) $s->name)),
            default => $filtered->sortBy(fn ($s) => ($s->is_active ? 0 : 1000000) + $s->days_left),
        };

        $deletingSubscription = $this->confirmingDeleteId
            ? $allSubscriptions->firstWhere('id', $this->confirmingDeleteId)
            : null;

        return [
            'subscriptions' => $filtered->values(),
            'totalSubscriptionsCount' => $allSubscriptions->count(),
            'statusCounts' => $statusCounts,
            'totalActive' => $totalActive,
            'totalMonthlyCost' => (float) $totalMonthlyCost,
            'upcomingRenewal' => $upcomingRenewal,
            'deletingSubscription' => $deletingSubscription,
        ];
    }
};
?>

<div class="p-6 w-full mx-auto space-y-6 bg-slate-50 min-h-screen">
    <!-- Header Summary Section -->
    <header class="flex flex-col sm:flex-row justify-between items-start sm:items-center bg-white p-6 lg:p-7 rounded-3xl shadow-sm border border-slate-100 gap-4">
        <div>
            <div class="flex flex-wrap items-center gap-3">
                <h1 class="text-3xl font-bold text-slate-900 tracking-tight">Subscriptions</h1>
                <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-bold bg-indigo-50 text-indigo-600 border border-indigo-100">
                    {{ $totalActive }} Active
                </span>
            </div>
            <p class="text-slate-500 mt-1">Track and manage your scheduled renewals and periodic memberships</p>
        </div>

        <button type="button" wire:click="openCreateModal"
            class="bg-indigo-600 hover:bg-indigo-700 text-white px-5 py-3 rounded-2xl font-bold transition-all shadow-lg shadow-indigo-100 flex items-center gap-2 shrink-0 active:scale-95">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                <path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd" />
            </svg>
            Add Subscription
        </button>
    </header>

    <!-- Flash Notifications -->
    @if(session()->has('subscription-message'))
        <div class="p-4 bg-emerald-50 text-emerald-700 rounded-2xl text-sm font-semibold border border-emerald-100 flex items-center gap-2.5 shadow-sm">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5 text-emerald-500 shrink-0" viewBox="0 0 20 20" fill="currentColor">
                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd" />
            </svg>
            <span>{{ session('subscription-message') }}</span>
        </div>
    @endif

    <!-- Metrics Summary Widgets -->
    <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
        <div class="bg-white p-6 rounded-2xl shadow-sm border border-slate-100 border-l-4 border-l-indigo-500">
            <div class="flex items-center justify-between gap-2">
                <p class="text-xs font-bold text-slate-500 uppercase tracking-wider">Active Subscriptions</p>
                <span class="text-xs font-semibold text-slate-400">
                    {{ $statusCounts['paused'] }} paused
                </span>
            </div>
            <p class="text-2xl font-bold text-slate-900 mt-2 tabular-nums">
                {{ $totalActive }}
                <span class="text-sm font-semibold text-slate-400">/ {{ $totalSubscriptionsCount }} total</span>
            </p>
        </div>

        <div class="bg-white p-6 rounded-2xl shadow-sm border border-slate-100 border-l-4 border-l-rose-500">
            <div class="flex items-center justify-between gap-2">
                <p class="text-xs font-bold text-slate-500 uppercase tracking-wider">Est. Monthly Cost</p>
                <span class="text-xs font-semibold text-slate-400 tabular-nums"
                    x-text="showBalances ? '≈ ₹{{ number_format($totalMonthlyCost * 12, 0) }}/yr' : '₹ ••••/yr'"></span>
            </div>
            <p class="text-2xl font-bold text-slate-900 mt-2 tabular-nums"
                x-text="showBalances ? '₹{{ number_format($totalMonthlyCost, 2) }}' : '₹ ••••'"></p>
        </div>

        <div class="bg-white p-6 rounded-2xl shadow-sm border border-slate-100 border-l-4 border-l-emerald-500">
            <div class="flex items-center justify-between gap-2">
                <p class="text-xs font-bold text-slate-500 uppercase tracking-wider">Next Upcoming Renewal</p>
                @if($statusCounts['due_soon'] > 0)
                    <span class="text-xs font-bold text-amber-600">{{ $statusCounts['due_soon'] }} due soon</span>
                @endif
            </div>
            @if($upcomingRenewal)
                <div class="mt-2 flex items-center justify-between gap-3">
                    <div class="min-w-0">
                        <p class="text-base font-bold text-slate-900 truncate">{{ $upcomingRenewal->name }}</p>
                        <p class="text-xs font-semibold text-emerald-600 mt-0.5">
                            @if($upcomingRenewal->days_left == 0)
                                Renews today!
                            @elseif($upcomingRenewal->days_left == 1)
                                Renews tomorrow
                            @else
                                In {{ $upcomingRenewal->days_left }} days ({{ $upcomingRenewal->next_renewal_date->format('M d, Y') }})
                            @endif
                        </p>
                    </div>
                    <span class="px-2.5 py-1 rounded-xl bg-slate-100 text-slate-700 text-xs font-black tabular-nums shrink-0"
                        x-text="showBalances ? '₹{{ number_format($upcomingRenewal->amount, 2) }}' : '₹ ••••'"></span>
                </div>
            @else
                <p class="text-sm font-semibold text-slate-400 mt-2.5">No upcoming renewals found</p>
            @endif
        </div>
    </div>

    <!-- Full-Width Subscriptions Ledger Table Card -->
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
                    placeholder="Search subscriptions by name or member..."
                    class="w-full pl-11 pr-4 py-2.5 bg-white border border-slate-200 rounded-2xl text-sm font-medium text-slate-800 focus:ring-4 focus:ring-indigo-50 focus:border-indigo-500 transition-all">
            </div>

            <!-- Filter Pills, Cycle Filter & Sort -->
            <div class="flex flex-wrap items-center gap-2.5">
                <div class="flex items-center gap-1.5 overflow-x-auto pb-0.5 sm:pb-0">
                    @php
                        $filterOptions = [
                            'all' => ['label' => 'All', 'count' => $statusCounts['all'], 'active' => 'bg-slate-900 text-white border-slate-900'],
                            'active' => ['label' => 'Active', 'count' => $statusCounts['active'], 'active' => 'bg-emerald-600 text-white border-emerald-600'],
                            'due_soon' => ['label' => 'Due Soon', 'count' => $statusCounts['due_soon'], 'active' => 'bg-amber-500 text-white border-amber-500'],
                            'paused' => ['label' => 'Paused', 'count' => $statusCounts['paused'], 'active' => 'bg-slate-600 text-white border-slate-600'],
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

                <select wire:model.live="cycleFilter"
                    class="bg-white border border-slate-200 rounded-xl px-3.5 py-2 text-xs font-bold text-slate-700 focus:ring-4 focus:ring-indigo-50 focus:border-indigo-500 transition-all outline-none cursor-pointer">
                    <option value="all">All Cycles</option>
                    <option value="daily">Daily</option>
                    <option value="weekly">Weekly</option>
                    <option value="monthly">Monthly</option>
                    <option value="yearly">Yearly</option>
                </select>

                <select wire:model.live="sortBy"
                    class="bg-white border border-slate-200 rounded-xl px-3.5 py-2 text-xs font-bold text-slate-700 focus:ring-4 focus:ring-indigo-50 focus:border-indigo-500 transition-all outline-none cursor-pointer">
                    <option value="renewal_asc">Sort: Next Renewal</option>
                    <option value="monthly_desc">Sort: Highest Monthly Cost</option>
                    <option value="amount_desc">Sort: Highest Billing Rate</option>
                    <option value="name_asc">Sort: Name A–Z</option>
                </select>

                @if($search !== '' || $statusFilter !== 'all' || $cycleFilter !== 'all' || $sortBy !== 'renewal_asc')
                    <button type="button" wire:click="resetFilters"
                        class="px-3.5 py-2 bg-slate-100 text-slate-600 rounded-xl font-bold hover:bg-slate-200 transition-all text-xs uppercase tracking-wider">
                        Reset
                    </button>
                @endif
            </div>
        </div>

        <!-- Table Content -->
        @if($subscriptions->isNotEmpty())
            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse min-w-[780px]">
                    <thead>
                        <tr class="bg-slate-50/70 border-b border-slate-100">
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Subscription</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Billing Cycle</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest text-right">Billing Rate</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest text-right">Monthly Equiv.</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Next Renewal</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Status</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($subscriptions as $s)
                            @php
                                $initials = Str::upper(Str::substr(trim($s->name), 0, 2));
                                $cyclePill = match ($s->billing_cycle) {
                                    'yearly' => 'bg-purple-50 text-purple-700 border-purple-200/70',
                                    'monthly' => 'bg-indigo-50 text-indigo-700 border-indigo-200/70',
                                    'weekly' => 'bg-sky-50 text-sky-700 border-sky-200/70',
                                    default => 'bg-slate-100 text-slate-600 border-slate-200/70',
                                };
                            @endphp
                            <tr wire:key="subscription-row-{{ $s->id }}" class="group hover:bg-slate-50/80 transition-colors {{ !$s->is_active ? 'opacity-70' : '' }}">
                                <!-- Name & Creator -->
                                <td class="px-6 py-4">
                                    <div class="flex items-center gap-3">
                                        <div class="h-9 w-9 rounded-xl flex items-center justify-center text-xs font-black shrink-0 {{ $s->is_active ? 'bg-indigo-50 text-indigo-600 border border-indigo-100' : 'bg-slate-100 text-slate-400 border border-slate-200' }}">
                                            {{ $initials }}
                                        </div>
                                        <div class="min-w-0">
                                            <div class="text-sm font-bold text-slate-900 truncate">{{ $s->name }}</div>
                                            @if($s->creator_name)
                                                <div class="text-xs text-slate-400 mt-0.5">By {{ $s->creator_name }}</div>
                                            @endif
                                        </div>
                                    </div>
                                </td>

                                <!-- Billing Cycle -->
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <span class="inline-flex items-center px-2.5 py-1 rounded-xl border text-[11px] font-bold capitalize {{ $s->is_active ? $cyclePill : 'bg-slate-100 text-slate-500 border-slate-200/70' }}">
                                        {{ $s->billing_cycle }}
                                    </span>
                                </td>

                                <!-- Billing Rate -->
                                <td class="px-6 py-4 text-right whitespace-nowrap">
                                    <span class="text-sm font-black text-slate-900 tabular-nums"
                                        x-text="showBalances ? '₹{{ number_format($s->amount, 2) }}' : '₹ ••••'"></span>
                                </td>

                                <!-- Monthly Equivalent -->
                                <td class="px-6 py-4 text-right whitespace-nowrap">
                                    <span class="text-sm font-semibold text-slate-500 tabular-nums"
                                        x-text="showBalances ? '₹{{ number_format($s->monthly_equivalent, 2) }}/mo' : '₹ ••••'"></span>
                                </td>

                                <!-- Next Renewal & Countdown -->
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <div class="text-sm font-bold text-slate-800">{{ $s->next_renewal_date->format('M d, Y') }}</div>
                                    <div class="text-xs font-semibold mt-0.5">
                                        @if(!$s->is_active)
                                            <span class="text-slate-400">Suspended</span>
                                        @elseif($s->days_left < 0)
                                            <span class="text-rose-600">Overdue ({{ abs($s->days_left) }}d)</span>
                                        @elseif($s->days_left == 0)
                                            <span class="text-rose-600">Renews today!</span>
                                        @elseif($s->days_left == 1)
                                            <span class="text-amber-600">Renews tomorrow</span>
                                        @elseif($s->days_left <= 7)
                                            <span class="text-amber-600">In {{ $s->days_left }} days</span>
                                        @else
                                            <span class="text-slate-400">In {{ $s->days_left }} days</span>
                                        @endif
                                    </div>
                                </td>

                                <!-- Status Toggle Pill -->
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <button type="button" wire:click="toggleActive({{ $s->id }})"
                                        title="{{ $s->is_active ? 'Click to pause reminders' : 'Click to resume reminders' }}"
                                        class="inline-flex items-center gap-1.5 px-3 py-1 rounded-xl border text-xs font-bold transition-all cursor-pointer {{ $s->is_active ? 'bg-emerald-50 text-emerald-700 border-emerald-200/70 hover:bg-emerald-100' : 'bg-slate-100 text-slate-500 border-slate-200 hover:bg-slate-200' }}">
                                        <span class="h-1.5 w-1.5 rounded-full {{ $s->is_active ? 'bg-emerald-500' : 'bg-slate-400' }}"></span>
                                        {{ $s->is_active ? 'Active' : 'Paused' }}
                                    </button>
                                </td>

                                <!-- Actions -->
                                <td class="px-6 py-4 text-right whitespace-nowrap">
                                    <div class="inline-flex items-center justify-end gap-1">
                                        <button type="button" wire:click="editSubscription({{ $s->id }})"
                                            class="p-2 text-slate-400 hover:text-indigo-600 hover:bg-indigo-50 rounded-xl transition-all"
                                            title="Edit subscription">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                                            </svg>
                                        </button>
                                        <button type="button" wire:click="confirmDelete({{ $s->id }})"
                                            class="p-2 text-slate-400 hover:text-rose-600 hover:bg-rose-50 rounded-xl transition-all"
                                            title="Delete subscription">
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
                <span>Showing {{ $subscriptions->count() }} of {{ $totalSubscriptionsCount }} {{ Str::plural('subscription', $totalSubscriptionsCount) }}</span>
                <span class="tabular-nums" x-text="showBalances ? 'Active est. annual spend: ₹{{ number_format($totalMonthlyCost * 12, 2) }}' : 'Active est. annual spend: ₹ ••••'"></span>
            </div>
        @elseif($totalSubscriptionsCount > 0)
            <!-- Filtered Empty State -->
            <div class="p-12 text-center flex flex-col items-center justify-center">
                <div class="h-14 w-14 rounded-2xl bg-slate-100 text-slate-400 flex items-center justify-center mb-4">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                    </svg>
                </div>
                <h4 class="text-lg font-bold text-slate-800">No matching subscriptions found</h4>
                <p class="text-sm text-slate-500 mt-1 max-w-sm">Try clearing your search or switching back to all statuses and cycles.</p>
                <button type="button" wire:click="resetFilters"
                    class="mt-4 px-5 py-2.5 bg-slate-900 text-white rounded-xl text-xs font-bold hover:bg-slate-800 transition-all">
                    Reset Filters
                </button>
            </div>
        @else
            <!-- Zero Subscriptions Empty State -->
            <div class="p-14 text-center flex flex-col items-center justify-center">
                <div class="h-16 w-16 rounded-2xl bg-indigo-50 text-indigo-500 flex items-center justify-center mb-4">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-8 w-8" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.6" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                    </svg>
                </div>
                <h4 class="text-lg font-bold text-slate-800">No subscriptions tracked yet</h4>
                <p class="text-sm text-slate-500 mt-1 max-w-sm">Catalog your recurring apps, streaming plans, and memberships to track renewal dates and monthly cost.</p>
                <button type="button" wire:click="openCreateModal"
                    class="mt-5 px-5 py-3 bg-indigo-600 hover:bg-indigo-700 text-white rounded-2xl text-sm font-bold shadow-lg shadow-indigo-100 transition-all flex items-center gap-2">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor">
                        <path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd" />
                    </svg>
                    Add Your First Subscription
                </button>
            </div>
        @endif
    </div>

    <!-- Create / Edit Subscription Modal -->
    @if($showSubscriptionModal)
        <div class="fixed inset-0 z-[100] flex items-center justify-center p-4 bg-slate-900/60 backdrop-blur-sm"
            role="dialog" aria-modal="true" wire:click.self="closeModal" @keydown.escape.window="$wire.closeModal()">
            <div class="bg-white rounded-3xl shadow-2xl border border-slate-100 max-w-md w-full overflow-hidden">
                <div class="p-6 text-white flex items-start justify-between gap-4"
                    style="background: linear-gradient(to bottom right, #4f46e5, #6366f1);">
                    <div>
                        <h3 class="text-lg font-bold">{{ $editingSubscriptionId ? 'Edit Subscription' : 'Add Subscription' }}</h3>
                        <p class="text-xs text-indigo-100 mt-1">Keep track of automatic payment cycles and renewal dates</p>
                    </div>
                    <button type="button" wire:click="closeModal"
                        class="p-1.5 rounded-xl text-indigo-100 hover:text-white hover:bg-white/15 transition-all">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <div class="p-6">
                    @if($editingSubscriptionId)
                        <form wire:submit="updateSubscription" class="space-y-4">
                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-slate-500 uppercase ml-1">Subscription Name</label>
                                <input type="text" wire:model="editName"
                                    class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-800"
                                    placeholder="e.g. Netflix, Spotify">
                                @error('editName') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase ml-1">Billing Amount (₹)</label>
                                    <input type="number" step="0.01" min="0.01" wire:model="editAmount"
                                        class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-900 tabular-nums"
                                        placeholder="e.g. 649">
                                    @error('editAmount') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                                </div>

                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase ml-1">Billing Cycle</label>
                                    <select wire:model="editBillingCycle"
                                        class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-800">
                                        <option value="daily">Daily</option>
                                        <option value="weekly">Weekly</option>
                                        <option value="monthly">Monthly</option>
                                        <option value="yearly">Yearly</option>
                                    </select>
                                    @error('editBillingCycle') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                                </div>
                            </div>

                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-slate-500 uppercase ml-1">Next Renewal Date</label>
                                <input type="date" wire:model="editNextRenewalDate"
                                    class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-800">
                                @error('editNextRenewalDate') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                            </div>

                            <div class="flex items-center gap-2.5 pt-1">
                                <input type="checkbox" wire:model="editIsActive" id="editSubIsActive"
                                    class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500 h-4 w-4">
                                <label for="editSubIsActive" class="text-sm font-bold text-slate-600 select-none cursor-pointer">Active (Send renewal reminders)</label>
                            </div>

                            <div class="flex gap-2.5 pt-3">
                                <button type="button" wire:click="cancelEdit"
                                    class="px-5 py-3 bg-slate-100 border border-slate-200 text-slate-600 rounded-xl font-bold hover:bg-slate-200 transition-all">
                                    Cancel
                                </button>
                                <button type="submit" wire:loading.attr="disabled"
                                    class="flex-1 py-3 bg-indigo-600 text-white rounded-xl font-bold hover:bg-indigo-700 transition-all shadow-md shadow-indigo-100 disabled:opacity-60">
                                    <span wire:loading.remove wire:target="updateSubscription">Update Subscription</span>
                                    <span wire:loading wire:target="updateSubscription">Updating...</span>
                                </button>
                            </div>
                        </form>
                    @else
                        <form wire:submit="createSubscription" class="space-y-4">
                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-slate-500 uppercase ml-1">Subscription Name</label>
                                <input type="text" wire:model="name"
                                    class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-800"
                                    placeholder="e.g. Amazon Prime, Netflix">
                                @error('name') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase ml-1">Billing Amount (₹)</label>
                                    <input type="number" step="0.01" min="0.01" wire:model="amount"
                                        class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-900 tabular-nums"
                                        placeholder="e.g. 199">
                                    @error('amount') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                                </div>

                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-slate-500 uppercase ml-1">Billing Cycle</label>
                                    <select wire:model="billing_cycle"
                                        class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-800">
                                        <option value="daily">Daily</option>
                                        <option value="weekly">Weekly</option>
                                        <option value="monthly">Monthly</option>
                                        <option value="yearly">Yearly</option>
                                    </select>
                                    @error('billing_cycle') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                                </div>
                            </div>

                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-slate-500 uppercase ml-1">Next Renewal Date</label>
                                <input type="date" wire:model="next_renewal_date"
                                    class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-800">
                                @error('next_renewal_date') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                            </div>

                            <div class="flex items-center gap-2.5 pt-1">
                                <input type="checkbox" wire:model="is_active" id="createSubIsActive"
                                    class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500 h-4 w-4">
                                <label for="createSubIsActive" class="text-sm font-bold text-slate-600 select-none cursor-pointer">Active (Send renewal reminders)</label>
                            </div>

                            <div class="flex gap-2.5 pt-3">
                                <button type="button" wire:click="closeModal"
                                    class="px-5 py-3 bg-slate-100 border border-slate-200 text-slate-600 rounded-xl font-bold hover:bg-slate-200 transition-all">
                                    Cancel
                                </button>
                                <button type="submit" wire:loading.attr="disabled"
                                    class="flex-1 py-3 bg-indigo-600 text-white rounded-xl font-bold hover:bg-indigo-700 transition-all shadow-lg shadow-indigo-100 disabled:opacity-60">
                                    <span wire:loading.remove wire:target="createSubscription">Add Subscription</span>
                                    <span wire:loading wire:target="createSubscription">Saving...</span>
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
                    <h3 class="text-xl font-bold text-slate-900">Delete Subscription?</h3>
                    <p class="text-sm text-slate-500 mt-2">
                        @if($deletingSubscription)
                            Remove <span class="font-bold text-slate-800">{{ $deletingSubscription->name }}</span> from your tracked subscriptions?
                        @else
                            Are you sure you want to delete this subscription?
                        @endif
                    </p>
                </div>
                <div class="flex gap-3 pt-1">
                    <button type="button" wire:click="cancelDelete"
                        class="flex-1 py-3 bg-slate-100 text-slate-700 rounded-xl font-bold hover:bg-slate-200 transition-all">
                        Cancel
                    </button>
                    <button type="button" wire:click="deleteSubscription"
                        class="flex-1 py-3 bg-rose-600 text-white rounded-xl font-bold hover:bg-rose-700 transition-all shadow-md shadow-rose-100">
                        Delete
                    </button>
                </div>
            </div>
        </div>
    @endif
</div>
