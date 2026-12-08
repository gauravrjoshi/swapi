@php
    $maskedNum = $account->account_number
        ? (strlen($account->account_number) > 4 ? '•••• ' . substr($account->account_number, -4) : $account->account_number)
        : null;
    $isLiability = $account->resolved_type === 'liability';
    $isInsurance = $account->resolved_type === 'insurance';
    $accMeta = is_array($account->meta) ? $account->meta : [];
    $txUrl = '/transactions?accountFilter=' . $account->id;
@endphp

<div wire:key="account-card-{{ $account->id }}"
    class="group bg-white rounded-2xl border border-slate-200/80 border-t-4 {{ $meta['borderTop'] }} p-4 hover:shadow-md hover:border-slate-300/90 transition-all flex flex-col justify-between gap-3">
    {{-- Top: Name, Type, Holders --}}
    <div class="space-y-1.5">
        <div class="flex items-start justify-between gap-2">
            <div class="min-w-0 flex-1">
                <a href="{{ $txUrl }}" class="text-sm font-black text-slate-900 hover:text-indigo-600 transition-colors block truncate" title="{{ $account->name }}">
                    {{ $account->name }}
                </a>
                <div class="flex flex-wrap items-center gap-1.5 text-[11px] text-slate-400 mt-0.5">
                    @if($isInsurance)
                        @if(!empty($accMeta['provider']))
                            <span class="font-semibold text-slate-600 truncate max-w-[140px]">{{ $accMeta['provider'] }}</span>
                        @endif
                        @if(!empty($accMeta['policy_number']))
                            @if(!empty($accMeta['provider']))<span>&bull;</span>@endif
                            <span class="font-mono text-slate-500">#{{ $accMeta['policy_number'] }}</span>
                        @endif
                    @elseif($account->resolved_type === 'investment')
                        @if(!empty($accMeta['provider']))
                            <span class="font-semibold text-slate-500">{{ $accMeta['provider'] }}</span>
                        @endif
                        @if(!empty($accMeta['folio_number']))
                            @if(!empty($accMeta['provider']))<span>&bull;</span>@endif
                            <span class="font-mono text-slate-500">{{ $accMeta['folio_number'] }}</span>
                        @endif
                    @elseif($isLiability)
                        @if(!empty($accMeta['lender']) || $account->bank_name)
                            <span class="font-semibold text-slate-500">{{ $accMeta['lender'] ?? $account->bank_name }}</span>
                        @endif
                        @if(!empty($accMeta['loan_or_card_number']))
                            <span>&bull;</span>
                            <span class="font-mono text-slate-500">{{ $accMeta['loan_or_card_number'] }}</span>
                        @endif
                        @if(!empty($accMeta['interest_rate']))
                            <span>&bull;</span>
                            <span class="text-slate-500">{{ $accMeta['interest_rate'] }}% APR</span>
                        @endif
                    @elseif($account->resolved_type === 'cash')
                        @if(!empty($accMeta['location']))
                            <span class="font-semibold text-slate-500">{{ $accMeta['location'] }}</span>
                        @else
                            <span class="text-slate-400">Cash / Wallet</span>
                        @endif
                    @else
                        @if($account->bank_name)
                            <span class="font-semibold text-slate-500 truncate max-w-[140px]">{{ $account->bank_name }}</span>
                        @endif
                        @if($maskedNum)
                            @if($account->bank_name)<span>&bull;</span>@endif
                            <span class="font-mono text-slate-500">{{ $maskedNum }}</span>
                        @endif
                    @endif
                </div>
            </div>

            {{-- Holder Badge --}}
            @if($account->is_joint)
                <span class="inline-flex items-center gap-1 px-2 py-0.5 bg-indigo-50 text-indigo-700 text-[10px] font-bold rounded-lg border border-indigo-200/70 shrink-0" title="Joint Account: {{ $account->holder_names }}">
                    <span class="px-1 rounded bg-indigo-600 text-white text-[8px] font-black uppercase">Joint</span>
                    <span class="max-w-[90px] truncate">{{ $account->holder_names }}</span>
                </span>
            @else
                <span class="px-2 py-0.5 bg-slate-100 text-slate-600 text-[10px] font-bold rounded-lg border border-slate-200/70 shrink-0 max-w-[90px] truncate">
                    {{ $account->holder_names }}
                </span>
            @endif
        </div>

        {{-- Optional Pill Row (Flat mode type pill, Insurance Not in Net Worth / Cover) --}}
        @if(!$grouped || ($isInsurance && (!$account->countsInNetWorth() || !empty($accMeta['sum_assured']) || !empty($accMeta['renewal_date']))))
            <div class="flex flex-wrap items-center gap-1.5 pt-0.5">
                @if(!$grouped)
                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-lg border text-[10px] font-bold {{ $meta['pill'] }}">
                        <span class="h-1.5 w-1.5 rounded-full {{ $meta['dot'] }}"></span>
                        {{ $meta['label'] }}
                    </span>
                @endif
                @if($isInsurance && !$account->countsInNetWorth())
                    <span class="px-1.5 py-0.5 rounded-md bg-slate-100 text-slate-500 text-[9px] font-bold uppercase tracking-wide">Not in Net Worth</span>
                @endif
                @if($isInsurance && !empty($accMeta['sum_assured']))
                    <span class="px-1.5 py-0.5 rounded-md bg-teal-50 text-teal-700 text-[10px] font-bold"
                        x-text="showBalances ? 'Cover: ₹{{ number_format((float) $accMeta['sum_assured'], 0) }}' : 'Cover: ₹ ••••'"></span>
                @endif
                @if($isInsurance && !empty($accMeta['renewal_date']))
                    <span class="text-[10px] font-semibold text-slate-500">Renews {{ \Carbon\Carbon::parse($accMeta['renewal_date'])->format('d M Y') }}</span>
                @endif
            </div>
        @endif
    </div>

    {{-- Middle: Hero Balance & Reconciled Status --}}
    <div class="py-1">
        @if($isInsurance && (float) $account->balance == 0 && !empty($accMeta['premium_amount']))
            <div class="text-xl font-black tabular-nums text-teal-700"
                x-text="showBalances ? '₹{{ number_format((float) $accMeta['premium_amount'], 0) }}' : '₹ ••••'"></div>
            <div class="text-[11px] font-semibold text-slate-400 capitalize mt-0.5">
                {{ str_replace('_', '-', $accMeta['premium_frequency'] ?? 'yearly') }} premium
            </div>
        @else
            <div class="text-xl font-black tabular-nums {{ $isLiability ? 'text-rose-600' : ($account->balance < 0 ? 'text-rose-600' : 'text-slate-900') }}"
                x-text="showBalances ? '{{ ($isLiability && $account->balance > 0) || $account->balance < 0 ? '-' : '' }}₹{{ number_format(abs($account->balance), 2) }}' : '₹ ••••'"></div>
            <div class="flex flex-wrap items-center justify-between gap-2 mt-1">
                <span class="text-[11px] font-semibold text-slate-400 tabular-nums"
                    x-text="showBalances ? '{{ $isInsurance ? 'Fund Value' : 'Init: ₹' . number_format($account->initial_balance ?? 0, 2) }}' : '{{ $isInsurance ? 'Fund Value' : 'Init: ₹ ••••' }}'"></span>
                @if($account->last_reconciled_at)
                    <span class="inline-flex items-center gap-1 text-[10px] font-bold text-teal-700 bg-teal-50 px-1.5 py-0.5 rounded-md border border-teal-200/60"
                        title="Last reconciled {{ $account->last_reconciled_at->format('d M Y, h:i A') }}">
                        <span class="h-1.5 w-1.5 rounded-full bg-teal-500"></span>
                        Reconciled {{ $account->last_reconciled_at->format('d M') }}
                    </span>
                @endif
            </div>
        @endif

        @if($account->remarks)
            <p class="text-[11px] text-slate-500 italic truncate mt-1.5" title="{{ $account->remarks }}">
                {{ $account->remarks }}
            </p>
        @endif
    </div>

    {{-- Bottom Footer: Txn count link & Quick Actions --}}
    <div class="pt-2.5 border-t border-slate-100 flex items-center justify-between gap-2">
        <a href="{{ $txUrl }}"
            class="inline-flex items-center gap-1 text-xs font-bold text-slate-500 hover:text-indigo-600 transition-colors">
            <span>{{ $account->tx_count }} {{ Str::plural('txn', $account->tx_count) }}</span>
            <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
            </svg>
        </a>

        <div class="inline-flex items-center gap-0.5">
            <button type="button" wire:click="openReconcile({{ $account->id }})"
                class="p-1.5 text-slate-400 hover:text-teal-600 hover:bg-teal-50 rounded-lg transition-all cursor-pointer"
                title="Reconcile balance & sync ledger">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
            </button>
            <button type="button" wire:click="shareAccount({{ $account->id }})"
                class="p-1.5 text-slate-400 hover:text-emerald-600 hover:bg-emerald-50 rounded-lg transition-all cursor-pointer"
                title="Share details">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor">
                    <path d="M15 8a3 3 0 10-2.977-2.63l-4.94 2.47a3 3 0 100 4.319l4.94 2.47a3 3 0 10.895-1.789l-4.94-2.47a3.027 3.027 0 000-.74l4.94-2.47C13.456 7.68 14.19 8 15 8z" />
                </svg>
            </button>
            <button type="button" wire:click="openEdit({{ $account->id }})"
                class="p-1.5 text-slate-400 hover:text-indigo-600 hover:bg-indigo-50 rounded-lg transition-all cursor-pointer"
                title="Edit account">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                </svg>
            </button>
            <button type="button" wire:click="confirmDelete({{ $account->id }})"
                class="p-1.5 text-slate-400 hover:text-rose-600 hover:bg-rose-50 rounded-lg transition-all cursor-pointer"
                title="Delete account">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                </svg>
            </button>
        </div>
    </div>
</div>
