<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;

class TransactionService
{
    protected $accountService;
    protected $notificationService;

    public function __construct(AccountService $accountService, NotificationService $notificationService)
    {
        $this->accountService = $accountService;
        $this->notificationService = $notificationService;
    }
    /**
     * Create a new transaction and update account balances.
     *
     * @param array $data
     * @return Transaction
     */
    public function createTransaction(array $data): Transaction
    {
        return DB::transaction(function () use ($data) {
            $splits = is_array($data['splits'] ?? null) ? $data['splits'] : [];
            unset($data['splits']);

            // Fill defaults if missing
            $data['user_id'] = $data['user_id'] ?? Auth::id();
            $data['date'] = $data['date'] ?? now()->toDateString();
            $data['time'] = $data['time'] ?? now()->toTimeString();
            $data['transaction_details'] = $data['transaction_details'] ?? ($data['description'] ?? 'Transaction');

            if (empty($data['account_id']) && isset($data['account'])) {
                $data['account_id'] = $this->accountService->findByName($data['account'], $data['user_id'])?->id;
            }

            $isCrossUserTransfer = false;
            $fromAccount = null;
            $toAccount = null;

            if (isset($data['type']) && $data['type'] === 'transfer') {
                if (empty($data['from_account_id']) && isset($data['from_account'])) {
                    $data['from_account_id'] = $this->accountService->findByName($data['from_account'], $data['user_id'])?->id;
                }
                if (empty($data['to_account_id']) && isset($data['to_account'])) {
                    $data['to_account_id'] = $this->accountService->findByName($data['to_account'], $data['user_id'])?->id;
                }

                // If account_id is not set but from_account_id is, sync them
                if (empty($data['account_id']) && !empty($data['from_account_id'])) {
                    $data['account_id'] = $data['from_account_id'];
                }

                if (!empty($data['from_account_id']) && !empty($data['to_account_id'])) {
                    $fromAccount = Account::withTrashed()->with('holders')->find($data['from_account_id']);
                    $toAccount = Account::withTrashed()->with('holders')->find($data['to_account_id']);
                    if ($fromAccount && $toAccount && $this->isCrossUserTransfer($fromAccount, $toAccount)) {
                        $isCrossUserTransfer = true;
                    }
                }
            }

            if ($isCrossUserTransfer) {
                $refNo = $data['ref_no'] ?? ('trf_' . \Illuminate\Support\Str::random(16));
                $tagService = app(TagService::class);

                $tagName = isset($data['tag']) && trim((string) $data['tag']) !== ''
                    ? trim((string) $data['tag'])
                    : null;

                if ($tagName === null && !empty($data['tag_id'])) {
                    $tagName = $tagService->resolveTag($fromAccount->user_id, $data['tag_id'])?->name;
                }

                $recipientTagId = $tagName !== null
                    ? $tagService->resolveTag($toAccount->user_id, null, $tagName)?->id
                    : null;
                $senderTagId = $tagName !== null
                    ? ($data['tag_id'] ?? $tagService->resolveTag($fromAccount->user_id, null, $tagName)?->id)
                    : null;

                // 1. Create Sibling (Credit) Transaction for Recipient
                $siblingData = [
                    'date' => $data['date'],
                    'time' => $data['time'],
                    'type' => 'credit',
                    'account_id' => $toAccount->id,
                    'account' => $toAccount->name,
                    'from_account_id' => $fromAccount->id,
                    'to_account_id' => $toAccount->id,
                    'amount' => $data['amount'],
                    'ref_no' => $refNo,
                    'order_id' => $data['order_id'] ?? null,
                    'remarks' => $data['remarks'] ?? null,
                    'tag' => $tagName,
                    'tag_id' => $recipientTagId,
                    'comment' => $data['comment'] ?? null,
                    'user_id' => $toAccount->user_id,
                    'description' => $data['description'] ?? null,
                    'transaction_details' => $data['transaction_details'] ?? ("Transfer from " . ($fromAccount->user?->name ?? 'User')),
                    'other_transaction_details' => $fromAccount->name,
                ];

                $sibling = new Transaction($siblingData);
                $sibling->save();
                $sibling->running_balance = $this->updateBalance($toAccount->id, (float) $data['amount']);
                $sibling->save();
                $this->sendTransactionNotification($sibling, 'create');

                // 2. Create Primary (Debit) Transaction for Sender
                $primaryData = [
                    'date' => $data['date'],
                    'time' => $data['time'],
                    'type' => 'debit',
                    'account_id' => $fromAccount->id,
                    'account' => $fromAccount->name,
                    'from_account_id' => $fromAccount->id,
                    'to_account_id' => $toAccount->id,
                    'amount' => $data['amount'],
                    'ref_no' => $refNo,
                    'order_id' => $data['order_id'] ?? null,
                    'remarks' => $data['remarks'] ?? null,
                    'tag' => $tagName,
                    'tag_id' => $senderTagId,
                    'comment' => $data['comment'] ?? null,
                    'user_id' => $fromAccount->user_id,
                    'description' => $data['description'] ?? null,
                    'transaction_details' => $data['transaction_details'] ?? ("Transfer to " . ($toAccount->user?->name ?? 'User')),
                    'other_transaction_details' => $toAccount->name,
                ];

                $transaction = new Transaction($primaryData);
                $transaction->save();
                $transaction->running_balance = $this->updateBalance($fromAccount->id, -(float) $data['amount']);
                $transaction->save();
                $this->sendTransactionNotification($transaction, 'create');

                return $transaction;
            }

            if (!isset($data['account'])) {
                if (isset($data['account_id'])) {
                    $data['account'] = Account::withTrashed()->find($data['account_id'])?->name ?? 'Unknown';
                } elseif (isset($data['from_account_id'])) {
                    $data['account'] = Account::withTrashed()->find($data['from_account_id'])?->name ?? 'Unknown';
                } else {
                    $data['account'] = 'Generic';
                }
            }

            if (!empty($splits) && ($data['type'] ?? '') !== 'transfer') {
                $data['tag'] = null;
                $data['tag_id'] = null;
            }

            $transaction = new Transaction($data);
            $transaction->save();

            $type = $data['type'];
            $amount = (float) $data['amount'];

            switch ($type) {
                case 'credit':
                    $transaction->running_balance = $this->updateBalance($data['account_id'], $amount);
                    break;
                case 'debit':
                    $transaction->running_balance = $this->updateBalance($data['account_id'], -$amount);
                    break;
                case 'transfer':
                    $transaction->from_account_running_balance = $this->updateBalance($data['from_account_id'], -$amount);
                    $transaction->to_account_running_balance = $this->updateBalance($data['to_account_id'], $amount);
                    break;
            }

            $transaction->save();

            if (!empty($splits) && $type !== 'transfer') {
                $this->syncSplits($transaction, $splits, (int) $transaction->user_id);
                $transaction->load('splits');
            }

            // Send Push Notification
            $this->sendTransactionNotification($transaction);

            return $transaction;
        });
    }

