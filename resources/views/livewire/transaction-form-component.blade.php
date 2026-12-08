<?php

use Livewire\Volt\Component;
use Livewire\WithFileUploads;
use App\Models\Account;
use App\Models\Tag;
use App\Models\Transaction;
use App\Services\TransactionService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\On;

new class extends Component {
    use WithFileUploads;

    public $entries = [];
    public $receipts = [];
    public $existingReceiptUrl = null;
    public $existingReceiptName = null;
    public $removeExistingReceipt = false;
    public $tagSearch = '';
    public $transactionId = null;
    public $isModal = false;
    public ?string $presetDate = null;
    public ?int $presetAccountId = null;

    public function mount($transaction = null, $isModal = false)
    {
        $this->isModal = filter_var($isModal, FILTER_VALIDATE_BOOLEAN);

        if (!$transaction) {
            $queryDate = request()->query('date');
            if ($queryDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $queryDate)) {
                $this->presetDate = (string) $queryDate;
            }
            $queryAccount = request()->query('account');
            if ($queryAccount && is_numeric($queryAccount)) {
                $accId = (int) $queryAccount;
                if (Account::accessibleBy(Auth::id())->where('id', $accId)->exists()) {
                    $this->presetAccountId = $accId;
                }
            }
        }

        if ($transaction) {
            if ($transaction->isReceivedTransferLeg()) {
                abort(403, 'Credited transfer entries are read-only. Please edit from the sender\'s debit transaction.');
            }
            // Check if user can manage this transaction
            if (!$transaction->canBeManagedBy(Auth::id())) {
                abort(403, 'You do not have permission to edit this transaction.');
            }

            $transaction->loadMissing('splits');

            $this->transactionId = $transaction->id;
            $media = $transaction->getFirstMedia('receipt');
            $this->existingReceiptUrl = $media ? route('transactions.receipt', $transaction->id) : null;
            $this->existingReceiptName = $media ? $media->file_name : null;
            $this->removeExistingReceipt = false;

            $isTransferEdit = $transaction->type === 'transfer' || $transaction->isLinkedTransferLeg();
            $hasExistingSplits = !$isTransferEdit && $transaction->splits->isNotEmpty();

            $entry = [
                'type' => $isTransferEdit ? 'transfer' : $transaction->type,
                'amount' => $transaction->amount,
                'date' => $transaction->date->format('Y-m-d'),
                'time' => $transaction->time ? \Carbon\Carbon::parse($transaction->time)->format('H:i') : '',
                'description' => $transaction->description ?? $transaction->transaction_details,
                'tag' => $transaction->tag,
                'account_id' => '',
                'from_account_id' => '',
                'to_account_id' => '',
                'is_split' => $hasExistingSplits,
                'splits' => $hasExistingSplits
                    ? $transaction->splits->map(fn ($s) => [
                        'tag' => (string) ($s->tag ?? ''),
                        'amount' => (string) $s->amount,
                        'note' => (string) ($s->note ?? ''),
                    ])->values()->all()
                    : [],
            ];

            if ($isTransferEdit) {
                $entry['from_account_id'] = $transaction->from_account_id;
                $entry['to_account_id'] = $transaction->to_account_id;
            } else {
                $entry['account_id'] = $transaction->account_id;
            }

            $this->entries[] = $entry;
        } else {
            $this->addEntry();
        }
    }

    #[On('edit-transaction')]
    public function loadTransaction($id)
    {
        if (is_array($id) && isset($id['id'])) {
            $id = $id['id'];
        }

        $transaction = Transaction::with('splits')->find($id);

        if ($transaction) {
            if ($transaction->isReceivedTransferLeg()) {
                $this->addError('general', 'Credited transfer entries are read-only. Please edit from the sender\'s debit transaction.');
                return;
            }
            if (!$transaction->canBeManagedBy(Auth::id())) {
                $this->addError('general', 'You do not have permission to edit this transaction.');
                return;
            }

            $this->transactionId = $transaction->id;
            $this->receipts = [];
            $media = $transaction->getFirstMedia('receipt');
            $this->existingReceiptUrl = $media ? route('transactions.receipt', $transaction->id) : null;
            $this->existingReceiptName = $media ? $media->file_name : null;
            $this->removeExistingReceipt = false;

            $isTransferEdit = $transaction->type === 'transfer' || $transaction->isLinkedTransferLeg();
            $hasExistingSplits = !$isTransferEdit && $transaction->splits->isNotEmpty();

            $entry = [
                'type' => $isTransferEdit ? 'transfer' : $transaction->type,
                'amount' => $transaction->amount,
                'date' => $transaction->date->format('Y-m-d'),
                'time' => $transaction->time ? \Carbon\Carbon::parse($transaction->time)->format('H:i') : '',
                'description' => $transaction->description ?? $transaction->transaction_details,
                'tag' => $transaction->tag,
                'account_id' => '',
                'from_account_id' => '',
                'to_account_id' => '',
                'is_split' => $hasExistingSplits,
                'splits' => $hasExistingSplits
                    ? $transaction->splits->map(fn ($s) => [
                        'tag' => (string) ($s->tag ?? ''),
                        'amount' => (string) $s->amount,
                        'note' => (string) ($s->note ?? ''),
                    ])->values()->all()
                    : [],
            ];

            if ($isTransferEdit) {
                $entry['from_account_id'] = $transaction->from_account_id;
                $entry['to_account_id'] = $transaction->to_account_id;
            } else {
                $entry['account_id'] = $transaction->account_id;
            }

            $this->entries = [$entry];
            $this->resetErrorBag();
        }
    }

    #[On('new-transaction')]
    public function resetForm($date = null, $accountId = null)
    {
        if (is_array($date)) {
            $accountId = $date['accountId'] ?? $date['account_id'] ?? $accountId;
            $date = $date['date'] ?? null;
        }

        $this->transactionId = null;
        $this->presetDate = ($date && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date)) ? (string) $date : null;
        $this->presetAccountId = null;

        if ($accountId && is_numeric($accountId)) {
            $accId = (int) $accountId;
            if (Account::accessibleBy(Auth::id())->where('id', $accId)->exists()) {
                $this->presetAccountId = $accId;
            }
        }

        $this->entries = [];
        $this->receipts = [];
        $this->existingReceiptUrl = null;
        $this->existingReceiptName = null;
        $this->removeExistingReceipt = false;
        $this->addEntry();
        $this->resetErrorBag();
    }

    public function clearReceipt($index)
    {
        unset($this->receipts[$index]);
    }

    public function markExistingReceiptForRemoval()
    {
        $this->removeExistingReceipt = true;
    }

    public function addEntry()
    {
        if (!empty($this->entries)) {
            $lastEntry = end($this->entries);
            if (empty($lastEntry['type'])) {
                return;
            }
        }

        $now = now();
        $defaultAccountId = $this->presetAccountId
            ?? Account::accessibleBy(Auth::id())->first()?->id
            ?? '';

        $this->entries[] = [
            'type' => '',
            'amount' => '',
            'account_id' => $defaultAccountId,
            'from_account_id' => $this->presetAccountId ?? '',
            'to_account_id' => '',
            'description' => '',
            'tag' => '',
            'date' => $this->presetDate ?: $now->format('Y-m-d'),
            'time' => $now->format('H:i'),
            'is_split' => false,
            'splits' => [],
        ];
    }

    public function enableSplit(int $index): void
    {
        if (!isset($this->entries[$index]) || ($this->entries[$index]['type'] ?? '') === 'transfer') {
            return;
        }

        $this->entries[$index]['is_split'] = true;

        if (empty($this->entries[$index]['splits'])) {
            $existingTag = (string) ($this->entries[$index]['tag'] ?? '');
            $this->entries[$index]['splits'] = [
                ['tag' => $existingTag, 'amount' => '', 'note' => ''],
                ['tag' => '', 'amount' => '', 'note' => ''],
            ];
        }
    }

    public function disableSplit(int $index): void
    {
        if (!isset($this->entries[$index])) {
            return;
        }

        $firstTag = $this->entries[$index]['splits'][0]['tag'] ?? '';
        if ($firstTag !== '' && empty($this->entries[$index]['tag'])) {
            $this->entries[$index]['tag'] = $firstTag;
        }

        $this->entries[$index]['is_split'] = false;
        $this->entries[$index]['splits'] = [];
    }

    public function addSplitRow(int $index): void
    {
        if (!isset($this->entries[$index])) {
            return;
        }

        $total = (float) ($this->entries[$index]['amount'] ?: 0);
        $allocated = collect($this->entries[$index]['splits'] ?? [])->sum(fn ($s) => (float) ($s['amount'] ?: 0));
        $remaining = round($total - $allocated, 2);

        $this->entries[$index]['splits'][] = [
            'tag' => '',
            'amount' => $remaining > 0 ? number_format($remaining, 2, '.', '') : '',
            'note' => '',
        ];
    }

    public function removeSplitRow(int $index, int $splitIndex): void
    {
        if (!isset($this->entries[$index]['splits'][$splitIndex])) {
            return;
        }

        if (count($this->entries[$index]['splits']) <= 2) {
            return;
        }

        unset($this->entries[$index]['splits'][$splitIndex]);
        $this->entries[$index]['splits'] = array_values($this->entries[$index]['splits']);
    }

    public function fillRemainingSplit(int $index, int $splitIndex): void
    {
        if (!isset($this->entries[$index]['splits'][$splitIndex])) {
            return;
        }

        $total = (float) ($this->entries[$index]['amount'] ?: 0);
        $otherSum = 0.0;
        foreach ($this->entries[$index]['splits'] as $i => $s) {
            if ($i !== $splitIndex) {
                $otherSum += (float) ($s['amount'] ?: 0);
            }
        }

        $remaining = round($total - $otherSum, 2);
        if ($remaining > 0) {
            $this->entries[$index]['splits'][$splitIndex]['amount'] = number_format($remaining, 2, '.', '');
        }
    }

    public function selectSplitTag(string $tagName, int $index, int $splitIndex): void
    {
        if (isset($this->entries[$index]['splits'][$splitIndex])) {
            $this->entries[$index]['splits'][$splitIndex]['tag'] = $tagName;
        }
    }

    public function removeEntry($index)
    {
        if (count($this->entries) > 1) {
            unset($this->entries[$index]);
            $this->entries = array_values($this->entries); // Re-index array
            if (isset($this->receipts[$index])) {
                unset($this->receipts[$index]);
            }
            $this->receipts = array_values($this->receipts);
        }
    }

    public function selectTag($tagName, $index)
    {
        $this->entries[$index]['tag'] = $tagName;
        $this->tagSearch = '';

        if ($tagName !== '' && str_contains(mb_strtolower(trim((string) $tagName)), 'transfer')) {
            $this->entries[$index]['type'] = 'transfer';
            if (empty($this->entries[$index]['from_account_id']) && !empty($this->entries[$index]['account_id'])) {
                $this->entries[$index]['from_account_id'] = $this->entries[$index]['account_id'];
            }
        }
    }

    public function save(TransactionService $service)
    {
        $rules = [
            'entries.*.type' => 'required|in:credit,debit,transfer',
            'entries.*.amount' => 'required|numeric|min:0.01',
            'entries.*.date' => 'required|date',
            'entries.*.time' => 'nullable',
            'entries.*.description' => 'nullable|string|max:255',
            'entries.*.tag' => 'nullable|string|max:50',
            'entries.*.account_id' => 'nullable|exists:accounts,id',
            'entries.*.from_account_id' => 'nullable|exists:accounts,id',
            'entries.*.to_account_id' => 'nullable|exists:accounts,id|different:entries.*.from_account_id',
            'receipts.*' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|max:10240',
        ];

        $this->validate($rules, [
            'entries.*.type.required' => 'Please choose how you want to log this transaction (Expense, Income, or Transfer).',
            'entries.*.type.in' => 'Please select Expense, Income, or Transfer.',
        ]);

        // Custom validation logic per entry
        foreach ($this->entries as $index => $entry) {
            if ($entry['type'] === 'transfer') {
                if (empty($entry['from_account_id'])) {
                    $this->addError("entries.{$index}.from_account_id", 'The source account is required.');
                    return;
                }
                if (empty($entry['to_account_id'])) {
                    $this->addError("entries.{$index}.to_account_id", 'The destination account is required.');
                    return;
                }
                $fromAccount = Account::with('holders')->find($entry['from_account_id']);
                $toAccount = Account::with('holders')->find($entry['to_account_id']);
                if (!$fromAccount->isOwnedBy(Auth::id()) && !$toAccount->isOwnedBy(Auth::id())) {
                    $this->addError("entries.{$index}.from_account_id", 'You must own at least one of the accounts in a transfer.');
                    return;
                }
            } else {
                if (empty($entry['account_id'])) {
                    $this->addError("entries.{$index}.account_id", 'The account is required.');
                    return;
                }
                $account = Account::with('holders')->find($entry['account_id']);
                if (!$account->isOwnedBy(Auth::id())) {
                    $this->addError("entries.{$index}.account_id", 'You can only add transactions to your own or joint accounts.');
                    return;
                }

                if (!empty($entry['is_split'])) {
                    $splits = is_array($entry['splits'] ?? null) ? $entry['splits'] : [];
                    if (count($splits) < 2) {
                        $this->addError("entries.{$index}.splits", 'Please add at least 2 split lines or switch back to a single category.');
                        return;
                    }

                    $splitSum = 0.0;
                    foreach ($splits as $sIdx => $split) {
                        $sTag = trim((string) ($split['tag'] ?? ''));
                        $sAmt = (float) ($split['amount'] ?? 0);
                        if ($sTag === '') {
                            $this->addError("entries.{$index}.splits.{$sIdx}.tag", 'Select a category for each split.');
                            return;
                        }
                        if ($sAmt <= 0) {
                            $this->addError("entries.{$index}.splits.{$sIdx}.amount", 'Enter an amount greater than 0.');
                            return;
                        }
                        $splitSum += $sAmt;
                    }

                    $txTotal = round((float) $entry['amount'], 2);
                    $splitSum = round($splitSum, 2);
                    if (abs($splitSum - $txTotal) > 0.01) {
                        $diff = round($txTotal - $splitSum, 2);
                        $diffText = $diff > 0
                            ? 'Remaining: ₹' . number_format($diff, 2)
                            : 'Over by: ₹' . number_format(abs($diff), 2);
                        $this->addError(
                            "entries.{$index}.splits",
                            'Split total (₹' . number_format($splitSum, 2) . ') must equal transaction amount (₹' . number_format($txTotal, 2) . '). ' . $diffText
                        );
                        return;
                    }
                }
            }
        }

        $entriesToSave = array_map(function ($entry) {
            $isSplit = !empty($entry['is_split']) && ($entry['type'] ?? '') !== 'transfer';
            $rawSplits = $isSplit && is_array($entry['splits'] ?? null) ? $entry['splits'] : [];
            unset($entry['is_split'], $entry['splits']);

            foreach ($entry as $key => $value) {
                if ($value === '') {
                    $entry[$key] = null;
                }
            }
            if ($entry['type'] !== 'transfer') {
                $entry['from_account_id'] = null;
                $entry['to_account_id'] = null;
                $entry['splits'] = $isSplit ? array_values($rawSplits) : [];
                if ($isSplit) {
                    $entry['tag'] = null;
                }
            } else {
                $entry['account_id'] = null;
                $entry['splits'] = [];
            }
            return $entry;
        }, $this->entries);

        if ($this->transactionId) {
            $transaction = Transaction::findOrFail($this->transactionId);
            $updatedTransaction = $service->updateTransaction($transaction, $entriesToSave[0]);

            if (!empty($this->receipts[0])) {
                $updatedTransaction->clearMediaCollection('receipt');
                $updatedTransaction->addMedia($this->receipts[0]->getRealPath())
                    ->usingFileName($this->receipts[0]->getClientOriginalName())
                    ->toMediaCollection('receipt');
            } elseif ($this->removeExistingReceipt) {
                $updatedTransaction->clearMediaCollection('receipt');
            }

            session()->flash('message', 'Transaction updated successfully.');
        } else {
            foreach ($entriesToSave as $index => $entry) {
                $createdTransaction = $service->createTransaction($entry);
                if (!empty($this->receipts[$index])) {
                    $createdTransaction->addMedia($this->receipts[$index]->getRealPath())
                        ->usingFileName($this->receipts[$index]->getClientOriginalName())
                        ->toMediaCollection('receipt');
                }
            }
            session()->flash('message', count($entriesToSave) > 1 ? count($entriesToSave) . ' transactions recorded successfully.' : 'Transaction recorded successfully.');
        }

        if ($this->isModal) {
            $this->dispatch('transaction-saved');

            // Reset to a clean state after save
            $this->entries = [];
            $this->receipts = [];
            $this->existingReceiptUrl = null;
            $this->existingReceiptName = null;
            $this->removeExistingReceipt = false;
            $this->addEntry();
        } else {
            return redirect()->to('/transactions');
        }
    }

    public function with(\App\Services\TagService $tagService)
    {
        return [
            'accounts' => Account::with(['user', 'holders'])->orderBy('name')->get(),
            'tags' => $tagService->getTags(Auth::id(), $this->tagSearch),
        ];
    }
};
?>

