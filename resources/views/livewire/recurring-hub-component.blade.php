<?php

use Livewire\Volt\Component;
use Livewire\Attributes\Url;
use App\Models\Account;
use App\Models\PersonalSubscription;
use App\Models\RecurringBill;
use App\Services\TagService;
use App\Services\TransactionService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Carbon\Carbon;

new class extends Component {
    // Filter & Sort State
    public $search = '';
    #[Url]
    public $filterTab = 'all'; // all | subscription | bill | income | due_soon | paused
    public $frequencyFilter = 'all'; // all | daily | weekly | monthly | yearly
    public $sortBy = 'due_asc'; // due_asc | monthly_desc | amount_desc | name_asc

    // Create / Edit Modal State
    public $showItemModal = false;
    public $editingSource = null; // 'subscription' | 'bill' | null
    public $editingId = null;
    public $formName = '';
    public $formKind = 'subscription'; // subscription | bill | income
    public $formAmount = '';
    public $formFrequency = 'monthly';
    public $formNextDate = '';
    public $formIsActive = true;

    // Delete Confirmation State
    public $deletingSource = null;
    public $deletingId = null;

    // Log Transaction & Roll Date Modal State
    public $showLogModal = false;
    public $logSource = null;
    public $logId = null;
    public $logName = '';
    public $logKind = 'subscription';
    public $logFrequency = 'monthly';
    public $logCurrentNextDate = '';
    public $logAmount = '';
    public $logAccountId = '';
    public $logTag = '';
    public $logDate = '';
    public $logRollDate = true;

    public function openCreateModal($defaultKind = null)
    {
        $this->resetValidation();
        $this->editingSource = null;
        $this->editingId = null;
        $this->formName = '';
        $this->formKind = $defaultKind ?: (in_array($this->filterTab, ['subscription', 'bill', 'income']) ? $this->filterTab : 'subscription');
        $this->formAmount = '';
        $this->formFrequency = 'monthly';
        $this->formNextDate = now()->toDateString();
        $this->formIsActive = true;
        $this->showItemModal = true;
    }

    public function editItem(string $source, int $id)
    {
        $this->resetValidation();

        if ($source === 'subscription') {
            $item = PersonalSubscription::findOrFail($id);
            $this->editingSource = 'subscription';
            $this->editingId = $item->id;
            $this->formName = $item->name;
            $this->formKind = 'subscription';
            $this->formAmount = $item->amount;
            $this->formFrequency = $item->billing_cycle;
            $this->formNextDate = $item->next_renewal_date->format('Y-m-d');
            $this->formIsActive = $item->is_active;
        } else {
            $item = RecurringBill::findOrFail($id);
            $this->editingSource = 'bill';
            $this->editingId = $item->id;
            $this->formName = $item->name;
            $this->formKind = $item->type === 'income' ? 'income' : 'bill';
            $this->formAmount = $item->amount;
            $this->formFrequency = $item->frequency;
            $this->formNextDate = $item->next_due_date->format('Y-m-d');
            $this->formIsActive = $item->is_active;
        }

        $this->showItemModal = true;
    }

    public function closeItemModal()
    {
        $this->resetValidation();
        $this->showItemModal = false;
        $this->editingSource = null;
        $this->editingId = null;
    }

    public function saveItem()
    {
        $userId = Auth::id();
        $isEditing = $this->editingId !== null;

        $this->validate([
            'formName' => 'required|string|max:255',
            'formKind' => 'required|in:subscription,bill,income',
            'formAmount' => 'required|numeric|min:0.01',
            'formFrequency' => 'required|in:daily,weekly,monthly,yearly',
            'formNextDate' => $isEditing ? 'required|date' : 'required|date|after_or_equal:today',
        ], [], [
            'formName' => 'name',
            'formKind' => 'type',
            'formAmount' => 'amount',
            'formFrequency' => 'frequency',
            'formNextDate' => 'next date',
        ]);

        $targetSource = $this->formKind === 'subscription' ? 'subscription' : 'bill';

        DB::transaction(function () use ($userId, $isEditing, $targetSource) {
            if (!$isEditing) {
                if ($targetSource === 'subscription') {
                    PersonalSubscription::create([
                        'user_id' => $userId,
                        'name' => $this->formName,
                        'amount' => $this->formAmount,
                        'billing_cycle' => $this->formFrequency,
                        'next_renewal_date' => $this->formNextDate,
                        'is_active' => $this->formIsActive,
                    ]);
                } else {
                    RecurringBill::create([
                        'user_id' => $userId,
                        'name' => $this->formName,
                        'amount' => $this->formAmount,
                        'type' => $this->formKind === 'income' ? 'income' : 'expense',
                        'frequency' => $this->formFrequency,
                        'next_due_date' => $this->formNextDate,
                        'is_active' => $this->formIsActive,
                    ]);
                }
                return;
            }

            // Updating existing record (same table vs moved across subscription <-> bill)
            if ($this->editingSource === $targetSource) {
                if ($targetSource === 'subscription') {
                    PersonalSubscription::findOrFail($this->editingId)->update([
                        'name' => $this->formName,
                        'amount' => $this->formAmount,
                        'billing_cycle' => $this->formFrequency,
                        'next_renewal_date' => $this->formNextDate,
                        'is_active' => $this->formIsActive,
                    ]);
                } else {
                    RecurringBill::findOrFail($this->editingId)->update([
                        'name' => $this->formName,
                        'amount' => $this->formAmount,
                        'type' => $this->formKind === 'income' ? 'income' : 'expense',
                        'frequency' => $this->formFrequency,
                        'next_due_date' => $this->formNextDate,
                        'is_active' => $this->formIsActive,
                    ]);
                }
            } else {
                if ($this->editingSource === 'subscription') {
                    $old = PersonalSubscription::findOrFail($this->editingId);
                    RecurringBill::create([
                        'user_id' => $old->user_id ?? $userId,
                        'name' => $this->formName,
                        'amount' => $this->formAmount,
                        'type' => $this->formKind === 'income' ? 'income' : 'expense',
                        'frequency' => $this->formFrequency,
                        'next_due_date' => $this->formNextDate,
                        'is_active' => $this->formIsActive,
                    ]);
                    $old->delete();
                } else {
                    $old = RecurringBill::findOrFail($this->editingId);
                    PersonalSubscription::create([
                        'user_id' => $old->user_id ?? $userId,
                        'name' => $this->formName,
                        'amount' => $this->formAmount,
                        'billing_cycle' => $this->formFrequency,
                        'next_renewal_date' => $this->formNextDate,
                        'is_active' => $this->formIsActive,
                    ]);
                    $old->delete();
                }
            }
        });

        $this->closeItemModal();
        session()->flash('recurring-message', $isEditing ? 'Recurring item updated successfully.' : 'Recurring item created successfully.');
    }

    public function toggleActive(string $source, int $id)
    {
        if ($source === 'subscription') {
            $item = PersonalSubscription::findOrFail($id);
        } else {
            $item = RecurringBill::findOrFail($id);
        }

        $item->update(['is_active' => !$item->is_active]);
    }

    public function confirmDelete(string $source, int $id)
    {
        $this->deletingSource = $source;
        $this->deletingId = $id;
    }

    public function cancelDelete()
    {
        $this->deletingSource = null;
        $this->deletingId = null;
    }

    public function deleteItem()
    {
        if (!$this->deletingSource || !$this->deletingId) {
            return;
        }

        if ($this->deletingSource === 'subscription') {
            PersonalSubscription::findOrFail($this->deletingId)->delete();
        } else {
            RecurringBill::findOrFail($this->deletingId)->delete();
        }

        $this->cancelDelete();
        session()->flash('recurring-message', 'Recurring item deleted successfully.');
    }

    public function openLogModal(string $source, int $id)
    {
        $this->resetValidation();

        if ($source === 'subscription') {
            $item = PersonalSubscription::findOrFail($id);
            $this->logSource = 'subscription';
            $this->logId = $item->id;
            $this->logName = $item->name;
            $this->logKind = 'subscription';
            $this->logFrequency = $item->billing_cycle;
            $this->logCurrentNextDate = $item->next_renewal_date->format('Y-m-d');
            $this->logAmount = $item->amount;
        } else {
            $item = RecurringBill::findOrFail($id);
            $this->logSource = 'bill';
            $this->logId = $item->id;
            $this->logName = $item->name;
            $this->logKind = $item->type === 'income' ? 'income' : 'bill';
            $this->logFrequency = $item->frequency;
            $this->logCurrentNextDate = $item->next_due_date->format('Y-m-d');
            $this->logAmount = $item->amount;
        }

        $defaultAccount = Account::orderBy('name')->first();
        $this->logAccountId = $defaultAccount ? (string) $defaultAccount->id : '';
        $this->logTag = '';
        $this->logDate = now()->toDateString();
        $this->logRollDate = true;
        $this->showLogModal = true;
    }

    public function closeLogModal()
    {
        $this->resetValidation();
        $this->showLogModal = false;
        $this->logSource = null;
        $this->logId = null;
    }

    public function computeNextCycleDate(string $currentDate, string $frequency): string
    {
        $date = Carbon::parse($currentDate)->startOfDay();
        return match ($frequency) {
            'daily' => $date->addDay()->toDateString(),
            'weekly' => $date->addWeek()->toDateString(),
            'yearly' => $date->addYearNoOverflow()->toDateString(),
            default => $date->addMonthNoOverflow()->toDateString(),
        };
    }

    public function logTransaction(TransactionService $transactionService)
    {
        $this->validate([
            'logAccountId' => 'required|integer|exists:accounts,id',
            'logAmount' => 'required|numeric|min:0.01',
            'logDate' => 'required|date',
            'logTag' => 'nullable|string|max:255',
        ], [], [
            'logAccountId' => 'account',
            'logAmount' => 'amount',
            'logDate' => 'date',
            'logTag' => 'category',
        ]);

        $account = Account::findOrFail($this->logAccountId);
        $txType = $this->logKind === 'income' ? 'credit' : 'debit';

        $newNextDate = null;

        DB::transaction(function () use ($transactionService, $account, $txType, &$newNextDate) {
            $transactionService->createTransaction([
                'user_id' => Auth::id(),
                'account_id' => $account->id,
                'account' => $account->name,
                'type' => $txType,
                'amount' => (float) $this->logAmount,
                'date' => $this->logDate,
                'time' => now()->toTimeString(),
                'description' => $this->logName,
                'transaction_details' => $this->logName,
                'tag' => $this->logTag !== '' ? $this->logTag : null,
            ]);

            if ($this->logRollDate) {
                $newNextDate = $this->computeNextCycleDate($this->logCurrentNextDate, $this->logFrequency);
                if ($this->logSource === 'subscription') {
                    PersonalSubscription::findOrFail($this->logId)->update([
                        'next_renewal_date' => $newNextDate,
                    ]);
                } else {
                    RecurringBill::findOrFail($this->logId)->update([
                        'next_due_date' => $newNextDate,
                    ]);
                }
            }
        });

        $loggedName = $this->logName;
        $loggedAmt = number_format((float) $this->logAmount, 2);
        $this->closeLogModal();

        if ($newNextDate) {
            $formattedNext = Carbon::parse($newNextDate)->format('M d, Y');
            session()->flash('recurring-message', "Logged ₹{$loggedAmt} for {$loggedName} and rolled next date to {$formattedNext}.");
        } else {
            session()->flash('recurring-message', "Logged ₹{$loggedAmt} transaction for {$loggedName}.");
        }
    }

    public function resetFilters()
    {
        $this->search = '';
        $this->filterTab = 'all';
        $this->frequencyFilter = 'all';
        $this->sortBy = 'due_asc';
    }

    public function with(TagService $tagService)
    {
        $today = Carbon::today();

        $subscriptions = PersonalSubscription::with('user:id,name')->get()->map(function ($s) use ($today) {
            $nextDate = Carbon::parse($s->next_renewal_date)->startOfDay();
            $monthlyEq = match ($s->billing_cycle) {
                'daily' => (float) $s->amount * 30,
                'weekly' => (float) $s->amount * 52 / 12,
                'yearly' => (float) $s->amount / 12,
                default => (float) $s->amount,
            };

            return (object) [
                'uid' => 'sub-' . $s->id,
                'source' => 'subscription',
                'id' => $s->id,
                'name' => $s->name,
                'kind' => 'subscription',
                'amount' => (float) $s->amount,
                'frequency' => $s->billing_cycle,
                'next_date' => $nextDate,
                'days_left' => $today->diffInDays($nextDate, false),
                'monthly_equivalent' => $monthlyEq,
                'is_active' => (bool) $s->is_active,
                'creator_name' => $s->creator_name,
            ];
        });

        $bills = RecurringBill::with('user:id,name')->get()->map(function ($b) use ($today) {
            $nextDate = Carbon::parse($b->next_due_date)->startOfDay();
            $monthlyEq = match ($b->frequency) {
                'daily' => (float) $b->amount * 30,
                'weekly' => (float) $b->amount * 52 / 12,
                'yearly' => (float) $b->amount / 12,
                default => (float) $b->amount,
            };

            return (object) [
                'uid' => 'bill-' . $b->id,
                'source' => 'bill',
                'id' => $b->id,
                'name' => $b->name,
                'kind' => $b->type === 'income' ? 'income' : 'bill',
                'amount' => (float) $b->amount,
                'frequency' => $b->frequency,
                'next_date' => $nextDate,
                'days_left' => $today->diffInDays($nextDate, false),
                'monthly_equivalent' => $monthlyEq,
                'is_active' => (bool) $b->is_active,
                'creator_name' => $b->creator_name,
            ];
        });

        $allItems = $subscriptions->concat($bills);

        $totalActive = 0;
        $monthlySubscriptions = 0.0;
        $monthlyBills = 0.0;
        $monthlyIncome = 0.0;
        $nextUpcoming = null;
        $closestDiffDays = null;

        $counts = [
            'all' => $allItems->count(),
            'subscription' => 0,
            'bill' => 0,
            'income' => 0,
            'due_soon' => 0,
            'paused' => 0,
        ];

        foreach ($allItems as $item) {
            $counts[$item->kind]++;

            if ($item->is_active) {
                $totalActive++;

                if ($item->kind === 'subscription') {
                    $monthlySubscriptions += $item->monthly_equivalent;
                } elseif ($item->kind === 'bill') {
                    $monthlyBills += $item->monthly_equivalent;
                } else {
                    $monthlyIncome += $item->monthly_equivalent;
                }

                if ($item->days_left <= 7) {
                    $counts['due_soon']++;
                }

                if ($item->days_left >= 0) {
                    if ($nextUpcoming === null || $item->days_left < $closestDiffDays) {
                        $nextUpcoming = $item;
                        $closestDiffDays = $item->days_left;
                    }
                }
            } else {
                $counts['paused']++;
            }
        }

        $searchTerm = mb_strtolower(trim((string) $this->search));
        $filtered = $allItems->filter(function ($item) use ($searchTerm) {
            if ($searchTerm !== '') {
                $matchesName = str_contains(mb_strtolower((string) $item->name), $searchTerm);
                $matchesCreator = str_contains(mb_strtolower((string) $item->creator_name), $searchTerm);
                if (!$matchesName && !$matchesCreator) {
                    return false;
                }
            }

            if (in_array($this->filterTab, ['subscription', 'bill', 'income']) && $item->kind !== $this->filterTab) {
                return false;
            }
            if ($this->filterTab === 'due_soon' && (!$item->is_active || $item->days_left > 7)) {
                return false;
            }
            if ($this->filterTab === 'paused' && $item->is_active) {
                return false;
            }

            if ($this->frequencyFilter !== 'all' && $item->frequency !== $this->frequencyFilter) {
                return false;
            }

            return true;
        });

        $filtered = match ($this->sortBy) {
            'monthly_desc' => $filtered->sortByDesc('monthly_equivalent'),
            'amount_desc' => $filtered->sortByDesc('amount'),
            'name_asc' => $filtered->sortBy(fn ($i) => mb_strtolower((string) $i->name)),
            default => $filtered->sortBy(fn ($i) => ($i->is_active ? 0 : 1000000) + $i->days_left),
        };

        $deletingItem = ($this->deletingSource && $this->deletingId)
            ? $allItems->first(fn ($i) => $i->source === $this->deletingSource && $i->id === (int) $this->deletingId)
            : null;

        $monthlyOutflow = $monthlySubscriptions + $monthlyBills;
        $netMonthly = $monthlyIncome - $monthlyOutflow;

        $accounts = $this->showLogModal ? Account::orderBy('name')->get() : collect();
        $tags = $this->showLogModal ? $tagService->getTags(Auth::id()) : collect();
        $rolledPreviewDate = ($this->showLogModal && $this->logCurrentNextDate)
            ? Carbon::parse($this->computeNextCycleDate($this->logCurrentNextDate, $this->logFrequency))->format('M d, Y')
            : null;

        return [
            'items' => $filtered->values(),
            'totalItemsCount' => $allItems->count(),
            'totalActive' => $totalActive,
            'counts' => $counts,
            'monthlySubscriptions' => $monthlySubscriptions,
            'monthlyBills' => $monthlyBills,
            'monthlyOutflow' => $monthlyOutflow,
            'monthlyIncome' => $monthlyIncome,
            'netMonthly' => $netMonthly,
            'nextUpcoming' => $nextUpcoming,
            'deletingItem' => $deletingItem,
            'accounts' => $accounts,
            'tags' => $tags,
            'rolledPreviewDate' => $rolledPreviewDate,
        ];
    }
};
?>