    /**
     * A transfer is cross-user (split into 2 linked debit/credit rows) ONLY when the source
     * and destination accounts have no shared holders. If a user transfers between their own
     * personal account and a Joint Account they co-hold, it stays a single Transfer record.
     */
    protected function isCrossUserTransfer(Account $fromAccount, Account $toAccount): bool
    {
        $fromHolders = $fromAccount->getAllHolderIds();
        $toHolders = $toAccount->getAllHolderIds();

        return empty(array_intersect($fromHolders, $toHolders));
    }

    /**
     * Update account balance.
     *
     * @param int|null $accountId
     * @param float $amount
     * @return float|null
     */
    protected function updateBalance(?int $accountId, $amount): ?float
    {
        if (!$accountId || $amount === null) {
            return null;
        }

        $amount = (float) $amount;

        $account = Account::withTrashed()->find($accountId);
        if ($account) {
            // For Savings accounts: Positive amount increases balance (Credit), Negative decreases it (Debit).
            // For Liability accounts: Positive amount (Repayment/Credit) DECREASES the debt.
            //                        Negative amount (Borrowing/Debit) INCREASES the debt.
            if ($account->account_type === 'liability') {
                $account->balance -= $amount;
            } else {
                $account->balance += $amount;
            }
            $account->save();
            return $account->balance;
        }
        return null;
    }

