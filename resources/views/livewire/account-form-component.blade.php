<?php

use Livewire\Volt\Component;
use App\Models\Account;
use App\Models\User;
use App\Services\AccountService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

new class extends Component
{
    public ?int $accountId = null;
    public $name;
    public $initial_balance = 0;
    public $account_type = 'savings';
    public bool $include_in_net_worth = true;
    public array $holder_ids = [];
    public $bank_name;
    public $account_holder_name;
    public $account_number;
    public $ifsc_code;
    public $branch_address;
    public $remarks;
    public $balance;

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

    public bool $isEdit = false;

    public function updatedAccountType($value): void
    {
        if (!$this->isEdit) {
            $this->include_in_net_worth = ($value !== 'insurance');
        }
    }

    public function toggleHolder(int $userId): void
    {
        $ids = array_map('intval', $this->holder_ids);
        if (in_array($userId, $ids, true)) {
            if (count($ids) <= 1) {
                return;
            }
            $ids = array_values(array_diff($ids, [$userId]));
        } else {
            $ids[] = $userId;
        }
        $this->holder_ids = $ids;
    }

    public function mount(?Account $account = null)
    {
        $this->holder_ids = [(int) Auth::id()];

        if ($account && $account->exists) {
            $account->loadMissing(['user', 'holders']);
            if (!$account->isOwnedBy(Auth::id()) && !Auth::user()->is_admin) {
                abort(403, 'You do not have permission to edit this account.');
            }

            $this->isEdit = true;
            $this->accountId = $account->id;
            $this->name = $account->name;
            $this->balance = $account->balance;
            $this->initial_balance = $account->initial_balance ?? 0;
            $this->account_type = $account->account_type;
            $this->include_in_net_worth = $account->countsInNetWorth();
            $this->holder_ids = $account->getAllHolderIds();
            $this->bank_name = $account->bank_name;
            $this->account_holder_name = $account->account_holder_name;
            $this->account_number = $account->account_number;
            $this->ifsc_code = $account->ifsc_code;
            $this->branch_address = $account->branch_address;
            $this->remarks = $account->remarks;
            if (is_array($account->meta)) {
                $this->meta = array_merge($this->meta, $account->meta);
            }
        }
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
            $cleanHolderIds = [(int) $user->id];
        }
        $isBank = in_array($this->account_type, Account::BANK_TYPES, true);
        $metaPayload = $this->cleanedMetaForType($this->account_type);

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

        if ($this->isEdit) {
            $this->validate([
                'name' => [
                    'required', 'string', 'max:255',
                    Rule::unique('accounts', 'name')
                        ->where(fn ($q) => $q->whereNull('deleted_at')->whereIn('user_id', function ($query) use ($user) {
                            $query->select('id')
                                ->from('users')
                                ->where('unid', $user->unid);
                        }))
                        ->ignore($this->accountId),
                ],
                'balance'      => 'required|numeric',
                'account_type' => $typesRule,
                'bank_name'    => 'nullable|string|max:255',
                'account_holder_name' => 'nullable|string|max:255',
                'account_number'      => 'nullable|string|max:255',
                'ifsc_code'           => 'nullable|string|max:255',
                'branch_address'      => 'nullable|string|max:500',
                'remarks'             => 'nullable|string|max:1000',
            ]);

            $account = Account::with(['user', 'holders'])->findOrFail($this->accountId);
            $accountService->updateAccount($account, array_merge($commonPayload, [
                'balance' => $this->balance,
            ]));

            session()->flash('account-message', 'Account updated successfully.');
        } else {
            $this->validate([
                'name' => [
                    'required', 'string', 'max:255',
                    Rule::unique('accounts', 'name')
                        ->where(fn ($q) => $q->whereNull('deleted_at')->whereIn('user_id', function ($query) use ($user) {
                            $query->select('id')
                                ->from('users')
                                ->where('unid', $user->unid);
                        })),
                ],
                'initial_balance' => 'required|numeric',
                'account_type'    => $typesRule,
                'bank_name'       => 'nullable|string|max:255',
                'account_holder_name' => 'nullable|string|max:255',
                'account_number'      => 'nullable|string|max:255',
                'ifsc_code'           => 'nullable|string|max:255',
                'branch_address'      => 'nullable|string|max:500',
                'remarks'             => 'nullable|string|max:1000',
            ]);

            $accountService->createAccount(array_merge($commonPayload, [
                'balance' => $this->initial_balance,
                'initial_balance' => $this->initial_balance,
                'user_id' => $user->id,
            ]));

            session()->flash('account-message', 'Account created successfully.');
        }

        return redirect('/accounts');
    }

    public function with()
    {
        return [
            'workspaceUsers' => User::orderBy('name')->get(['id', 'name', 'email']),
        ];
    }
};
?>