<div class="{{ $isModal ? 'p-0' : 'p-6' }} w-full mx-auto">
    <style>
        .custom-scrollbar::-webkit-scrollbar {
            width: 6px;
        }

        .custom-scrollbar::-webkit-scrollbar-track {
            background: #f8fafc;
        }

        .custom-scrollbar::-webkit-scrollbar-thumb {
            background: #cbd5e1;
            border-radius: 10px;
            border: 1px solid #f8fafc;
        }

        .custom-scrollbar::-webkit-scrollbar-thumb:hover {
            background: #94a3b8;
        }
    </style>
    <div class="bg-white rounded-[2.5rem] shadow-2xl border border-slate-100 overflow-hidden">
        <!-- Brand-Matching Gradient Header -->
        <header class="bg-gradient-to-r from-[#ed760e] to-[#56b6e9] px-10 py-8 relative overflow-hidden">
            <div class="absolute right-0 top-0 opacity-15 transform translate-x-1/4 -translate-y-1/4">
                <svg width="240" height="240" viewBox="0 0 200 200" fill="none" xmlns="http://www.w3.org/2000/svg">
                    <circle cx="100" cy="100" r="100" fill="white" />
                </svg>
            </div>
            <div class="relative z-10 flex items-center justify-between">
                <div>
                    <h2 class="text-2xl font-black text-white tracking-tight">
                        {{ $transactionId ? 'Update' : 'New' }} Transaction
                    </h2>
                    <p class="text-white/90 text-sm font-medium mt-1">
                        {{ $transactionId ? 'Refining your financial records' : 'Capturing your latest financial activity' }}
                    </p>
                </div>
                <div class="flex items-center gap-3">
                    <div
                        class="h-12 w-12 bg-white/20 backdrop-blur-md rounded-2xl flex items-center justify-center border border-white/30 shadow-inner">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6 text-white" fill="none" viewBox="0 0 24 24"
                            stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                    </div>
                    @if($isModal)
                        <button type="button" @click="showNewEntryModal = false"
                            class="h-12 w-12 bg-white/20 hover:bg-white/30 text-white rounded-2xl flex items-center justify-center border border-white/30 backdrop-blur-md transition-all cursor-pointer"
                            title="Close">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5"
                                    d="M6 18L18 6M6 6l12 12"></path>
                            </svg>
                        </button>
                    @endif
                </div>
            </div>
        </header>

        <form wire:submit.prevent="save" class="p-8 md:p-10 space-y-8">
            @if (session()->has('message'))
                <div
                    class="bg-emerald-50 text-emerald-700 p-4 rounded-2xl font-bold border border-emerald-100 flex items-center gap-3 animate-bounce">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                        <path fill-rule="evenodd"
                            d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z"
                            clip-rule="evenodd" />
                    </svg>
                    {{ session('message') }}
                </div>
            @endif

            @php
                $formAccountOptions = $accounts->map(fn ($a) => [
                    'id' => (string) $a->id,
                    'name' => (string) $a->name,
                    'bank' => (string) ($a->bank_name ?? ($a->meta['provider'] ?? '')),
                    'holders' => (string) $a->holder_names,
                    'is_joint' => (bool) $a->is_joint,
                    'type' => (string) ($a->account_type ?? 'general'),
                    'balance' => number_format((float) $a->balance, 2),
                ])->values();

                $allSplitTagOptions = app(\App\Services\TagService::class)->getTags(Auth::id())->map(fn ($t) => [
                    'name' => (string) $t->name,
                    'color' => (string) ($t->color ?? '#6366f1'),
                ])->values();
            @endphp

            <div class="space-y-6">
                @foreach($entries as $index => $entry)
                    <div wire:key="tx-entry-{{ $index }}"
                        x-data="{
                            currentType: @entangle('entries.' . $index . '.type').live,
                            isEditing: {{ $transactionId ? 'true' : 'false' }},
                            hasPresetDate: {{ $presetDate ? 'true' : 'false' }},
                            selectType(t) {
                                this.currentType = t;
                                this.$nextTick(() => {
                                    if (this.$refs.amountInput) {
                                        this.$refs.amountInput.focus();
                                    }
                                });
                            },
                            initLocalDateTime(eventDetail = null) {
                                if (this.isEditing) return;
                                const presetDate = eventDetail?.date || null;
                                if (presetDate) {
                                    this.hasPresetDate = true;
                                } else if (eventDetail !== null) {
                                    this.hasPresetDate = false;
                                }
                                const now = new Date();
                                const pad = (n) => String(n).padStart(2, '0');
                                const localDate = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
                                const localTime = `${pad(now.getHours())}:${pad(now.getMinutes())}`;
                                if (presetDate) {
                                    $wire.set('entries.{{ $index }}.date', presetDate, false);
                                } else if (!this.hasPresetDate) {
                                    $wire.set('entries.{{ $index }}.date', localDate, false);
                                }
                                $wire.set('entries.{{ $index }}.time', localTime, false);
                            }
                        }"
                        x-init="initLocalDateTime()"
                        @new-transaction.window="isEditing = false; initLocalDateTime($event.detail || {})"
                        @edit-transaction.window="isEditing = true; hasPresetDate = false"
                        class="p-6 md:p-8 bg-slate-50/60 rounded-3xl border transition-all shadow-sm hover:shadow-md space-y-6"
                        :class="{
                            'border-orange-200/90': currentType === 'debit',
                            'border-emerald-200/90': currentType === 'credit',
                            'border-sky-200/90': currentType === 'transfer',
                            'border-slate-200/80': !currentType
                        }">

                        <!-- Step 1: Explicit Transaction Type Chooser -->
                        <div class="space-y-3 border-b border-slate-200/60 pb-5">
                            <div class="flex items-center justify-between gap-3">
                                <div>
                                    <p class="text-xs font-black text-slate-700 uppercase tracking-wider">
                                        How would you like to log this transaction? <span class="text-rose-500">*</span>
                                    </p>
                                    <p class="text-xs text-slate-400 font-medium mt-0.5">
                                        <span x-show="!currentType">Choose Expense, Income, or Transfer to continue</span>
                                        <span x-show="currentType === 'debit'" class="text-[#ed760e] font-semibold" style="display:none">Logging as Expense (Money Out)</span>
                                        <span x-show="currentType === 'credit'" class="text-emerald-600 font-semibold" style="display:none">Logging as Income (Money In)</span>
                                        <span x-show="currentType === 'transfer'" class="text-sky-600 font-semibold" style="display:none">Logging as Transfer (Between Accounts)</span>
                                    </p>
                                </div>

                                @if(count($entries) > 1 && !$transactionId)
                                    <button type="button" wire:click="removeEntry({{ $index }})"
                                        class="h-10 w-10 rounded-xl bg-rose-50 text-rose-500 hover:bg-rose-100 transition-colors flex items-center justify-center shrink-0 cursor-pointer"
                                        title="Remove Entry">
                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24"
                                            stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                        </svg>
                                    </button>
                                @endif
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                <!-- Expense Card -->
                                <button type="button" @click="selectType('debit')"
                                    class="p-4 rounded-2xl border-2 text-left transition-all flex items-center gap-3.5 cursor-pointer"
                                    :class="currentType === 'debit'
                                        ? 'bg-orange-50 border-[#ed760e] shadow-md shadow-orange-100/70'
                                        : 'bg-white border-slate-200/80 hover:border-orange-300 hover:bg-orange-50/30'">
                                    <div class="h-11 w-11 rounded-xl flex items-center justify-center shrink-0 transition-colors"
                                        :class="currentType === 'debit' ? 'bg-[#ed760e] text-white' : 'bg-orange-50 text-[#ed760e]'">
                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M17 13l-5 5m0 0l-5-5m5 5V6" />
                                        </svg>
                                    </div>
                                    <div class="min-w-0">
                                        <p class="text-sm font-black" :class="currentType === 'debit' ? 'text-[#ed760e]' : 'text-slate-800'">Expense</p>
                                        <p class="text-[11px] font-medium text-slate-500 truncate">Spending, bills, purchases</p>
                                    </div>
                                </button>

                                <!-- Income Card -->
                                <button type="button" @click="selectType('credit')"
                                    class="p-4 rounded-2xl border-2 text-left transition-all flex items-center gap-3.5 cursor-pointer"
                                    :class="currentType === 'credit'
                                        ? 'bg-emerald-50 border-emerald-500 shadow-md shadow-emerald-100/70'
                                        : 'bg-white border-slate-200/80 hover:border-emerald-300 hover:bg-emerald-50/30'">
                                    <div class="h-11 w-11 rounded-xl flex items-center justify-center shrink-0 transition-colors"
                                        :class="currentType === 'credit' ? 'bg-emerald-600 text-white' : 'bg-emerald-50 text-emerald-600'">
                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M7 11l5-5m0 0l5 5m-5-5v12" />
                                        </svg>
                                    </div>
                                    <div class="min-w-0">
                                        <p class="text-sm font-black" :class="currentType === 'credit' ? 'text-emerald-700' : 'text-slate-800'">Income</p>
                                        <p class="text-[11px] font-medium text-slate-500 truncate">Salary, refunds, received</p>
                                    </div>
                                </button>

                                <!-- Transfer Card -->
                                <button type="button" @click="selectType('transfer')"
                                    class="p-4 rounded-2xl border-2 text-left transition-all flex items-center gap-3.5 cursor-pointer"
                                    :class="currentType === 'transfer'
                                        ? 'bg-sky-50 border-[#56b6e9] shadow-md shadow-sky-100/70'
                                        : 'bg-white border-slate-200/80 hover:border-sky-300 hover:bg-sky-50/30'">
                                    <div class="h-11 w-11 rounded-xl flex items-center justify-center shrink-0 transition-colors"
                                        :class="currentType === 'transfer' ? 'bg-[#56b6e9] text-white' : 'bg-sky-50 text-[#56b6e9]'">
                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4" />
                                        </svg>
                                    </div>
                                    <div class="min-w-0">
                                        <p class="text-sm font-black" :class="currentType === 'transfer' ? 'text-sky-700' : 'text-slate-800'">Transfer</p>
                                        <p class="text-[11px] font-medium text-slate-500 truncate">Between accounts or family</p>
                                    </div>
                                </button>
                            </div>

                            @error("entries.$index.type")
                                <span class="text-rose-500 text-xs font-bold px-1 block">{{ $message }}</span>
                            @enderror
                        </div>

                        <!-- Transaction Details (revealed once a type is chosen) -->
                        <div x-show="currentType !== ''" x-transition class="space-y-6">
                        <!-- Row 1: Amount FIRST, then Date & Time -->
                        <div class="grid grid-cols-1 md:grid-cols-12 gap-5 items-start">
                            <!-- Amount (First Place) -->
                            <div class="md:col-span-5 space-y-2">
                                <label class="block text-[11px] font-black text-slate-500 uppercase tracking-widest ml-1">
                                    Amount <span class="text-rose-500">*</span>
                                </label>
                                <div class="group relative">
                                    <span
                                        class="absolute left-4 top-1/2 -translate-y-1/2 font-black text-lg transition-colors"
                                        :class="{
                                            'text-rose-500': currentType === 'debit',
                                            'text-emerald-500': currentType === 'credit',
                                            'text-[#56b6e9]': currentType === 'transfer'
                                        }">₹</span>
                                    <input type="number" step="0.01" x-ref="amountInput" wire:model.live.debounce.200ms="entries.{{ $index }}.amount" required
                                        class="w-full h-[52px] pl-10 pr-4 bg-white border border-slate-200 rounded-2xl focus:bg-white focus:ring-4 transition-all font-black text-lg shadow-xs outline-none tabular-nums"
                                        :class="{
                                            'text-rose-600 focus:ring-rose-50 focus:border-rose-500': currentType === 'debit',
                                            'text-emerald-600 focus:ring-emerald-50 focus:border-emerald-500': currentType === 'credit',
                                            'text-indigo-600 focus:ring-indigo-50 focus:border-indigo-500': currentType === 'transfer'
                                        }" placeholder="0.00">
                                </div>
                                @error("entries.$index.amount") <span
                                class="text-rose-500 text-xs font-bold px-1 block">{{ $message }}</span> @enderror
                            </div>

                            <!-- Date (Auto-filled Today) -->
                            <div class="md:col-span-4 space-y-2">
                                <label class="block text-[11px] font-black text-slate-500 uppercase tracking-widest ml-1">
                                    Date <span class="text-rose-500">*</span>
                                </label>
                                <div class="relative">
                                    <input type="date" wire:model="entries.{{ $index }}.date" required
                                        class="w-full h-[52px] px-4 bg-white border border-slate-200 rounded-2xl focus:bg-white focus:ring-4 focus:ring-indigo-50 focus:border-indigo-500 transition-all text-slate-900 font-bold text-sm shadow-xs outline-none">
                                </div>
                                @error("entries.$index.date") <span
                                class="text-rose-500 text-xs font-bold px-1 block">{{ $message }}</span> @enderror
                            </div>

                            <!-- Time (Auto-filled Current Time) -->
                            <div class="md:col-span-3 space-y-2">
                                <label class="block text-[11px] font-black text-slate-500 uppercase tracking-widest ml-1">
                                    Time
                                </label>
                                <div class="relative">
                                    <input type="time" wire:model="entries.{{ $index }}.time"
                                        class="w-full h-[52px] px-4 bg-white border border-slate-200 rounded-2xl focus:bg-white focus:ring-4 focus:ring-indigo-50 focus:border-indigo-500 transition-all text-slate-900 font-bold text-sm shadow-xs outline-none">
                                </div>
                                @error("entries.$index.time") <span
                                class="text-rose-500 text-xs font-bold px-1 block">{{ $message }}</span> @enderror
                            </div>
                        </div>

                        <!-- Row 2: Category & Account(s) -->
                        <div class="grid grid-cols-1 md:grid-cols-12 gap-5 items-start">
                            <!-- Tag / Category -->
                            @php $entryIsSplit = !empty($entries[$index]['is_split']) && ($entries[$index]['type'] ?? '') !== 'transfer'; @endphp
                            <div class="space-y-2" :class="currentType === 'transfer' ? 'md:col-span-4' : 'md:col-span-6'">
                                <div class="flex items-center justify-between gap-2 ml-1">
                                    <label class="block text-[11px] font-black text-slate-500 uppercase tracking-widest">
                                        Category
                                    </label>
                                    <div x-show="currentType !== 'transfer'" style="display: none;">
                                        @if($entryIsSplit)
                                            <button type="button" wire:click="disableSplit({{ $index }})"
                                                class="text-[11px] font-bold text-slate-500 hover:text-rose-600 transition-colors cursor-pointer">
                                                Use Single Category
                                            </button>
                                        @else
                                            <button type="button" wire:click="enableSplit({{ $index }})"
                                                class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-lg bg-indigo-50 hover:bg-indigo-100 text-indigo-600 text-[11px] font-bold transition-colors cursor-pointer">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="h-3 w-3" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4" />
                                                </svg>
                                                Split Category
                                            </button>
                                        @endif
                                    </div>
                                </div>
                                @if($entryIsSplit)
                                    <div class="h-[52px] px-4 bg-indigo-50/70 border border-indigo-200 rounded-2xl flex items-center justify-between text-xs font-bold text-indigo-700">
                                        <span>Split across {{ count($entries[$index]['splits'] ?? []) }} categories below</span>
                                        <span class="px-2 py-0.5 rounded-md bg-indigo-600 text-white text-[10px] font-black uppercase">Split</span>
                                    </div>
                                @else
                                <div class="relative" x-data="{ 
                                                    open: false,
                                                    focusSearch() {
                                                        $nextTick(() => {
                                                            if (this.open && this.$refs.searchInput) {
                                                                this.$refs.searchInput.focus();
                                                            }
                                                        });
                                                    }
                                                 }" x-effect="if(open) focusSearch()" @click.away="open = false">
                                    <button type="button" @click="open = !open"
                                        class="w-full h-[52px] px-4 bg-white border border-slate-200 rounded-2xl focus:ring-4 focus:ring-indigo-50 transition-all cursor-pointer flex justify-between items-center text-sm shadow-xs">
                                        <div class="flex items-center gap-2.5 truncate">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 text-slate-400 shrink-0"
                                                fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                    d="M7 7h.01M7 11h.01M7 15h.01M13 7h.01M13 11h.01M13 15h.01M17 7h.01M17 11h.01M17 15h.01" />
                                            </svg>
                                            <span
                                                class="truncate {{ $entries[$index]['tag'] ? 'text-slate-900 font-bold' : 'text-slate-400 font-semibold' }}">
                                                {{ $entries[$index]['tag'] ?: 'Select category' }}
                                            </span>
                                        </div>
                                        <svg xmlns="http://www.w3.org/2000/svg"
                                            class="h-4 w-4 text-slate-400 transition-transform shrink-0 ml-2"
                                            :class="open ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24"
                                            stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M19 9l-7 7-7-7"></path>
                                        </svg>
                                    </button>

                                    <div x-show="open" x-transition:enter="transition ease-out duration-200"
                                        x-transition:enter-start="transform opacity-0 -translate-y-2"
                                        x-transition:enter-end="transform opacity-100 translate-y-0"
                                        class="absolute z-50 mt-2 w-full left-0 bg-white rounded-2xl shadow-2xl border border-slate-100 overflow-hidden">
                                        <div class="p-3 border-b border-slate-100 bg-slate-50/50">
                                            <div
                                                class="flex items-center gap-2.5 px-3.5 py-2.5 bg-white border border-slate-200 rounded-xl focus-within:ring-4 focus-within:ring-indigo-50 transition-all">
                                                <svg xmlns="http://www.w3.org/2000/svg"
                                                    class="h-4 w-4 text-slate-400 shrink-0" fill="none"
                                                    viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                        d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                                                </svg>
                                                <input type="text" wire:model.live.debounce.300ms="tagSearch"
                                                    wire:key="tag-search-input-{{ $index }}" x-ref="searchInput"
                                                    @click.stop="" @keydown.enter.prevent=""
                                                    placeholder="Search categories..."
                                                    class="w-full border-none focus:ring-0 p-0 text-sm text-slate-900 placeholder:text-slate-400 bg-transparent font-bold outline-none">
                                            </div>
                                        </div>
                                        <div
                                            class="max-h-56 overflow-y-auto p-2 space-y-1 custom-scrollbar scroll-smooth">
                                            <button type="button" wire:click="selectTag('', {{ $index }})"
                                                @click="open = false"
                                                class="w-full text-left px-3.5 py-2.5 rounded-xl text-xs font-bold text-slate-400 hover:bg-slate-50 hover:text-slate-600 cursor-pointer transition-all flex items-center gap-2">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none"
                                                    viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                        d="M6 18L18 6M6 6l12 12"></path>
                                                </svg>
                                                Clear selection
                                            </button>
                                            @forelse($tags as $t)
                                                <button type="button" wire:key="tag-item-{{ $index }}-{{ $t->id }}"
                                                    wire:click.stop="selectTag('{{ addslashes($t->name) }}', {{ $index }})"
                                                    @click="open = false"
                                                    class="w-full text-left px-3.5 py-2.5 rounded-xl text-sm font-bold flex items-center justify-between transition-all cursor-pointer {{ $entries[$index]['tag'] === $t->name ? 'bg-indigo-600 text-white shadow-md' : 'text-slate-700 hover:bg-slate-50' }}">
                                                    <div class="flex items-center gap-2.5">
                                                        <div
                                                            style="height: 10px; width: 10px; border-radius: 9999px; background-color: {{ $t->color }}; box-shadow: 0 0 8px {{ $t->color }}60;">
                                                        </div>
                                                        {{ $t->name }}
                                                    </div>
                                                </button>
                                            @empty
                                                <div
                                                    class="px-4 py-8 text-center bg-slate-50/50 rounded-2xl border border-dashed border-slate-200 mt-1">
                                                    <p class="text-xs text-slate-400 font-bold uppercase tracking-wider">No
                                                        matching
                                                        categories</p>
                                                </div>
                                            @endforelse
                                        </div>
                                    </div>
                                </div>
                                @endif
                                @error("entries.$index.tag") <span
                                class="text-rose-500 text-xs font-bold px-1 block">{{ $message }}</span> @enderror
                            </div>

                            <!-- Transfer: Source Account (Searchable) -->
                            <div x-show="currentType === 'transfer'" class="md:col-span-4 space-y-2" style="display: none;">
                                <label class="block text-[11px] font-black text-slate-500 uppercase tracking-widest ml-1">
                                    Source Account <span class="text-rose-500">*</span>
                                </label>
                                <div class="relative"
                                    x-data="{
                                        open: false,
                                        query: '',
                                        selected: @entangle('entries.' . $index . '.from_account_id'),
                                        items: {{ \Illuminate\Support\Js::from($formAccountOptions) }},
                                        get selectedItem() {
                                            return this.items.find(i => String(i.id) === String(this.selected)) || null;
                                        },
                                        get filtered() {
                                            const q = this.query.trim().toLowerCase();
                                            if (!q) return this.items;
                                            return this.items.filter(i =>
                                                i.name.toLowerCase().includes(q) ||
                                                i.bank.toLowerCase().includes(q) ||
                                                i.holders.toLowerCase().includes(q) ||
                                                i.type.toLowerCase().includes(q) ||
                                                (i.is_joint && 'joint'.includes(q))
                                            );
                                        },
                                        choose(id) {
                                            this.selected = id;
                                            this.open = false;
                                            this.query = '';
                                        }
                                    }"
                                    @click.away="open = false"
                                    @keydown.escape.window="open = false">
                                    <button type="button"
                                        @click="open = !open; if (open) $nextTick(() => $refs.srcSearch?.focus())"
                                        class="w-full h-[52px] px-4 bg-white border border-slate-200 rounded-2xl focus:ring-4 focus:ring-indigo-50 focus:border-indigo-500 transition-all cursor-pointer flex justify-between items-center text-sm shadow-xs">
                                        <span class="truncate font-bold" :class="selectedItem ? 'text-slate-900' : 'text-slate-400 font-semibold'"
                                            x-text="selectedItem ? (selectedItem.name + (selectedItem.is_joint ? ' [Joint]' : '') + ' (₹' + selectedItem.balance + ')') : 'Choose source account'"></span>
                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 text-slate-400 shrink-0 ml-2 transition-transform" :class="open ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                                        </svg>
                                    </button>

                                    <div x-show="open" x-transition
                                        class="absolute z-50 mt-2 w-full left-0 bg-white rounded-2xl shadow-2xl border border-slate-100 overflow-hidden"
                                        style="display: none;">
                                        <div class="p-2.5 border-b border-slate-100 bg-slate-50/70">
                                            <input type="text" x-ref="srcSearch" x-model="query" @click.stop="" @keydown.enter.prevent=""
                                                placeholder="Search source account..."
                                                class="w-full px-3 py-2 bg-white border border-slate-200 rounded-xl text-xs font-bold text-slate-800 placeholder:text-slate-400 focus:ring-2 focus:ring-indigo-500 outline-none">
                                        </div>
                                        <div class="max-h-60 overflow-y-auto p-1.5 space-y-1 custom-scrollbar">
                                            <template x-for="item in filtered" :key="'src-' + item.id">
                                                <button type="button" @click="choose(item.id)"
                                                    class="w-full text-left px-3 py-2.5 rounded-xl transition-all cursor-pointer flex items-center justify-between gap-2"
                                                    :class="String(selected) === String(item.id) ? 'bg-indigo-600 text-white shadow-sm' : 'text-slate-700 hover:bg-slate-50'">
                                                    <div class="min-w-0">
                                                        <div class="flex items-center gap-1.5">
                                                            <span class="text-xs font-bold truncate" x-text="item.name"></span>
                                                            <span x-show="item.is_joint"
                                                                class="px-1.5 py-0.5 rounded text-[9px] font-black uppercase shrink-0"
                                                                :class="String(selected) === String(item.id) ? 'bg-white/20 text-white' : 'bg-indigo-50 text-indigo-600'">Joint</span>
                                                        </div>
                                                        <div class="text-[10px] truncate mt-0.5"
                                                            :class="String(selected) === String(item.id) ? 'text-indigo-100' : 'text-slate-400'"
                                                            x-text="(item.bank ? item.bank + ' · ' : '') + item.holders"></div>
                                                    </div>
                                                    <span class="text-xs font-black tabular-nums shrink-0"
                                                        :class="String(selected) === String(item.id) ? 'text-white' : 'text-slate-600'"
                                                        x-text="'₹' + item.balance"></span>
                                                </button>
                                            </template>
                                            <div x-show="filtered.length === 0" class="px-3 py-6 text-center text-xs font-bold text-slate-400">
                                                No matching accounts
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                @error("entries.$index.from_account_id") <span
                                    class="text-rose-500 text-xs font-bold px-1 block">{{ $message }}</span>
                                @enderror
                            </div>

                            <!-- Transfer: Destination Account (Searchable) -->
                            <div x-show="currentType === 'transfer'" class="md:col-span-4 space-y-2" style="display: none;">
                                <label class="block text-[11px] font-black text-slate-500 uppercase tracking-widest ml-1">
                                    Destination Account <span class="text-rose-500">*</span>
                                </label>
                                <div class="relative"
                                    x-data="{
                                        open: false,
                                        query: '',
                                        selected: @entangle('entries.' . $index . '.to_account_id'),
                                        items: {{ \Illuminate\Support\Js::from($formAccountOptions) }},
                                        get selectedItem() {
                                            return this.items.find(i => String(i.id) === String(this.selected)) || null;
                                        },
                                        get filtered() {
                                            const q = this.query.trim().toLowerCase();
                                            if (!q) return this.items;
                                            return this.items.filter(i =>
                                                i.name.toLowerCase().includes(q) ||
                                                i.bank.toLowerCase().includes(q) ||
                                                i.holders.toLowerCase().includes(q) ||
                                                i.type.toLowerCase().includes(q) ||
                                                (i.is_joint && 'joint'.includes(q))
                                            );
                                        },
                                        choose(id) {
                                            this.selected = id;
                                            this.open = false;
                                            this.query = '';
                                        }
                                    }"
                                    @click.away="open = false"
                                    @keydown.escape.window="open = false">
                                    <button type="button"
                                        @click="open = !open; if (open) $nextTick(() => $refs.dstSearch?.focus())"
                                        class="w-full h-[52px] px-4 bg-white border border-slate-200 rounded-2xl focus:ring-4 focus:ring-indigo-50 focus:border-indigo-500 transition-all cursor-pointer flex justify-between items-center text-sm shadow-xs">
                                        <span class="truncate font-bold" :class="selectedItem ? 'text-slate-900' : 'text-slate-400 font-semibold'"
                                            x-text="selectedItem ? (selectedItem.name + (selectedItem.is_joint ? ' [Joint]' : '') + ' (₹' + selectedItem.balance + ')') : 'Choose destination account'"></span>
                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 text-slate-400 shrink-0 ml-2 transition-transform" :class="open ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                                        </svg>
                                    </button>

                                    <div x-show="open" x-transition
                                        class="absolute z-50 mt-2 w-full left-0 bg-white rounded-2xl shadow-2xl border border-slate-100 overflow-hidden"
                                        style="display: none;">
                                        <div class="p-2.5 border-b border-slate-100 bg-slate-50/70">
                                            <input type="text" x-ref="dstSearch" x-model="query" @click.stop="" @keydown.enter.prevent=""
                                                placeholder="Search destination account..."
                                                class="w-full px-3 py-2 bg-white border border-slate-200 rounded-xl text-xs font-bold text-slate-800 placeholder:text-slate-400 focus:ring-2 focus:ring-indigo-500 outline-none">
                                        </div>
                                        <div class="max-h-60 overflow-y-auto p-1.5 space-y-1 custom-scrollbar">
                                            <template x-for="item in filtered" :key="'dst-' + item.id">
                                                <button type="button" @click="choose(item.id)"
                                                    class="w-full text-left px-3 py-2.5 rounded-xl transition-all cursor-pointer flex items-center justify-between gap-2"
                                                    :class="String(selected) === String(item.id) ? 'bg-indigo-600 text-white shadow-sm' : 'text-slate-700 hover:bg-slate-50'">
                                                    <div class="min-w-0">
                                                        <div class="flex items-center gap-1.5">
                                                            <span class="text-xs font-bold truncate" x-text="item.name"></span>
                                                            <span x-show="item.is_joint"
                                                                class="px-1.5 py-0.5 rounded text-[9px] font-black uppercase shrink-0"
                                                                :class="String(selected) === String(item.id) ? 'bg-white/20 text-white' : 'bg-indigo-50 text-indigo-600'">Joint</span>
                                                        </div>
                                                        <div class="text-[10px] truncate mt-0.5"
                                                            :class="String(selected) === String(item.id) ? 'text-indigo-100' : 'text-slate-400'"
                                                            x-text="(item.bank ? item.bank + ' · ' : '') + item.holders"></div>
                                                    </div>
                                                    <span class="text-xs font-black tabular-nums shrink-0"
                                                        :class="String(selected) === String(item.id) ? 'text-white' : 'text-slate-600'"
                                                        x-text="'₹' + item.balance"></span>
                                                </button>
                                            </template>
                                            <div x-show="filtered.length === 0" class="px-3 py-6 text-center text-xs font-bold text-slate-400">
                                                No matching accounts
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                @error("entries.$index.to_account_id") <span
                                    class="text-rose-500 text-xs font-bold px-1 block">{{ $message }}</span>
                                @enderror
                            </div>

                            <!-- Expense / Income: Single Account (Searchable) -->
                            <div x-show="currentType !== 'transfer'" class="md:col-span-6 space-y-2">
                                <label class="block text-[11px] font-black text-slate-500 uppercase tracking-widest ml-1">
                                    Account <span class="text-rose-500">*</span>
                                </label>
                                <div class="relative"
                                    x-data="{
                                        open: false,
                                        query: '',
                                        selected: @entangle('entries.' . $index . '.account_id'),
                                        items: {{ \Illuminate\Support\Js::from($formAccountOptions) }},
                                        get selectedItem() {
                                            return this.items.find(i => String(i.id) === String(this.selected)) || null;
                                        },
                                        get filtered() {
                                            const q = this.query.trim().toLowerCase();
                                            if (!q) return this.items;
                                            return this.items.filter(i =>
                                                i.name.toLowerCase().includes(q) ||
                                                i.bank.toLowerCase().includes(q) ||
                                                i.holders.toLowerCase().includes(q) ||
                                                i.type.toLowerCase().includes(q) ||
                                                (i.is_joint && 'joint'.includes(q))
                                            );
                                        },
                                        choose(id) {
                                            this.selected = id;
                                            this.open = false;
                                            this.query = '';
                                        }
                                    }"
                                    @click.away="open = false"
                                    @keydown.escape.window="open = false">
                                    <button type="button"
                                        @click="open = !open; if (open) $nextTick(() => $refs.accSearch?.focus())"
                                        class="w-full h-[52px] px-4 bg-white border border-slate-200 rounded-2xl focus:ring-4 focus:ring-indigo-50 focus:border-indigo-500 transition-all cursor-pointer flex justify-between items-center text-sm shadow-xs">
                                        <span class="truncate font-bold" :class="selectedItem ? 'text-slate-900' : 'text-slate-400 font-semibold'"
                                            x-text="selectedItem ? (selectedItem.name + (selectedItem.is_joint ? ' [Joint]' : '') + ' (₹' + selectedItem.balance + ')') : 'Select an account'"></span>
                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 text-slate-400 shrink-0 ml-2 transition-transform" :class="open ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                                        </svg>
                                    </button>

                                    <div x-show="open" x-transition
                                        class="absolute z-50 mt-2 w-full left-0 bg-white rounded-2xl shadow-2xl border border-slate-100 overflow-hidden"
                                        style="display: none;">
                                        <div class="p-2.5 border-b border-slate-100 bg-slate-50/70">
                                            <input type="text" x-ref="accSearch" x-model="query" @click.stop="" @keydown.enter.prevent=""
                                                placeholder="Search account by name, bank, holder..."
                                                class="w-full px-3 py-2 bg-white border border-slate-200 rounded-xl text-xs font-bold text-slate-800 placeholder:text-slate-400 focus:ring-2 focus:ring-indigo-500 outline-none">
                                        </div>
                                        <div class="max-h-60 overflow-y-auto p-1.5 space-y-1 custom-scrollbar">
                                            <template x-for="item in filtered" :key="'acc-' + item.id">
                                                <button type="button" @click="choose(item.id)"
                                                    class="w-full text-left px-3 py-2.5 rounded-xl transition-all cursor-pointer flex items-center justify-between gap-2"
                                                    :class="String(selected) === String(item.id) ? 'bg-indigo-600 text-white shadow-sm' : 'text-slate-700 hover:bg-slate-50'">
                                                    <div class="min-w-0">
                                                        <div class="flex items-center gap-1.5">
                                                            <span class="text-xs font-bold truncate" x-text="item.name"></span>
                                                            <span x-show="item.is_joint"
                                                                class="px-1.5 py-0.5 rounded text-[9px] font-black uppercase shrink-0"
                                                                :class="String(selected) === String(item.id) ? 'bg-white/20 text-white' : 'bg-indigo-50 text-indigo-600'">Joint</span>
                                                        </div>
                                                        <div class="text-[10px] truncate mt-0.5"
                                                            :class="String(selected) === String(item.id) ? 'text-indigo-100' : 'text-slate-400'"
                                                            x-text="(item.bank ? item.bank + ' · ' : '') + item.holders"></div>
                                                    </div>
                                                    <span class="text-xs font-black tabular-nums shrink-0"
                                                        :class="String(selected) === String(item.id) ? 'text-white' : 'text-slate-600'"
                                                        x-text="'₹' + item.balance"></span>
                                                </button>
                                            </template>
                                            <div x-show="filtered.length === 0" class="px-3 py-6 text-center text-xs font-bold text-slate-400">
                                                No matching accounts
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                @error("entries.$index.account_id") <span
                                    class="text-rose-500 text-xs font-bold px-1 block">{{ $message }}</span>
                                @enderror
                            </div>
                        </div>

                        <!-- Split Category Breakdown Panel (when Split is enabled on Expense or Income) -->
                        @if($entryIsSplit)
                            @php
                                $txTotalAmt = round((float) ($entries[$index]['amount'] ?: 0), 2);
                                $splitsList = $entries[$index]['splits'] ?? [];
                                $allocatedAmt = round(collect($splitsList)->sum(fn ($s) => (float) ($s['amount'] ?: 0)), 2);
                                $remainingAmt = round($txTotalAmt - $allocatedAmt, 2);
                            @endphp
                            <div class="bg-white rounded-2xl border-2 border-indigo-100 p-5 space-y-4 shadow-xs">
                                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 pb-3">
                                    <div>
                                        <p class="text-xs font-black text-slate-800 uppercase tracking-wider">Category Split Breakdown</p>
                                        <p class="text-[11px] text-slate-500 mt-0.5">Split amounts must add up to the full transaction amount.</p>
                                    </div>
                                    <div class="flex items-center gap-2 text-xs font-black tabular-nums">
                                        <span class="text-slate-500">
                                            ₹{{ number_format($allocatedAmt, 2) }} / ₹{{ number_format($txTotalAmt, 2) }}
                                        </span>
                                        @if($txTotalAmt > 0 && abs($remainingAmt) <= 0.01)
                                            <span class="px-2.5 py-1 rounded-lg bg-emerald-50 text-emerald-700 border border-emerald-200">
                                                ✓ Balanced
                                            </span>
                                        @elseif($remainingAmt > 0)
                                            <span class="px-2.5 py-1 rounded-lg bg-amber-50 text-amber-700 border border-amber-200">
                                                Remaining: ₹{{ number_format($remainingAmt, 2) }}
                                            </span>
                                        @else
                                            <span class="px-2.5 py-1 rounded-lg bg-rose-50 text-rose-600 border border-rose-200">
                                                Over by ₹{{ number_format(abs($remainingAmt), 2) }}
                                            </span>
                                        @endif
                                    </div>
                                </div>

                                @error("entries.$index.splits")
                                    <div class="p-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-600 text-xs font-bold">
                                        {{ $message }}
                                    </div>
                                @enderror

                                <div class="space-y-3">
                                    @foreach($splitsList as $sIdx => $splitRow)
                                        <div wire:key="split-row-{{ $index }}-{{ $sIdx }}"
                                            class="grid grid-cols-1 md:grid-cols-12 gap-3 items-start bg-slate-50/70 p-3 rounded-xl border border-slate-200/70">
                                            <!-- Split Category Searchable Picker -->
                                            <div class="md:col-span-5 space-y-1">
                                                <div class="relative"
                                                    x-data="{
                                                        open: false,
                                                        query: '',
                                                        selected: @entangle('entries.' . $index . '.splits.' . $sIdx . '.tag'),
                                                        items: {{ \Illuminate\Support\Js::from($allSplitTagOptions) }},
                                                        get selectedItem() {
                                                            return this.items.find(i => i.name === this.selected) || null;
                                                        },
                                                        get filtered() {
                                                            const q = this.query.trim().toLowerCase();
                                                            if (!q) return this.items;
                                                            return this.items.filter(i => i.name.toLowerCase().includes(q));
                                                        },
                                                        choose(name) {
                                                            this.selected = name;
                                                            this.open = false;
                                                            this.query = '';
                                                        }
                                                    }"
                                                    @click.away="open = false"
                                                    @keydown.escape.window="open = false">
                                                    <button type="button"
                                                        @click="open = !open; if (open) $nextTick(() => $refs.splitTagSearch?.focus())"
                                                        class="w-full h-[42px] px-3 bg-white border border-slate-200 rounded-xl flex items-center justify-between text-xs font-bold cursor-pointer">
                                                        <span class="flex items-center gap-2 truncate">
                                                            <span x-show="selectedItem" class="h-2.5 w-2.5 rounded-full shrink-0" :style="'background-color: ' + (selectedItem?.color || '#6366f1')"></span>
                                                            <span class="truncate" :class="selected ? 'text-slate-800' : 'text-slate-400 font-semibold'" x-text="selected || 'Select category *'"></span>
                                                        </span>
                                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5 text-slate-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                                                        </svg>
                                                    </button>
                                                    <div x-show="open" x-transition
                                                        class="absolute z-50 mt-1.5 w-full left-0 bg-white rounded-xl shadow-2xl border border-slate-200 overflow-hidden"
                                                        style="display: none;">
                                                        <div class="p-2 border-b border-slate-100 bg-slate-50/70">
                                                            <input type="text" x-ref="splitTagSearch" x-model="query" @click.stop="" @keydown.enter.prevent="if (filtered.length > 0) choose(filtered[0].name)"
                                                                placeholder="Search category..."
                                                                class="w-full px-2.5 py-1.5 bg-white border border-slate-200 rounded-lg text-xs font-semibold text-slate-800 outline-none focus:ring-2 focus:ring-indigo-500">
                                                        </div>
                                                        <div class="max-h-48 overflow-y-auto p-1 space-y-0.5 custom-scrollbar">
                                                            <template x-for="item in filtered" :key="'st-' + item.name">
                                                                <button type="button" @click="choose(item.name)"
                                                                    class="w-full px-2.5 py-2 rounded-lg text-left text-xs font-bold flex items-center gap-2 cursor-pointer transition-colors"
                                                                    :class="selected === item.name ? 'bg-indigo-600 text-white' : 'text-slate-700 hover:bg-slate-50'">
                                                                    <span class="h-2.5 w-2.5 rounded-full shrink-0" :style="'background-color: ' + item.color"></span>
                                                                    <span class="truncate" x-text="item.name"></span>
                                                                </button>
                                                            </template>
                                                            <div x-show="filtered.length === 0" class="px-3 py-4 text-center text-[11px] text-slate-400 font-semibold">No matching categories</div>
                                                        </div>
                                                    </div>
                                                </div>
                                                @error("entries.$index.splits.$sIdx.tag")
                                                    <span class="text-rose-500 text-[11px] font-bold block">{{ $message }}</span>
                                                @enderror
                                            </div>

                                            <!-- Split Amount + Fill Remaining -->
                                            <div class="md:col-span-3 space-y-1">
                                                <div class="relative flex items-center gap-1.5">
                                                    <div class="relative flex-1">
                                                        <span class="absolute left-3 top-1/2 -translate-y-1/2 text-xs font-black text-slate-400">₹</span>
                                                        <input type="number" step="0.01" wire:model.live.debounce.150ms="entries.{{ $index }}.splits.{{ $sIdx }}.amount"
                                                            placeholder="0.00"
                                                            class="w-full h-[42px] pl-7 pr-2.5 bg-white border border-slate-200 rounded-xl text-xs font-black text-slate-900 tabular-nums focus:ring-2 focus:ring-indigo-500 outline-none">
                                                    </div>
                                                    @if($remainingAmt > 0 && empty($splitRow['amount']))
                                                        <button type="button" wire:click="fillRemainingSplit({{ $index }}, {{ $sIdx }})"
                                                            class="px-2 py-2 rounded-lg bg-amber-50 hover:bg-amber-100 text-amber-700 border border-amber-200 text-[10px] font-black uppercase shrink-0 cursor-pointer"
                                                            title="Fill remaining ₹{{ number_format($remainingAmt, 2) }}">
                                                            Fill
                                                        </button>
                                                    @endif
                                                </div>
                                                @error("entries.$index.splits.$sIdx.amount")
                                                    <span class="text-rose-500 text-[11px] font-bold block">{{ $message }}</span>
                                                @enderror
                                            </div>

                                            <!-- Split Optional Note + Remove -->
                                            <div class="md:col-span-4 flex items-center gap-2">
                                                <input type="text" wire:model="entries.{{ $index }}.splits.{{ $sIdx }}.note"
                                                    placeholder="Item note (optional)..."
                                                    class="flex-1 h-[42px] px-3 bg-white border border-slate-200 rounded-xl text-xs font-medium text-slate-700 placeholder:text-slate-400 focus:ring-2 focus:ring-indigo-500 outline-none">
                                                @if(count($splitsList) > 2)
                                                    <button type="button" wire:click="removeSplitRow({{ $index }}, {{ $sIdx }})"
                                                        class="h-[42px] w-[42px] rounded-xl bg-white border border-slate-200 text-slate-400 hover:text-rose-600 hover:border-rose-200 hover:bg-rose-50 flex items-center justify-center shrink-0 transition-colors cursor-pointer"
                                                        title="Remove split">
                                                        &times;
                                                    </button>
                                                @endif
                                            </div>
                                        </div>
                                    @endforeach
                                </div>

                                <div class="flex items-center justify-between pt-1">
                                    <button type="button" wire:click="addSplitRow({{ $index }})"
                                        class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-indigo-50 hover:bg-indigo-100 text-indigo-700 text-xs font-bold transition-colors cursor-pointer">
                                        <span>+</span>
                                        <span>Add Split Line</span>
                                    </button>
                                    @if($remainingAmt > 0)
                                        <span class="text-[11px] font-semibold text-amber-600">
                                            Tip: Click <strong>+ Add Split Line</strong> to auto-fill ₹{{ number_format($remainingAmt, 2) }}
                                        </span>
                                    @endif
                                </div>
                            </div>
                        @endif

                        <!-- Row 3: Description & Receipt Attachment -->
                        <div class="grid grid-cols-1 md:grid-cols-12 gap-5 items-start">
                            <!-- Description -->
                            <div class="md:col-span-7 space-y-2">
                                <label class="block text-[11px] font-black text-slate-500 uppercase tracking-widest ml-1">
                                    Description / Memo
                                </label>
                                <div class="group relative">
                                    <input type="text" wire:model="entries.{{ $index }}.description"
                                        class="w-full h-[52px] px-4 bg-white border border-slate-200 rounded-2xl focus:bg-white focus:ring-4 focus:ring-indigo-50 focus:border-indigo-500 transition-all font-bold text-slate-900 text-sm shadow-xs outline-none"
                                        placeholder="Add a note to this transaction...">
                                </div>
                                @error("entries.$index.description") <span
                                    class="text-rose-500 text-xs font-bold px-1 block">{{ $message }}</span>
                                @enderror
                            </div>

                            <!-- Receipt / Invoice Attachment -->
                            <div class="md:col-span-5 space-y-2">
                                <label class="block text-[11px] font-black text-slate-500 uppercase tracking-widest ml-1">
                                    Receipt / Invoice <span class="text-slate-300 font-semibold normal-case tracking-normal">(Optional)</span>
                                </label>
                                <div class="relative">
                                    @if(!empty($receipts[$index]))
                                        <!-- Newly Selected File Pill -->
                                        <div class="w-full h-[52px] px-4 bg-orange-50/70 border border-[#ed760e]/30 rounded-2xl flex items-center justify-between gap-2 shadow-xs">
                                            <div class="flex items-center gap-2.5 min-w-0">
                                                <div class="h-8 w-8 rounded-xl bg-[#ed760e] text-white flex items-center justify-center shrink-0">
                                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M15.172 7l-6.586 6.586a2 2 0 102.828 2.828l6.414-6.586a4 4 0 00-5.656-5.656l-6.415 6.585a6 6 0 108.486 8.486L20.5 13" />
                                                    </svg>
                                                </div>
                                                <span class="text-xs font-bold text-slate-800 truncate">
                                                    {{ $receipts[$index]->getClientOriginalName() }}
                                                </span>
                                            </div>
                                            <button type="button" wire:click="clearReceipt({{ $index }})"
                                                class="p-1.5 text-slate-400 hover:text-rose-600 hover:bg-rose-50 rounded-lg transition-colors shrink-0 cursor-pointer"
                                                title="Remove selected file">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M6 18L18 6M6 6l12 12" />
                                                </svg>
                                            </button>
                                        </div>
                                    @elseif($transactionId && $existingReceiptUrl && !$removeExistingReceipt)
                                        <!-- Existing Saved Attachment Pill -->
                                        <div class="w-full h-[52px] px-4 bg-emerald-50/70 border border-emerald-200 rounded-2xl flex items-center justify-between gap-2 shadow-xs">
                                            <a href="{{ $existingReceiptUrl }}" target="_blank"
                                                class="flex items-center gap-2.5 min-w-0 group/link">
                                                <div class="h-8 w-8 rounded-xl bg-emerald-600 text-white flex items-center justify-center shrink-0">
                                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M15.172 7l-6.586 6.586a2 2 0 102.828 2.828l6.414-6.586a4 4 0 00-5.656-5.656l-6.415 6.585a6 6 0 108.486 8.486L20.5 13" />
                                                    </svg>
                                                </div>
                                                <div class="flex flex-col min-w-0">
                                                    <span class="text-xs font-bold text-emerald-900 group-hover/link:underline truncate">
                                                        {{ $existingReceiptName ?: 'Attached Receipt' }}
                                                    </span>
                                                    <span class="text-[10px] font-bold text-emerald-600">Click to view</span>
                                                </div>
                                            </a>
                                            <div class="flex items-center gap-1 shrink-0">
                                                <label for="receipt-upload-{{ $index }}"
                                                    class="px-2.5 py-1 text-[10px] font-black uppercase tracking-wider bg-white text-slate-600 hover:text-indigo-600 border border-slate-200 rounded-lg cursor-pointer transition-colors">
                                                    Replace
                                                </label>
                                                <button type="button" wire:click="markExistingReceiptForRemoval"
                                                    class="p-1.5 text-slate-400 hover:text-rose-600 hover:bg-rose-50 rounded-lg transition-colors cursor-pointer"
                                                    title="Remove receipt">
                                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                                    </svg>
                                                </button>
                                            </div>
                                        </div>
                                    @else
                                        <!-- Upload Trigger Box -->
                                        <label for="receipt-upload-{{ $index }}"
                                            class="w-full h-[52px] px-4 bg-white hover:bg-slate-50/80 border border-dashed border-slate-300 hover:border-[#ed760e] rounded-2xl flex items-center justify-between gap-3 cursor-pointer transition-all shadow-xs group">
                                            <div class="flex items-center gap-2.5 min-w-0">
                                                <div class="h-8 w-8 rounded-xl bg-slate-100 group-hover:bg-orange-50 text-slate-500 group-hover:text-[#ed760e] flex items-center justify-center transition-colors shrink-0">
                                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                                                    </svg>
                                                </div>
                                                <span class="text-xs font-bold text-slate-500 group-hover:text-slate-800 truncate transition-colors">
                                                    Attach receipt or invoice...
                                                </span>
                                            </div>
                                            <span class="text-[10px] font-black uppercase tracking-wider text-slate-400 bg-slate-100 px-2 py-1 rounded-lg shrink-0">
                                                JPG, PNG, PDF
                                            </span>
                                        </label>
                                    @endif

                                    <input id="receipt-upload-{{ $index }}" type="file"
                                        wire:model="receipts.{{ $index }}"
                                        accept=".jpg,.jpeg,.png,.webp,.pdf"
                                        class="hidden">

                                    <div wire:loading wire:target="receipts.{{ $index }}"
                                        class="absolute inset-0 bg-white/90 backdrop-blur-xs rounded-2xl flex items-center justify-center gap-2 text-xs font-black text-[#ed760e]">
                                        <svg class="animate-spin h-4 w-4 text-[#ed760e]" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                                        </svg>
                                        Uploading...
                                    </div>
                                </div>
                                @error("receipts.$index") <span
                                    class="text-rose-500 text-xs font-bold px-1 block">{{ $message }}</span>
                                @enderror
                            </div>
                        </div>
                        </div>
                    </div>
                @endforeach
            </div>

            @php
                $allEntriesHaveType = !empty($entries) && collect($entries)->every(fn ($e) => !empty($e['type']));
            @endphp

            @if(!$transactionId && $allEntriesHaveType)
                <div class="flex justify-center">
                    <button type="button" wire:click="addEntry"
                        class="flex items-center gap-2 px-6 py-3 rounded-2xl bg-indigo-50 text-indigo-600 font-bold hover:bg-indigo-100 transition-colors cursor-pointer text-sm">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor">
                            <path fill-rule="evenodd"
                                d="M10 5a1 1 0 011 1v3h3a1 1 0 110 2h-3v3a1 1 0 11-2 0v-3H6a1 1 0 110-2h3V6a1 1 0 011-1z"
                                clip-rule="evenodd" />
                        </svg>
                        Add Another Entry
                    </button>
                </div>
            @endif

            <div class="pt-6 flex justify-end items-center gap-4 border-t border-slate-100">
                @if(!$isModal)
                    <a href="/transactions"
                        class="px-8 py-3.5 rounded-2xl font-black text-slate-500 hover:text-slate-700 hover:bg-slate-100 transition-all text-center text-sm">
                        Cancel
                    </a>
                @else
                    <button type="button" @click="showNewEntryModal = false; $dispatch('close-modal')"
                        class="px-8 py-3.5 rounded-2xl font-black text-slate-500 hover:text-slate-700 hover:bg-slate-100 transition-all text-center text-sm cursor-pointer">
                        Cancel
                    </button>
                @endif
                <button type="submit" @disabled(!$allEntriesHaveType)
                    class="px-10 py-3.5 rounded-2xl font-black text-white transition-all text-base {{ $allEntriesHaveType ? 'bg-[#ed760e] hover:bg-[#d8690d] shadow-xl shadow-orange-200/80 transform active:scale-95 cursor-pointer' : 'bg-slate-300 cursor-not-allowed' }}">
                    {{ $transactionId ? 'Update Record' : 'Save ' . (count($entries) > 1 ? 'Records' : 'Record') }}
                </button>
            </div>
        </form>
    </div>
</div>