    /**
     * Delete a transaction and reverse its impact on account balances.
     *
     * @param Transaction $transaction
     * @return void
     */
    public function deleteTransaction(Transaction $transaction): void
    {
        DB::transaction(function () use ($transaction) {
            // Sibling check for cross-user transfer (linked by ref_no)
            if (in_array($transaction->type, ['credit', 'debit']) && $transaction->from_account_id && $transaction->to_account_id && $transaction->ref_no) {
                $siblingType = $transaction->type === 'debit' ? 'credit' : 'debit';
                $sibling = Transaction::where('ref_no', $transaction->ref_no)
                    ->where('type', $siblingType)
                    ->where('id', '!=', $transaction->id)
                    ->first();

                if ($sibling) {
                    $this->reverseBalanceImpact($sibling);
                    $this->sendTransactionNotification($sibling, 'delete');
                    $sibling->delete();
                }
            }

            $this->reverseBalanceImpact($transaction);
            $this->sendTransactionNotification($transaction, 'delete');
            $transaction->delete();
        });
    }

    /**
     * Update an existing transaction.
     *
     * @param Transaction $transaction
     * @param array $data
     * @return Transaction
     */
    public function updateTransaction(Transaction $transaction, array $data): Transaction
    {
        return DB::transaction(function () use ($transaction, $data) {
            $hasSplits = array_key_exists('splits', $data);
            $splits = ($hasSplits && is_array($data['splits'])) ? $data['splits'] : [];
            unset($data['splits']);

            $wasLinkedTransfer = $transaction->isLinkedTransferLeg();
            $originalType = $transaction->type;
            $originalFromAccountId = $transaction->from_account_id;
            $originalToAccountId = $transaction->to_account_id;
            $originalAccountId = $transaction->account_id;

            $existingSibling = $wasLinkedTransfer ? $transaction->findTransferSibling() : null;

            // 1. Reverse old balance impacts on sibling (if any) and main transaction
            if ($existingSibling) {
                $this->reverseBalanceImpact($existingSibling);
            }
            $this->reverseBalanceImpact($transaction);

            // 2. Apply defaults & setup
            $data['user_id'] = $data['user_id'] ?? Auth::id() ?? $transaction->user_id;
            $data['date'] = $data['date'] ?? now()->toDateString();
            $data['time'] = $data['time'] ?? now()->toTimeString();
            $data['transaction_details'] = $data['transaction_details'] ?? ($data['description'] ?? 'Transaction');

            if (empty($data['account_id']) && isset($data['account'])) {
                $data['account_id'] = $this->accountService->findByName($data['account'], $data['user_id'])?->id;
            }

            if (isset($data['type']) && $data['type'] === 'transfer') {
                if (empty($data['from_account_id']) && isset($data['from_account'])) {
                    $data['from_account_id'] = $this->accountService->findByName($data['from_account'], $data['user_id'])?->id;
                }
                if (empty($data['to_account_id']) && isset($data['to_account'])) {
                    $data['to_account_id'] = $this->accountService->findByName($data['to_account'], $data['user_id'])?->id;
                }

                // If account_id is not set but from_account_id is, sync them
                if (empty($data['account_id']) && !empty($data['from_account_id'])) {
                    $data['account_id'] = $data['from_account_id'];
                }
            }

            // Determine if the updated state is a cross-user transfer.
            // If editing a linked transfer leg (debit or credit) without changing its type or account
            // (e.g., mobile API editing amount/description/tag on the received credit row), preserve the paired transfer.
            $isCrossUserTransfer = false;
            $fromAccount = null;
            $toAccount = null;

            $keptSameLegTypeAndAccount = $wasLinkedTransfer
                && (($data['type'] ?? $originalType) === $originalType)
                && (empty($data['account_id']) || (int) $data['account_id'] === (int) $originalAccountId);

            if ($keptSameLegTypeAndAccount) {
                $newType = 'transfer';
                $newFromAccountId = $data['from_account_id'] ?? $originalFromAccountId;
                $newToAccountId = $data['to_account_id'] ?? $originalToAccountId;
            } else {
                $wasTransfer = ($originalType === 'transfer' || $wasLinkedTransfer);
                $newType = $data['type'] ?? ($wasTransfer ? 'transfer' : $originalType);
                $newFromAccountId = $data['from_account_id'] ?? $originalFromAccountId;
                $newToAccountId = $data['to_account_id'] ?? $originalToAccountId;
            }

            if ($newType === 'transfer' && !empty($newFromAccountId) && !empty($newToAccountId)) {
                $fromAccount = Account::withTrashed()->with('holders')->find($newFromAccountId);
                $toAccount = Account::withTrashed()->with('holders')->find($newToAccountId);
                if ($fromAccount && $toAccount && $this->isCrossUserTransfer($fromAccount, $toAccount)) {
                    $isCrossUserTransfer = true;
                }
            }

            if ($isCrossUserTransfer) {
                $refNo = $data['ref_no'] ?? $transaction->ref_no ?? ('trf_' . \Illuminate\Support\Str::random(16));
                $amount = (float) ($data['amount'] ?? $transaction->amount);
                $date = $data['date'] ?? $transaction->date->toDateString();
                $time = $data['time'] ?? $transaction->time;
                $orderId = array_key_exists('order_id', $data) ? $data['order_id'] : $transaction->order_id;
                $remarks = array_key_exists('remarks', $data) ? $data['remarks'] : $transaction->remarks;
                $comment = array_key_exists('comment', $data) ? $data['comment'] : $transaction->comment;
                $description = array_key_exists('description', $data) ? $data['description'] : $transaction->description;
                $tagName = array_key_exists('tag', $data) ? $data['tag'] : $transaction->tag;

                $tagService = app(TagService::class);
                $debitTagId = ($tagName !== null && trim((string) $tagName) !== '')
                    ? $tagService->resolveTag($fromAccount->user_id, null, $tagName)?->id
                    : null;
                $creditTagId = ($tagName !== null && trim((string) $tagName) !== '')
                    ? $tagService->resolveTag($toAccount->user_id, null, $tagName)?->id
                    : null;

                $debitPayload = [
                    'date' => $date,
                    'time' => $time,
                    'type' => 'debit',
                    'account_id' => $fromAccount->id,
                    'account' => $fromAccount->name,
                    'from_account_id' => $fromAccount->id,
                    'to_account_id' => $toAccount->id,
                    'amount' => $amount,
                    'ref_no' => $refNo,
                    'order_id' => $orderId,
                    'remarks' => $remarks,
                    'tag' => $tagName,
                    'tag_id' => $debitTagId,
                    'comment' => $comment,
                    'user_id' => $fromAccount->user_id,
                    'description' => $description,
                    'transaction_details' => $data['transaction_details'] ?? ("Transfer to " . ($toAccount->user?->name ?? 'User')),
                    'other_transaction_details' => $toAccount->name,
                    'from_account_running_balance' => null,
                    'to_account_running_balance' => null,
                ];

                $creditPayload = [
                    'date' => $date,
                    'time' => $time,
                    'type' => 'credit',
                    'account_id' => $toAccount->id,
                    'account' => $toAccount->name,
                    'from_account_id' => $fromAccount->id,
                    'to_account_id' => $toAccount->id,
                    'amount' => $amount,
                    'ref_no' => $refNo,
                    'order_id' => $orderId,
                    'remarks' => $remarks,
                    'tag' => $tagName,
                    'tag_id' => $creditTagId,
                    'comment' => $comment,
                    'user_id' => $toAccount->user_id,
                    'description' => $description,
                    'transaction_details' => $data['transaction_details'] ?? ("Transfer from " . ($fromAccount->user?->name ?? 'User')),
                    'other_transaction_details' => $fromAccount->name,
                    'from_account_running_balance' => null,
                    'to_account_running_balance' => null,
                ];

                // Update each leg in-place to preserve IDs, ownership, and receipts regardless of which leg was edited
                if ($originalType === 'credit') {
                    // Edited from the recipient (credit) leg: keep $transaction as credit, update/create debit sibling
                    $transaction->update($creditPayload);
                    $transaction->running_balance = $this->updateBalance($toAccount->id, $amount);
                    $transaction->save();
                    $this->sendTransactionNotification($transaction, 'update');

                    if ($existingSibling) {
                        $existingSibling->update($debitPayload);
                        $existingSibling->running_balance = $this->updateBalance($fromAccount->id, -$amount);
                        $existingSibling->save();
                        $this->sendTransactionNotification($existingSibling, 'update');
                    } else {
                        $debitSibling = new Transaction($debitPayload);
                        $debitSibling->save();
                        $debitSibling->running_balance = $this->updateBalance($fromAccount->id, -$amount);
                        $debitSibling->save();
                        $this->sendTransactionNotification($debitSibling, 'create');
                    }
                } else {
                    // Edited from the sender (debit) leg or converted from a transfer: keep $transaction as debit, update/create credit sibling
                    $transaction->update($debitPayload);
                    $transaction->running_balance = $this->updateBalance($fromAccount->id, -$amount);
                    $transaction->save();
                    $this->sendTransactionNotification($transaction, 'update');

                    if ($existingSibling) {
                        $existingSibling->update($creditPayload);
                        $existingSibling->running_balance = $this->updateBalance($toAccount->id, $amount);
                        $existingSibling->save();
                        $this->sendTransactionNotification($existingSibling, 'update');
                    } else {
                        $creditSibling = new Transaction($creditPayload);
                        $creditSibling->save();
                        $creditSibling->running_balance = $this->updateBalance($toAccount->id, $amount);
                        $creditSibling->save();
                        $this->sendTransactionNotification($creditSibling, 'create');
                    }
                }

                return $transaction;
            }

            // No longer a cross-user transfer: remove old sibling if one existed
            if ($existingSibling) {
                $this->sendTransactionNotification($existingSibling, 'delete');
                $existingSibling->delete();
            }

            // Normal standard update flow (for self-transfer, credit, debit)
            $effectiveType = $data['type'] ?? $transaction->type;
            if ($hasSplits && !empty($splits) && $effectiveType !== 'transfer') {
                $data['tag'] = null;
                $data['tag_id'] = null;
            }

            if (isset($data['account_id'])) {
                $data['account'] = Account::withTrashed()->find($data['account_id'])?->name ?? 'Unknown';
            } elseif (isset($data['from_account_id'])) {
                $data['account'] = Account::withTrashed()->find($data['from_account_id'])?->name ?? 'Unknown';
            }

            $transaction->update($data);

            $type = $data['type'] ?? $transaction->type;
            $amount = (float) ($data['amount'] ?? $transaction->amount);
            $accountId = $data['account_id'] ?? $transaction->account_id;
            $fromAccountId = $data['from_account_id'] ?? $transaction->from_account_id;
            $toAccountId = $data['to_account_id'] ?? $transaction->to_account_id;

            switch ($type) {
                case 'credit':
                    $transaction->running_balance = $this->updateBalance($accountId, $amount);
                    $transaction->from_account_running_balance = null;
                    $transaction->to_account_running_balance = null;
                    break;
                case 'debit':
                    $transaction->running_balance = $this->updateBalance($accountId, -$amount);
                    $transaction->from_account_running_balance = null;
                    $transaction->to_account_running_balance = null;
                    break;
                case 'transfer':
                    $transaction->from_account_running_balance = $this->updateBalance($fromAccountId, -$amount);
                    $transaction->to_account_running_balance = $this->updateBalance($toAccountId, $amount);
                    $transaction->running_balance = null;
                    break;
            }

            $transaction->save();

            if ($type === 'transfer') {
                $transaction->splits()->delete();
            } elseif ($hasSplits) {
                $this->syncSplits($transaction, $splits, (int) $transaction->user_id);
            }
            $transaction->load('splits');

            $this->sendTransactionNotification($transaction, 'update');

            return $transaction;
        });
    }