<div class="p-6 w-full mx-auto space-y-6">

    {{-- Header --}}
    <div class="flex items-center gap-4">
        <a href="/accounts" class="p-2 rounded-xl bg-white border border-slate-200 text-slate-500 hover:text-indigo-600 hover:border-indigo-200 transition-all shadow-sm">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                <path fill-rule="evenodd" d="M9.707 16.707a1 1 0 01-1.414 0l-6-6a1 1 0 010-1.414l6-6a1 1 0 011.414 1.414L5.414 9H17a1 1 0 110 2H5.414l4.293 4.293a1 1 0 010 1.414z" clip-rule="evenodd" />
            </svg>
        </a>
        <div>
            <h1 class="text-2xl font-bold text-slate-900">{{ $isEdit ? 'Edit Account' : 'New Account' }}</h1>
            <p class="text-sm text-slate-500 mt-0.5">{{ $isEdit ? 'Update your account details below.' : 'Fill in the details to create a new account.' }}</p>
        </div>
    </div>

    {{-- Flash message --}}
    @if(session()->has('account-message'))
        <div class="bg-emerald-50 text-emerald-700 p-4 rounded-2xl text-sm border border-emerald-100">
            {{ session('account-message') }}
        </div>
    @endif

    {{-- Form Card --}}
    <div class="bg-white rounded-3xl shadow-sm border border-slate-100 overflow-hidden">
        <div class="bg-indigo-600 px-8 py-5 text-white">
            <h2 class="font-bold text-lg">{{ $isEdit ? 'Account Details' : 'Account Information' }}</h2>
            <p class="text-indigo-200 text-sm mt-0.5">All fields marked with * are required</p>
        </div>

        <form wire:submit="save" class="p-8 space-y-5">

            {{-- Account Name & Type --}}
            <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                <div class="space-y-1.5">
                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Account Name <span class="text-rose-500">*</span></label>
                    <input type="text" wire:model="name" required placeholder="e.g. HDFC Savings"
                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-transparent transition-all text-sm">
                    @error('name') <span class="text-[10px] text-rose-500 font-bold ml-1">{{ $message }}</span> @enderror
                </div>
                <div class="space-y-1.5">
                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Account Type <span class="text-rose-500">*</span></label>
                    <select wire:model.live="account_type" required
                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-transparent transition-all text-sm font-semibold">
                        <option value="salary">Salary</option>
                        <option value="general">General</option>
                        <option value="cash">Cash / Wallet</option>
                        <option value="savings">Savings</option>
                        <option value="investment">Investment</option>
                        <option value="insurance">Insurance / Policy</option>
                        <option value="liability">Liability (Owed)</option>
                    </select>
                    @error('account_type') <span class="text-[10px] text-rose-500 font-bold ml-1">{{ $message }}</span> @enderror
                </div>
            </div>

            {{-- Account Holders (Individual / Joint Account) --}}
            @if($workspaceUsers->count() > 0)
                <div class="bg-slate-50/80 border border-slate-200/80 rounded-2xl p-4 space-y-2.5">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <label class="text-xs font-bold text-slate-600 uppercase tracking-wider">Account Holders (Individual or Joint)</label>
                            <p class="text-[11px] text-slate-500 mt-0.5">Select multiple family members to create a Joint Account.</p>
                        </div>
                        @if(count($holder_ids) > 1)
                            <span class="px-2.5 py-1 rounded-lg bg-indigo-600 text-white text-[10px] font-black uppercase tracking-wider">Joint Account ({{ count($holder_ids) }} holders)</span>
                        @endif
                    </div>
                    <div class="flex flex-wrap gap-2 pt-1">
                        @foreach($workspaceUsers as $member)
                            @php $isSelected = in_array((int) $member->id, array_map('intval', $holder_ids), true); @endphp
                            <button type="button" wire:click="toggleHolder({{ $member->id }})"
                                class="px-3.5 py-2 rounded-xl border text-xs font-bold transition-all flex items-center gap-2 {{ $isSelected ? 'bg-indigo-600 text-white border-indigo-600 shadow-sm' : 'bg-white text-slate-600 border-slate-200 hover:border-indigo-300 hover:text-indigo-700' }}">
                                <span>{{ $isSelected ? '✓' : '+' }}</span>
                                <span>{{ $member->name }}</span>
                            </button>
                        @endforeach
                    </div>
                </div>
            @endif

            {{-- Balance --}}
            <div class="space-y-3">
                <div class="space-y-1.5">
                    @if($isEdit)
                        <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">{{ $account_type === 'insurance' ? 'Current Fund / Surrender Value (₹)' : 'Current Balance' }} <span class="text-rose-500">*</span></label>
                        <input type="number" step="0.01" wire:model="balance" required
                            class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-transparent transition-all text-sm">
                        @error('balance') <span class="text-[10px] text-rose-500 font-bold ml-1">{{ $message }}</span> @enderror
                    @else
                        <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">{{ $account_type === 'insurance' ? 'Current Fund / Surrender Value (₹)' : 'Initial Balance' }} <span class="text-rose-500">*</span></label>
                        <input type="number" step="0.01" wire:model="initial_balance" required
                            class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-transparent transition-all text-sm">
                        @error('initial_balance') <span class="text-[10px] text-rose-500 font-bold ml-1">{{ $message }}</span> @enderror
                    @endif
                </div>
                @if($account_type === 'insurance')
                    <label class="flex items-start gap-3 p-3.5 rounded-xl bg-teal-50/70 border border-teal-200/70 cursor-pointer">
                        <input type="checkbox" wire:model="include_in_net_worth"
                            class="mt-0.5 rounded border-teal-300 text-teal-600 focus:ring-teal-500">
                        <div>
                            <span class="text-xs font-bold text-teal-900 block">Include Fund Value in Dashboard Net Worth</span>
                            <span class="text-[11px] text-teal-700/90">Keep unchecked for Health / Term policies. Turn ON for LIC / Endowment policies with a surrender value.</span>
                        </div>
                    </label>
                @endif
            </div>

            <div class="border-t border-slate-100 pt-5">
                @if(in_array($account_type, ['salary', 'general', 'savings'], true))
                    <p class="text-xs font-bold text-slate-400 uppercase tracking-wider mb-4">Bank Details (Optional)</p>
                    <div class="space-y-5">
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Bank Name</label>
                                <input type="text" wire:model="bank_name" placeholder="e.g. Punjab & Sind Bank"
                                    class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-transparent transition-all text-sm">
                            </div>
                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Account Holder</label>
                                <input type="text" wire:model="account_holder_name" placeholder="Full name"
                                    class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-transparent transition-all text-sm">
                            </div>
                        </div>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Account Number</label>
                                <input type="text" wire:model="account_number"
                                    class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-transparent transition-all text-sm font-mono">
                            </div>
                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">IFSC Code</label>
                                <input type="text" wire:model="ifsc_code"
                                    class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-transparent transition-all text-sm font-mono uppercase">
                            </div>
                        </div>
                        <div class="space-y-1.5">
                            <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Branch Address</label>
                            <textarea wire:model="branch_address" rows="2" placeholder="Branch address..."
                                class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-transparent transition-all text-sm resize-none"></textarea>
                        </div>
                    </div>
                @elseif($account_type === 'insurance')
                    <p class="text-xs font-bold text-teal-600 uppercase tracking-wider mb-4">Policy Details (Optional)</p>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                        <div class="space-y-1.5">
                            <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Insurer / Provider</label>
                            <input type="text" wire:model="meta.provider" placeholder="e.g. Star Health, LIC"
                                class="w-full px-4 py-3 rounded-xl border border-slate-200 text-sm">
                        </div>
                        <div class="space-y-1.5">
                            <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Policy Category</label>
                            <select wire:model="meta.policy_type" class="w-full px-4 py-3 rounded-xl border border-slate-200 text-sm font-semibold">
                                <option value="health">Health Insurance</option>
                                <option value="life">Life Insurance / LIC</option>
                                <option value="term">Term Plan</option>
                                <option value="vehicle">Vehicle Insurance</option>
                                <option value="other">Other Policy</option>
                            </select>
                        </div>
                        <div class="space-y-1.5">
                            <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Policy Number</label>
                            <input type="text" wire:model="meta.policy_number" class="w-full px-4 py-3 rounded-xl border border-slate-200 text-sm font-mono">
                        </div>
                        <div class="space-y-1.5">
                            <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Sum Assured / Coverage (₹)</label>
                            <input type="number" wire:model="meta.sum_assured" class="w-full px-4 py-3 rounded-xl border border-slate-200 text-sm">
                        </div>
                        <div class="space-y-1.5">
                            <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Premium Amount (₹)</label>
                            <input type="number" step="0.01" wire:model="meta.premium_amount" class="w-full px-4 py-3 rounded-xl border border-slate-200 text-sm">
                        </div>
                        <div class="space-y-1.5">
                            <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Premium Frequency</label>
                            <select wire:model="meta.premium_frequency" class="w-full px-4 py-3 rounded-xl border border-slate-200 text-sm font-semibold">
                                <option value="yearly">Yearly</option>
                                <option value="half_yearly">Half-Yearly</option>
                                <option value="quarterly">Quarterly</option>
                                <option value="monthly">Monthly</option>
                                <option value="one_time">One-Time</option>
                            </select>
                        </div>
                        <div class="space-y-1.5">
                            <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Next Renewal Date</label>
                            <input type="date" wire:model="meta.renewal_date" class="w-full px-4 py-3 rounded-xl border border-slate-200 text-sm">
                        </div>
                        <div class="space-y-1.5">
                            <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Nominee</label>
                            <input type="text" wire:model="meta.nominee" class="w-full px-4 py-3 rounded-xl border border-slate-200 text-sm">
                        </div>
                    </div>
                @elseif($account_type === 'investment')
                    <p class="text-xs font-bold text-purple-600 uppercase tracking-wider mb-4">Investment Details (Optional)</p>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                        <div class="space-y-1.5">
                            <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Platform / Provider</label>
                            <input type="text" wire:model="meta.provider" placeholder="e.g. Zerodha, PPF, NPS" class="w-full px-4 py-3 rounded-xl border border-slate-200 text-sm">
                        </div>
                        <div class="space-y-1.5">
                            <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Folio / Demat / PRAN No.</label>
                            <input type="text" wire:model="meta.folio_number" class="w-full px-4 py-3 rounded-xl border border-slate-200 text-sm font-mono">
                        </div>
                    </div>
                @elseif($account_type === 'liability')
                    <p class="text-xs font-bold text-rose-600 uppercase tracking-wider mb-4">Loan / Card Details (Optional)</p>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                        <div class="space-y-1.5">
                            <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Lender / Card Issuer</label>
                            <input type="text" wire:model="meta.lender" class="w-full px-4 py-3 rounded-xl border border-slate-200 text-sm">
                        </div>
                        <div class="space-y-1.5">
                            <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Loan / Card Number</label>
                            <input type="text" wire:model="meta.loan_or_card_number" class="w-full px-4 py-3 rounded-xl border border-slate-200 text-sm font-mono">
                        </div>
                    </div>
                @elseif($account_type === 'cash')
                    <p class="text-xs font-bold text-amber-600 uppercase tracking-wider mb-4">Cash / Wallet Details (Optional)</p>
                    <div class="space-y-1.5">
                        <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Wallet / Storage Location</label>
                        <input type="text" wire:model="meta.location" placeholder="e.g. Home Safe, Personal Wallet" class="w-full px-4 py-3 rounded-xl border border-slate-200 text-sm">
                    </div>
                @endif

                <div class="space-y-1.5 mt-5">
                    <label class="text-xs font-bold text-slate-500 uppercase tracking-wider ml-1">Remarks</label>
                    <textarea wire:model="remarks" rows="2" placeholder="Optional notes..."
                        class="w-full px-4 py-3 rounded-xl border border-slate-200 focus:ring-2 focus:ring-indigo-500 focus:border-transparent transition-all text-sm resize-none"></textarea>
                    @error('remarks') <span class="text-[10px] text-rose-500 font-bold ml-1">{{ $message }}</span> @enderror
                </div>
            </div>

            {{-- Actions --}}
            <div class="flex gap-3 pt-2">
                <button type="submit"
                    class="flex-1 py-3.5 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl font-bold transition-all shadow-lg shadow-indigo-100 text-sm">
                    {{ $isEdit ? 'Update Account' : 'Create Account' }}
                </button>
                <a href="/accounts"
                    class="px-6 py-3.5 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-xl font-bold transition-all text-sm text-center">
                    Cancel
                </a>
            </div>
        </form>
    </div>
</div>