<div class="p-6 w-full mx-auto space-y-6 bg-slate-50 min-h-screen">
    <!-- Header Summary Section -->
    <header class="flex flex-col sm:flex-row justify-between items-start sm:items-center bg-white p-6 lg:p-7 rounded-3xl shadow-sm border border-slate-100 gap-4">
        <div>
            <div class="flex flex-wrap items-center gap-3">
                <h1 class="text-3xl font-bold text-slate-900 tracking-tight">Recurring</h1>
                <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-bold bg-indigo-50 text-indigo-600 border border-indigo-100">
                    {{ $totalActive }} Active
                </span>
            </div>
            <p class="text-slate-500 mt-1">Manage subscriptions, recurring bills, and scheduled income in one place</p>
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
    @if(session()->has('recurring-message'))
        <div class="p-4 bg-emerald-50 text-emerald-700 rounded-2xl text-sm font-semibold border border-emerald-100 flex items-center gap-2.5 shadow-sm">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5 text-emerald-500 shrink-0" viewBox="0 0 20 20" fill="currentColor">
                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd" />
            </svg>
            <span>{{ session('recurring-message') }}</span>
        </div>
    @endif

    <!-- Metrics Summary Widgets -->
    <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
        <div class="bg-white p-6 rounded-2xl shadow-sm border border-slate-100 border-l-4 border-l-rose-500">
            <div class="flex items-center justify-between gap-2">
                <p class="text-xs font-bold text-slate-500 uppercase tracking-wider">Est. Monthly Outflow</p>
                <span class="text-xs font-semibold text-slate-400">
                    {{ $counts['subscription'] + $counts['bill'] }} {{ Str::plural('item', $counts['subscription'] + $counts['bill']) }}
                </span>
            </div>
            <p class="text-2xl font-bold text-rose-600 mt-2 tabular-nums"
                x-text="showBalances ? '₹{{ number_format($monthlyOutflow, 2) }}' : '₹ ••••'"></p>
            <p class="text-xs font-medium text-slate-400 mt-1.5 tabular-nums"
                x-text="showBalances ? 'Subs ₹{{ number_format($monthlySubscriptions, 0) }} · Bills ₹{{ number_format($monthlyBills, 0) }}' : 'Subs ₹ •••• · Bills ₹ ••••'"></p>
        </div>

        <div class="bg-white p-6 rounded-2xl shadow-sm border border-slate-100 border-l-4 border-l-emerald-500">
            <div class="flex items-center justify-between gap-2">
                <p class="text-xs font-bold text-slate-500 uppercase tracking-wider">Est. Monthly Income</p>
                <span class="text-xs font-semibold text-slate-400">
                    {{ $counts['income'] }} {{ Str::plural('credit', $counts['income']) }}
                </span>
            </div>
            <p class="text-2xl font-bold text-emerald-600 mt-2 tabular-nums"
                x-text="showBalances ? '₹{{ number_format($monthlyIncome, 2) }}' : '₹ ••••'"></p>
            <p class="text-xs font-semibold mt-1.5 tabular-nums {{ $netMonthly >= 0 ? 'text-emerald-600' : 'text-rose-500' }}"
                x-text="showBalances ? 'Net: {{ $netMonthly >= 0 ? '+' : '-' }}₹{{ number_format(abs($netMonthly), 2) }}/mo' : 'Net: ₹ ••••'"></p>
        </div>

        <div class="bg-white p-6 rounded-2xl shadow-sm border border-slate-100 border-l-4 border-l-indigo-500">
            <div class="flex items-center justify-between gap-2">
                <p class="text-xs font-bold text-slate-500 uppercase tracking-wider">Next Upcoming</p>
                @if($counts['due_soon'] > 0)
                    <span class="text-xs font-bold text-amber-600">{{ $counts['due_soon'] }} due soon</span>
                @endif
            </div>
            @if($nextUpcoming)
                <div class="mt-2 flex items-center justify-between gap-3">
                    <div class="min-w-0">
                        <p class="text-base font-bold text-slate-900 truncate">{{ $nextUpcoming->name }}</p>
                        <p class="text-xs font-semibold text-slate-500 mt-0.5">
                            @if($nextUpcoming->days_left == 0)
                                Due today!
                            @elseif($nextUpcoming->days_left == 1)
                                Due tomorrow
                            @else
                                In {{ $nextUpcoming->days_left }} days ({{ $nextUpcoming->next_date->format('M d, Y') }})
                            @endif
                        </p>
                    </div>
                    <span class="px-2.5 py-1 rounded-xl bg-slate-100 text-slate-700 text-xs font-black tabular-nums shrink-0"
                        x-text="showBalances ? '₹{{ number_format($nextUpcoming->amount, 2) }}' : '₹ ••••'"></span>
                </div>
            @else
                <p class="text-sm font-semibold text-slate-400 mt-2.5">No upcoming items scheduled</p>
            @endif
        </div>
    </div>

    <!-- Full-Width Unified Ledger Table Card -->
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
                    placeholder="Search subscriptions, bills, or credits..."
                    class="w-full pl-11 pr-4 py-2.5 bg-white border border-slate-200 rounded-2xl text-sm font-medium text-slate-800 focus:ring-4 focus:ring-indigo-50 focus:border-indigo-500 transition-all">
            </div>

            <!-- Filter Pills, Frequency & Sort -->
            <div class="flex flex-wrap items-center gap-2.5">
                <div class="flex items-center gap-1.5 overflow-x-auto pb-0.5 sm:pb-0">
                    @php
                        $filterOptions = [
                            'all' => ['label' => 'All', 'count' => $counts['all'], 'active' => 'bg-slate-900 text-white border-slate-900'],
                            'subscription' => ['label' => 'Subscriptions', 'count' => $counts['subscription'], 'active' => 'bg-purple-600 text-white border-purple-600'],
                            'bill' => ['label' => 'Bills', 'count' => $counts['bill'], 'active' => 'bg-rose-600 text-white border-rose-600'],
                            'income' => ['label' => 'Income', 'count' => $counts['income'], 'active' => 'bg-emerald-600 text-white border-emerald-600'],
                            'due_soon' => ['label' => 'Due Soon', 'count' => $counts['due_soon'], 'active' => 'bg-amber-500 text-white border-amber-500'],
                            'paused' => ['label' => 'Paused', 'count' => $counts['paused'], 'active' => 'bg-slate-600 text-white border-slate-600'],
                        ];
                    @endphp
                    @foreach($filterOptions as $key => $opt)
                        <button type="button" wire:click="$set('filterTab', '{{ $key }}')"
                            class="px-3 py-2 rounded-xl text-xs font-bold border transition-all whitespace-nowrap flex items-center gap-1.5 {{ $filterTab === $key ? $opt['active'] . ' shadow-sm' : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50 hover:text-slate-900' }}">
                            <span>{{ $opt['label'] }}</span>
                            <span class="px-1.5 py-0.5 rounded-md text-[10px] font-black {{ $filterTab === $key ? 'bg-white/20 text-white' : 'bg-slate-100 text-slate-500' }}">
                                {{ $opt['count'] }}
                            </span>
                        </button>
                    @endforeach
                </div>

                <select wire:model.live="frequencyFilter"
                    class="bg-white border border-slate-200 rounded-xl px-3 py-2 text-xs font-bold text-slate-700 focus:ring-4 focus:ring-indigo-50 focus:border-indigo-500 transition-all outline-none cursor-pointer">
                    <option value="all">All Cycles</option>
                    <option value="daily">Daily</option>
                    <option value="weekly">Weekly</option>
                    <option value="monthly">Monthly</option>
                    <option value="yearly">Yearly</option>
                </select>

                <select wire:model.live="sortBy"
                    class="bg-white border border-slate-200 rounded-xl px-3 py-2 text-xs font-bold text-slate-700 focus:ring-4 focus:ring-indigo-50 focus:border-indigo-500 transition-all outline-none cursor-pointer">
                    <option value="due_asc">Sort: Next Due</option>
                    <option value="monthly_desc">Sort: Highest Monthly</option>
                    <option value="amount_desc">Sort: Highest Amount</option>
                    <option value="name_asc">Sort: Name A–Z</option>
                </select>

                @if($search !== '' || $filterTab !== 'all' || $frequencyFilter !== 'all' || $sortBy !== 'due_asc')
                    <button type="button" wire:click="resetFilters"
                        class="px-3 py-2 bg-slate-100 text-slate-600 rounded-xl font-bold hover:bg-slate-200 transition-all text-xs uppercase tracking-wider">
                        Reset
                    </button>
                @endif
            </div>
        </div>

        <!-- Table Content -->
        @if($items->isNotEmpty())
            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse min-w-[860px]">
                    <thead>
                        <tr class="bg-slate-50/70 border-b border-slate-100">
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Item</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Type</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Cycle</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest text-right">Amount</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest text-right">Monthly Equiv.</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Next Date</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest">Status</th>
                            <th class="px-6 py-4 text-[10px] font-black text-slate-400 uppercase tracking-widest text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($items as $item)
                            @php
                                $isIncome = $item->kind === 'income';
                                $isSub = $item->kind === 'subscription';
                                $dotColor = !$item->is_active
                                    ? 'bg-slate-300'
                                    : ($isIncome ? 'bg-emerald-500' : ($isSub ? 'bg-purple-500' : 'bg-rose-500'));
                                $kindPill = $isIncome
                                    ? 'bg-emerald-50 text-emerald-700 border-emerald-200/70'
                                    : ($isSub ? 'bg-purple-50 text-purple-700 border-purple-200/70' : 'bg-rose-50 text-rose-600 border-rose-200/70');
                                $kindLabel = $isIncome ? 'Income' : ($isSub ? 'Subscription' : 'Bill');
                            @endphp
                            <tr wire:key="recurring-row-{{ $item->uid }}" class="group hover:bg-slate-50/80 transition-colors {{ !$item->is_active ? 'opacity-70' : '' }}">
                                <!-- Item -->
                                <td class="px-6 py-4">
                                    <div class="flex items-center gap-3">
                                        <span class="h-3.5 w-3.5 rounded-full shrink-0 ring-4 ring-slate-100 {{ $dotColor }}"></span>
                                        <div class="min-w-0">
                                            <div class="text-sm font-bold text-slate-900 truncate">{{ $item->name }}</div>
                                            @if($item->creator_name)
                                                <div class="text-xs text-slate-400 mt-0.5">By {{ $item->creator_name }}</div>
                                            @endif
                                        </div>
                                    </div>
                                </td>

                                <!-- Kind -->
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <span class="inline-flex items-center px-2.5 py-1 rounded-xl border text-xs font-bold {{ $kindPill }}">
                                        {{ $kindLabel }}
                                    </span>
                                </td>

                                <!-- Cycle -->
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <span class="inline-flex items-center px-2.5 py-1 rounded-xl border bg-slate-50 text-slate-600 border-slate-200/70 text-[11px] font-bold capitalize">
                                        {{ $item->frequency }}
                                    </span>
                                </td>

                                <!-- Amount -->
                                <td class="px-6 py-4 text-right whitespace-nowrap">
                                    <span class="text-sm font-black tabular-nums {{ $isIncome ? 'text-emerald-600' : 'text-rose-600' }}"
                                        x-text="showBalances ? '{{ $isIncome ? '+' : '-' }}₹{{ number_format($item->amount, 2) }}' : '₹ ••••'"></span>
                                </td>

                                <!-- Monthly Equivalent -->
                                <td class="px-6 py-4 text-right whitespace-nowrap">
                                    <span class="text-sm font-semibold text-slate-500 tabular-nums"
                                        x-text="showBalances ? '₹{{ number_format($item->monthly_equivalent, 2) }}/mo' : '₹ ••••'"></span>
                                </td>

                                <!-- Next Date & Countdown -->
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <div class="text-sm font-bold text-slate-800">{{ $item->next_date->format('M d, Y') }}</div>
                                    <div class="text-xs font-semibold mt-0.5">
                                        @if(!$item->is_active)
                                            <span class="text-slate-400">Paused</span>
                                        @elseif($item->days_left < 0)
                                            <span class="text-rose-600">Overdue ({{ abs($item->days_left) }}d)</span>
                                        @elseif($item->days_left == 0)
                                            <span class="text-rose-600">{{ $isSub ? 'Renews today!' : 'Due today!' }}</span>
                                        @elseif($item->days_left == 1)
                                            <span class="text-amber-600">Tomorrow</span>
                                        @elseif($item->days_left <= 7)
                                            <span class="text-amber-600">In {{ $item->days_left }} days</span>
                                        @else
                                            <span class="text-slate-400">In {{ $item->days_left }} days</span>
                                        @endif
                                    </div>
                                </td>

                                <!-- Active Toggle Pill -->
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <button type="button" wire:click="toggleActive('{{ $item->source }}', {{ $item->id }})"
                                        title="{{ $item->is_active ? 'Click to pause reminders' : 'Click to resume reminders' }}"
                                        class="inline-flex items-center gap-1.5 px-3 py-1 rounded-xl border text-xs font-bold transition-all cursor-pointer {{ $item->is_active ? 'bg-emerald-50 text-emerald-700 border-emerald-200/70 hover:bg-emerald-100' : 'bg-slate-100 text-slate-500 border-slate-200 hover:bg-slate-200' }}">
                                        <span class="h-1.5 w-1.5 rounded-full {{ $item->is_active ? 'bg-emerald-500' : 'bg-slate-400' }}"></span>
                                        {{ $item->is_active ? 'Active' : 'Paused' }}
                                    </button>
                                </td>

                                <!-- Actions -->
                                <td class="px-6 py-4 text-right whitespace-nowrap">
                                    <div class="inline-flex items-center justify-end gap-1">
                                        <button type="button" wire:click="openLogModal('{{ $item->source }}', {{ $item->id }})"
                                            class="inline-flex items-center gap-1 px-2.5 py-1.5 text-xs font-bold text-emerald-700 bg-emerald-50 hover:bg-emerald-600 hover:text-white border border-emerald-200/70 rounded-xl transition-all"
                                            title="Log transaction and roll next date forward">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7" />
                                            </svg>
                                            Log
                                        </button>
                                        <button type="button" wire:click="editItem('{{ $item->source }}', {{ $item->id }})"
                                            class="p-2 text-slate-400 hover:text-indigo-600 hover:bg-indigo-50 rounded-xl transition-all"
                                            title="Edit recurring item">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                                            </svg>
                                        </button>
                                        <button type="button" wire:click="confirmDelete('{{ $item->source }}', {{ $item->id }})"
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
                <span>Showing {{ $items->count() }} of {{ $totalItemsCount }} recurring {{ Str::plural('item', $totalItemsCount) }}</span>
                <span class="tabular-nums {{ $netMonthly >= 0 ? 'text-emerald-600' : 'text-rose-600' }}"
                    x-text="showBalances ? 'Est. net monthly cashflow: {{ $netMonthly >= 0 ? '+' : '-' }}₹{{ number_format(abs($netMonthly), 2) }}' : 'Est. net monthly cashflow: ₹ ••••'"></span>
            </div>
        @elseif($totalItemsCount > 0)
            <!-- Filtered Empty State -->
            <div class="p-12 text-center flex flex-col items-center justify-center">
                <div class="h-14 w-14 rounded-2xl bg-slate-100 text-slate-400 flex items-center justify-center mb-4">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                    </svg>
                </div>
                <h4 class="text-lg font-bold text-slate-800">No matching recurring items found</h4>
                <p class="text-sm text-slate-500 mt-1 max-w-sm">Try adjusting your search or resetting your active filters.</p>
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
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.6" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                    </svg>
                </div>
                <h4 class="text-lg font-bold text-slate-800">No recurring items tracked yet</h4>
                <p class="text-sm text-slate-500 mt-1 max-w-sm">Add your subscriptions, utility bills, rent, EMIs, or monthly salary to stay ahead of due dates and log payments in one click.</p>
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
    @if($showItemModal)
        <div class="fixed inset-0 z-[100] flex items-center justify-center p-4 bg-slate-900/60 backdrop-blur-sm"
            role="dialog" aria-modal="true" wire:click.self="closeItemModal" @keydown.escape.window="$wire.closeItemModal()">
            <div class="bg-white rounded-3xl shadow-2xl border border-slate-100 max-w-md w-full overflow-hidden">
                <div class="p-6 text-white flex items-start justify-between gap-4"
                    style="background: linear-gradient(to bottom right, #4f46e5, #6366f1);">
                    <div>
                        <h3 class="text-lg font-bold">{{ $editingId ? 'Edit Recurring Item' : 'Add Recurring Item' }}</h3>
                        <p class="text-xs text-indigo-100 mt-1">Track a subscription, bill, or recurring income credit</p>
                    </div>
                    <button type="button" wire:click="closeItemModal"
                        class="p-1.5 rounded-xl text-indigo-100 hover:text-white hover:bg-white/15 transition-all">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <form wire:submit="saveItem" class="p-6 space-y-4">
                    <div class="space-y-1.5">
                        <label class="text-xs font-bold text-slate-500 uppercase ml-1">Item Name</label>
                        <input type="text" wire:model="formName"
                            class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-800"
                            placeholder="e.g. Netflix, Home Rent, Monthly Salary">
                        @error('formName') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                    </div>

                    <div class="space-y-1.5">
                        <label class="text-xs font-bold text-slate-500 uppercase ml-1">Type</label>
                        <select wire:model="formKind"
                            class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-800">
                            <option value="subscription">Subscription (Auto-Debit / Membership)</option>
                            <option value="bill">Recurring Bill (Expense / EMI / Rent)</option>
                            <option value="income">Recurring Income (Salary / Credit)</option>
                        </select>
                        @error('formKind') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div class="space-y-1.5">
                            <label class="text-xs font-bold text-slate-500 uppercase ml-1">Amount (₹)</label>
                            <input type="number" step="0.01" min="0.01" wire:model="formAmount"
                                class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-900 tabular-nums"
                                placeholder="e.g. 649">
                            @error('formAmount') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                        </div>

                        <div class="space-y-1.5">
                            <label class="text-xs font-bold text-slate-500 uppercase ml-1">Billing Cycle</label>
                            <select wire:model="formFrequency"
                                class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-800">
                                <option value="daily">Daily</option>
                                <option value="weekly">Weekly</option>
                                <option value="monthly">Monthly</option>
                                <option value="yearly">Yearly</option>
                            </select>
                            @error('formFrequency') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        <label class="text-xs font-bold text-slate-500 uppercase ml-1">Next Due / Renewal Date</label>
                        <input type="date" wire:model="formNextDate"
                            class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition-all font-semibold text-slate-800">
                        @error('formNextDate') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                    </div>

                    <div class="flex items-center gap-2.5 pt-1">
                        <input type="checkbox" wire:model="formIsActive" id="recurringFormActive"
                            class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500 h-4 w-4">
                        <label for="recurringFormActive" class="text-sm font-bold text-slate-600 select-none cursor-pointer">Active (Send reminders)</label>
                    </div>

                    <div class="flex gap-2.5 pt-3">
                        <button type="button" wire:click="closeItemModal"
                            class="px-5 py-3 bg-slate-100 border border-slate-200 text-slate-600 rounded-xl font-bold hover:bg-slate-200 transition-all">
                            Cancel
                        </button>
                        <button type="submit" wire:loading.attr="disabled"
                            class="flex-1 py-3 bg-indigo-600 text-white rounded-xl font-bold hover:bg-indigo-700 transition-all shadow-lg shadow-indigo-100 disabled:opacity-60">
                            <span wire:loading.remove wire:target="saveItem">{{ $editingId ? 'Update Item' : 'Save Recurring Item' }}</span>
                            <span wire:loading wire:target="saveItem">Saving...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- Log Transaction & Roll Date Modal -->
    @if($showLogModal)
        <div class="fixed inset-0 z-[100] flex items-center justify-center p-4 bg-slate-900/60 backdrop-blur-sm"
            role="dialog" aria-modal="true" wire:click.self="closeLogModal" @keydown.escape.window="$wire.closeLogModal()">
            <div class="bg-white rounded-3xl shadow-2xl border border-slate-100 max-w-md w-full overflow-hidden">
                <div class="p-6 text-white flex items-start justify-between gap-4"
                    style="background: linear-gradient(to bottom right, #059669, #10b981);">
                    <div>
                        <h3 class="text-lg font-bold">Log {{ $logKind === 'income' ? 'Credit' : 'Payment' }}</h3>
                        <p class="text-xs text-emerald-100 mt-1">Record <span class="font-bold text-white">{{ $logName }}</span> directly in your ledger</p>
                    </div>
                    <button type="button" wire:click="closeLogModal"
                        class="p-1.5 rounded-xl text-emerald-100 hover:text-white hover:bg-white/15 transition-all">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <form wire:submit="logTransaction" class="p-6 space-y-4">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div class="space-y-1.5">
                            <label class="text-xs font-bold text-slate-500 uppercase ml-1">Amount (₹)</label>
                            <input type="number" step="0.01" min="0.01" wire:model="logAmount"
                                class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500 transition-all font-bold text-slate-900 tabular-nums">
                            @error('logAmount') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                        </div>

                        <div class="space-y-1.5">
                            <label class="text-xs font-bold text-slate-500 uppercase ml-1">Transaction Date</label>
                            <input type="date" wire:model="logDate"
                                class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500 transition-all font-semibold text-slate-800">
                            @error('logDate') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        <label class="text-xs font-bold text-slate-500 uppercase ml-1">Account</label>
                        <select wire:model="logAccountId"
                            class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500 transition-all font-semibold text-slate-800">
                            <option value="">Select an account...</option>
                            @foreach($accounts as $acc)
                                <option value="{{ $acc->id }}">{{ $acc->name }}</option>
                            @endforeach
                        </select>
                        @error('logAccountId') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                    </div>

                    <div class="space-y-1.5">
                        <label class="text-xs font-bold text-slate-500 uppercase ml-1">Category (Optional)</label>
                        <select wire:model="logTag"
                            class="w-full px-4 py-2.5 rounded-xl border border-slate-200 focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500 transition-all font-medium text-slate-800">
                            <option value="">No category</option>
                            @foreach($tags as $t)
                                <option value="{{ $t->name }}">{{ $t->name }}</option>
                            @endforeach
                        </select>
                        @error('logTag') <span class="text-xs text-rose-500 font-semibold pl-1 block">{{ $message }}</span> @enderror
                    </div>

                    <div class="p-3.5 rounded-2xl bg-slate-50 border border-slate-200/70">
                        <label class="flex items-start gap-2.5 cursor-pointer select-none">
                            <input type="checkbox" wire:model="logRollDate"
                                class="mt-0.5 rounded border-slate-300 text-emerald-600 focus:ring-emerald-500 h-4 w-4">
                            <div class="text-xs">
                                <div class="font-bold text-slate-700">Roll next date forward ({{ ucfirst($logFrequency) }})</div>
                                @if($rolledPreviewDate)
                                    <div class="text-slate-500 mt-0.5">
                                        Updates next date to <span class="font-bold text-emerald-700">{{ $rolledPreviewDate }}</span>
                                    </div>
                                @endif
                            </div>
                        </label>
                    </div>

                    <div class="flex gap-2.5 pt-2">
                        <button type="button" wire:click="closeLogModal"
                            class="px-5 py-3 bg-slate-100 border border-slate-200 text-slate-600 rounded-xl font-bold hover:bg-slate-200 transition-all">
                            Cancel
                        </button>
                        <button type="submit" wire:loading.attr="disabled"
                            class="flex-1 py-3 bg-emerald-600 text-white rounded-xl font-bold hover:bg-emerald-700 transition-all shadow-lg shadow-emerald-100 disabled:opacity-60">
                            <span wire:loading.remove wire:target="logTransaction">Log {{ $logKind === 'income' ? 'Income' : 'Payment' }}</span>
                            <span wire:loading wire:target="logTransaction">Logging...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- Delete Confirmation Modal -->
    @if($deletingId)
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
                        @if($deletingItem)
                            Remove <span class="font-bold text-slate-800">{{ $deletingItem->name }}</span>? Past logged transactions will not be affected.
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
                    <button type="button" wire:click="deleteItem"
                        class="flex-1 py-3 bg-rose-600 text-white rounded-xl font-bold hover:bg-rose-700 transition-all shadow-md shadow-rose-100">
                        Delete
                    </button>
                </div>
            </div>
        </div>
    @endif
</div>