    /**
     * Synchronize category split lines for a debit or credit transaction.
     */
    protected function syncSplits(Transaction $transaction, array $splits, int $userId): void
    {
        $transaction->splits()->delete();

        if (empty($splits)) {
            return;
        }

        $tagService = app(TagService::class);

        foreach ($splits as $split) {
            $splitAmount = round((float) ($split['amount'] ?? 0), 2);
            if ($splitAmount <= 0) {
                continue;
            }

            $tagName = isset($split['tag']) && trim((string) $split['tag']) !== ''
                ? trim((string) $split['tag'])
                : null;
            $tagId = isset($split['tag_id']) && $split['tag_id'] !== '' ? (int) $split['tag_id'] : null;

            if ($tagId !== null) {
                $resolved = $tagService->resolveTag($userId, $tagId);
                if ($resolved) {
                    $tagName = $resolved->name;
                    $tagId = $resolved->id;
                }
            } elseif ($tagName !== null) {
                $resolved = $tagService->resolveTag($userId, null, $tagName);
                if ($resolved) {
                    $tagName = $resolved->name;
                    $tagId = $resolved->id;
                }
            }

            $transaction->splits()->create([
                'tag' => $tagName,
                'tag_id' => $tagId,
                'amount' => $splitAmount,
                'note' => isset($split['note']) && trim((string) $split['note']) !== '' ? trim((string) $split['note']) : null,
            ]);
        }
    }

    /**
     * Reverse the impact of a transaction on account balances.
     *
     * @param Transaction $transaction
     * @return void
     */
    protected function reverseBalanceImpact(Transaction $transaction): void
    {
        $type = $transaction->type;
        $amount = (float) $transaction->amount;

        switch ($type) {
            case 'credit':
                $this->updateBalance($transaction->account_id, -$amount);
                break;
            case 'debit':
                $this->updateBalance($transaction->account_id, $amount);
                break;
            case 'transfer':
                $this->updateBalance($transaction->from_account_id, $amount);
                $this->updateBalance($transaction->to_account_id, -$amount);
                break;
        }
    }


    protected function applyFilters($query, int $userId, array $filters = [])
    {
        if (!empty($filters['search'])) {
            $query->where(function ($q) use ($filters) {
                $search = $filters['search'];
                $q->where('description', 'like', '%' . $search . '%')
                    ->orWhere('transaction_details', 'like', '%' . $search . '%')
                    ->orWhere('tag', 'like', '%' . $search . '%')
                    ->orWhereHas('splits', function ($sq) use ($search) {
                        $sq->where('tag', 'like', '%' . $search . '%')
                            ->orWhere('note', 'like', '%' . $search . '%');
                    });
            });
        }
        // Admins or roles granted 'view_all_transactions' can view all workspace (unid-scoped) transactions;
        // regular members see their own transactions plus transactions on any Joint Accounts they hold.
        $authUser = auth()->user();
        $canViewAllTransactions = $authUser ? $authUser->canViewAllTransactions() : false;

        if (!$canViewAllTransactions) {
            $effectiveUserId = (int) ($authUser ? $authUser->id : $userId);
            $accessibleAccountIds = Account::accessibleBy($effectiveUserId)->pluck('id')->all();

            $query->where(function ($q) use ($effectiveUserId, $accessibleAccountIds) {
                $q->where('user_id', $effectiveUserId);
                if (!empty($accessibleAccountIds)) {
                    $q->orWhereIn('account_id', $accessibleAccountIds)
                        ->orWhereIn('from_account_id', $accessibleAccountIds)
                        ->orWhereIn('to_account_id', $accessibleAccountIds);
                }
            });
        } elseif (!empty($filters['user_id'])) {
            $query->where('user_id', $filters['user_id']);
        }

        if (!empty($filters['type'])) {
            $types = is_array($filters['type'])
                ? array_values(array_filter(array_map('trim', $filters['type'])))
                : array_values(array_filter(array_map('trim', explode(',', (string) $filters['type']))));

            if (!empty($types)) {
                $query->where(function ($outer) use ($types) {
                    foreach ($types as $t) {
                        if ($t === 'transfer') {
                            $outer->orWhere(function ($q) {
                                $q->where('type', 'transfer')
                                    ->orWhere(function ($lq) {
                                        $lq->whereNotNull('from_account_id')
                                            ->whereNotNull('to_account_id');
                                    })
                                    ->orWhere('ref_no', 'like', 'trf_%');
                            });
                        } else {
                            $outer->orWhere('type', $t);
                        }
                    }
                });
            }
        }

        if (!empty($filters['account_id'])) {
            $accountIds = is_array($filters['account_id'])
                ? array_values(array_filter(array_map('intval', $filters['account_id'])))
                : array_values(array_filter(array_map('intval', explode(',', (string) $filters['account_id']))));

            if (!empty($accountIds)) {
                $query->where(function ($q) use ($accountIds) {
                    $q->whereIn('account_id', $accountIds)
                        ->orWhereIn('from_account_id', $accountIds)
                        ->orWhereIn('to_account_id', $accountIds);
                });
            }
        }

        if (!empty($filters['from_date'])) {
            $query->whereDate('date', '>=', $filters['from_date']);
        }

        if (!empty($filters['to_date'])) {
            $query->whereDate('date', '<=', $filters['to_date']);
        }

        if (!empty($filters['tag_id'])) {
            $rawTags = is_array($filters['tag_id'])
                ? $filters['tag_id']
                : explode('||', (string) $filters['tag_id']);
            $tags = array_values(array_filter(array_map(fn ($v) => trim((string) $v), $rawTags), fn ($v) => $v !== ''));

            if (!empty($tags)) {
                $numericTagIds = array_values(array_filter($tags, fn ($v) => is_numeric($v)));
                $tagNames = array_values(array_filter($tags, fn ($v) => !is_numeric($v)));

                $query->where(function ($q) use ($numericTagIds, $tagNames) {
                    if (!empty($numericTagIds)) {
                        $ids = array_map('intval', $numericTagIds);
                        $q->orWhereIn('tag_id', $ids)
                            ->orWhereHas('splits', fn ($sq) => $sq->whereIn('tag_id', $ids));
                    }
                    if (!empty($tagNames)) {
                        $q->orWhereIn('tag', $tagNames)
                            ->orWhereHas('splits', fn ($sq) => $sq->whereIn('tag', $tagNames));
                    }
                });
            }
        }

        return $query;
    }

    public function getTransactions(int $userId, array $filters = [], int $perPage = 10)
    {
        $query = Transaction::with(['mainAccount', 'fromAccount.user', 'fromAccount.holders', 'toAccount.user', 'toAccount.holders', 'user', 'media', 'splits'])
            ->orderBy('date', 'desc')
            ->orderBy('time', 'desc')
            ->orderBy('id', 'desc');

        $query = $this->applyFilters($query, $userId, $filters);

        return $query->paginate($perPage);
    }

    public function getTransactionSums(int $userId, array $filters = []): array
    {
        $query = Transaction::query();
        $query = $this->applyFilters($query, $userId, $filters);

        $sums = $query->groupBy('type')
            ->select('type', DB::raw('SUM(amount) as total'))
            ->get()
            ->pluck('total', 'type')
            ->toArray();

        return [
            'credit' => (float) ($sums['credit'] ?? 0.0),
            'debit' => (float) ($sums['debit'] ?? 0.0),
            'transfer' => (float) ($sums['transfer'] ?? 0.0),
        ];
    }
    /**
     * Send a push notification for a transaction.
     *
     * @param Transaction $transaction
     * @param string $action 'create', 'update', or 'delete'
     * @return void
     */
    protected function sendTransactionNotification(Transaction $transaction, string $action = 'create'): void
    {
        $owner = $transaction->user;
        if (!$owner) {
            return;
        }

        $type = ucfirst($transaction->type);
        $amount = number_format((float) $transaction->amount, 2);
        $currency = "₹";
        $ownerName = $owner->name ?? 'User';

        $title = "Transaction Alert: " . ucfirst($action);
        $body = "";

        if ($action === 'create') {
            switch ($transaction->type) {
                case 'credit':
                    $body = "Amount of {$currency}{$amount} has been credited to {$ownerName}'s account.";
                    break;
                case 'debit':
                    $body = "Amount of {$currency}{$amount} has been debited from {$ownerName}'s account.";
                    break;
                case 'transfer':
                    $body = "{$ownerName} transferred {$currency}{$amount} from {$transaction->account} to {$transaction->other_transaction_details}.";
                    break;
                default:
                    $body = "A new transaction of {$currency}{$amount} has been recorded for {$ownerName}.";
            }
        } elseif ($action === 'update') {
            $body = "A transaction of {$currency}{$amount} for {$ownerName} has been updated.";
        } elseif ($action === 'delete') {
            $body = "A transaction of {$currency}{$amount} for {$ownerName} has been deleted.";
        }

        $this->notificationService->broadcast($title, $body, [
            'transaction_id' => (string) $transaction->id,
            'type' => 'transaction',
            'action' => $action,
        ], [$owner->id]);

        if ($action === 'create' || $action === 'update') {
            $this->checkBudgetThresholds($transaction);
            $this->checkLowBalanceAlert($transaction);
        }
    }

    /**
     * Check budget thresholds and send FCM notifications if crossed.
     *
     * @param Transaction $transaction
     * @return void
     */
    protected function checkBudgetThresholds(Transaction $transaction): void
    {
        // Only run for debit (expense) transactions that have a category (tag)
        if ($transaction->type !== 'debit' || empty($transaction->tag)) {
            return;
        }

        $userId = $transaction->user_id;
        $tag = $transaction->tag;
        $tagId = $transaction->tag_id;

        $user = $transaction->user ?? User::find($userId);
        if (!$user) {
            return;
        }

        // Find a budget for this category under the family unid
        $budget = \App\Models\Budget::whereIn('user_id', function ($query) use ($user) {
                $query->select('id')
                    ->from('users')
                    ->where('unid', $user->unid);
            })
            ->where(function ($query) use ($tag, $tagId) {
                $query->where('tag', $tag);
                if ($tagId !== null) {
                    $query->orWhere('tag_id', $tagId);
                }
            })
            ->first();

        if (!$budget) {
            return;
        }

        $limit = (float) $budget->amount;
        if ($limit <= 0) {
            return;
        }

        // Parse transaction's date to check budget for that specific month
        $txDate = \Carbon\Carbon::parse($transaction->date);
        $startOfMonth = $txDate->copy()->startOfMonth()->toDateString();
        $endOfMonth = $txDate->copy()->endOfMonth()->toDateString();

        // Calculate total family spending in that month excluding this transaction
        $previousSpent = Transaction::query()
            ->whereIn('user_id', function ($query) use ($user) {
                $query->select('id')
                    ->from('users')
                    ->where('unid', $user->unid);
            })
            ->where('type', 'debit')
            ->where('id', '!=', $transaction->id)
            ->whereBetween('date', [$startOfMonth, $endOfMonth])
            ->where(function ($query) use ($tag, $tagId) {
                $query->where('tag', $tag);
                if ($tagId !== null) {
                    $query->orWhere('tag_id', $tagId);
                }
            })
            ->sum('amount');

        $previousSpent = (float) $previousSpent;
        $currentSpent = $previousSpent + (float) $transaction->amount;

        $currency = "₹";
        $formattedLimit = number_format($limit, 2);
        $formattedSpent = number_format($currentSpent, 2);

        // Check 100% threshold crossover
        if ($previousSpent < $limit && $currentSpent >= $limit) {
            $title = "Budget Exceeded: {$tag}";
            $body = "You have exceeded your {$tag} budget of {$currency}{$formattedLimit} (Spent: {$currency}{$formattedSpent}).";
            $this->notificationService->sendToUser($user, $title, $body, [
                'type' => 'budget_alert',
                'budget_id' => (string) $budget->id,
                'tag' => $tag,
            ]);
        }
        // Check 80% threshold crossover
        elseif ($previousSpent < ($limit * 0.8) && $currentSpent >= ($limit * 0.8)) {
            $title = "Budget Warning: {$tag}";
            $body = "You have spent 80% of your {$tag} budget (Spent: {$currency}{$formattedSpent} of {$currency}{$formattedLimit}).";
            $this->notificationService->sendToUser($user, $title, $body, [
                'type' => 'budget_alert',
                'budget_id' => (string) $budget->id,
                'tag' => $tag,
            ]);
        }
    }

    /**
     * Check account balance and trigger warning if it drops below threshold.
     */
    protected function checkLowBalanceAlert(Transaction $transaction): void
    {
        $userId = $transaction->user_id;
        $user = $transaction->user ?? User::find($userId);
        if (!$user) {
            return;
        }

        // Get notification settings
        $settings = \App\Models\UserNotificationSetting::firstOrCreate(
            ['user_id' => $userId],
            [
                'timezone' => 'Asia/Kolkata',
                'reminder_time' => '20:00:00',
                'enable_low_balance_alerts' => true,
                'low_balance_threshold' => 1000.00,
            ]
        );

        if (!$settings->enable_low_balance_alerts) {
            return;
        }

        $accountId = $transaction->account_id;
        if (!$accountId) {
            return;
        }

        $account = Account::find($accountId);
        if (!$account || $account->account_type === 'liability') {
            return;
        }

        $threshold = (float) $settings->low_balance_threshold;
        $currentBalance = (float) $account->balance;
        $amount = (float) $transaction->amount;

        // Calculate previous balance to verify crossover
        $previousBalance = $currentBalance;
        if ($transaction->type === 'debit') {
            $previousBalance = $currentBalance + $amount;
        } elseif ($transaction->type === 'transfer' && $transaction->from_account_id === $accountId) {
            $previousBalance = $currentBalance + $amount;
        } else {
            return; // Not a debit or outbound transfer on this account
        }

        if ($previousBalance >= $threshold && $currentBalance < $threshold) {
            $currency = "₹";
            $formattedThreshold = number_format($threshold, 2);
            $formattedBalance = number_format($currentBalance, 2);
            
            $title = "Low Balance Alert: {$account->name}";
            $body = "Your {$account->name} balance has dropped below {$currency}{$formattedThreshold}. Current balance: {$currency}{$formattedBalance}.";

            $this->notificationService->sendToUser($user, $title, $body, [
                'type' => 'low_balance_alerts',
                'account_id' => (string) $account->id,
                'balance' => (string) $currentBalance,
            ]);
        }
    }
}

