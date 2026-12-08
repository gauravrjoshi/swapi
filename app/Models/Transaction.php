<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Traits\BelongsToUnid;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class Transaction extends Model implements HasMedia
{
    use \Illuminate\Database\Eloquent\Factories\HasFactory, BelongsToUnid, LogsActivity, InteractsWithMedia;


    protected $fillable = [
        'date',
        'time',
        'transaction_details',
        'other_transaction_details',
        'account',
        'amount',
        'ref_no',
        'order_id',
        'remarks',
        'tag',
        'tag_id',
        'exclude_from_stats',
        'is_reconciliation',
        'comment',
        'user_id',
        'type',
        'account_id',
        'from_account_id',
        'to_account_id',
        'description',
        'running_balance',
        'from_account_running_balance',
        'to_account_running_balance',
    ];

    protected $casts = [
        'date' => 'date:Y-m-d',
        'amount' => 'decimal:2',
        'running_balance' => 'decimal:2',
        'from_account_running_balance' => 'decimal:2',
        'to_account_running_balance' => 'decimal:2',
        'exclude_from_stats' => 'boolean',
        'is_reconciliation' => 'boolean',
    ];

    protected $appends = [
        'resolved_tag',
        'receipt_url',
    ];

    protected static function booted()
    {
        static::saving(function ($transaction) {
            // Only synchronize if tag_id or tag has changed or if it is a new record.
            if ($transaction->isDirty('tag_id') || $transaction->isDirty('tag') || !$transaction->exists) {
                $tagService = app(\App\Services\TagService::class);
                $userId = $transaction->user_id;

                if (!$userId) {
                    if ($transaction->account_id) {
                        $userId = \App\Models\Account::withTrashed()->find($transaction->account_id)?->user_id;
                    } elseif ($transaction->from_account_id) {
                        $userId = \App\Models\Account::withTrashed()->find($transaction->from_account_id)?->user_id;
                    }
                }

                if ($userId) {
                    if ($transaction->isDirty('tag_id') && $transaction->tag_id !== null) {
                        $tag = $tagService->resolveTag($userId, $transaction->tag_id);
                        $transaction->tag = $tag?->name;
                    } elseif ($transaction->isDirty('tag') || (!$transaction->exists && $transaction->tag_id === null)) {
                        if ($transaction->tag !== null && trim((string) $transaction->tag) !== '') {
                            $tag = $tagService->resolveTag($userId, null, $transaction->tag);
                            $transaction->tag_id = $tag?->id;
                        } else {
                            $transaction->tag_id = null;
                        }
                    } elseif ($transaction->isDirty('tag_id') && $transaction->tag_id === null && $transaction->exists) {
                        $transaction->tag = null;
                    }
                }
            }
        });
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function associatedTag()
    {
        return $this->belongsTo(Tag::class, 'tag_id');
    }

    public function splits()
    {
        return $this->hasMany(TransactionSplit::class)->orderBy('id');
    }

    public function isSplit(): bool
    {
        if ($this->relationLoaded('splits')) {
            return $this->splits->isNotEmpty();
        }

        return $this->splits()->exists();
    }

    public function getResolvedTagAttribute()
    {
        if ($this->tag_id === null) {
            return null;
        }
        $userId = $this->user_id;
        if (!$userId) {
            if ($this->account_id) {
                $userId = \App\Models\Account::withTrashed()->find($this->account_id)?->user_id;
            } elseif ($this->from_account_id) {
                $userId = \App\Models\Account::withTrashed()->find($this->from_account_id)?->user_id;
            }
        }
        if (!$userId) {
            return null;
        }
        return app(\App\Services\TagService::class)->resolveTag($userId, $this->tag_id);
    }

    public function getReceiptUrlAttribute()
    {
        if (!$this->hasMedia('receipt')) {
            return null;
        }
        return '/api/v1/transactions/' . $this->id . '/receipt';
    }

    public function mainAccount()
    {
        return $this->belongsTo(Account::class, 'account_id')->withTrashed();
    }

    public function fromAccount()
    {
        return $this->belongsTo(Account::class, 'from_account_id')->withTrashed();
    }

    public function toAccount()
    {
        return $this->belongsTo(Account::class, 'to_account_id')->withTrashed();
    }

    /**
     * Whether this row is one leg (debit or credit) of a linked cross-user transfer.
     */
    public function isLinkedTransferLeg(): bool
    {
        return in_array($this->type, ['credit', 'debit'], true)
            && !empty($this->from_account_id)
            && !empty($this->to_account_id)
            && !empty($this->ref_no);
    }

    /**
     * Find the paired sibling leg (debit <-> credit) of a linked cross-user transfer.
     */
    public function findTransferSibling(): ?self
    {
        if (!$this->isLinkedTransferLeg()) {
            return null;
        }

        $siblingType = $this->type === 'debit' ? 'credit' : 'debit';

        return static::where('ref_no', $this->ref_no)
            ->where('type', $siblingType)
            ->where('id', '!=', $this->id)
            ->first();
    }

    /**
     * Whether this row is the read-only received (credit) leg of a linked cross-user transfer.
     * Linked transfers must only be edited or deleted from the sender's debit leg.
     */
    public function isReceivedTransferLeg(): bool
    {
        return $this->type === 'credit' && $this->isLinkedTransferLeg();
    }

    /**
     * Check if a user can manage (edit/delete) this transaction.
     * A user can only manage transactions involving accounts they own (including joint accounts).
     * For linked cross-user transfers, only the sender's debit leg can be edited or deleted.
     */
    public function canBeManagedBy($user): bool
    {
        if (!$user) {
            return false;
        }

        if ($this->isReceivedTransferLeg()) {
            return false;
        }

        $userId = is_object($user) ? (int) $user->id : (int) $user;

        if ($this->type === 'transfer') {
            return ($this->fromAccount && $this->fromAccount->isOwnedBy($userId))
                || ($this->toAccount && $this->toAccount->isOwnedBy($userId));
        }

        if ($this->isLinkedTransferLeg()) {
            return $this->fromAccount && $this->fromAccount->isOwnedBy($userId);
        }

        return $this->mainAccount && $this->mainAccount->isOwnedBy($userId);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['*'])
            ->logOnlyDirty();
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('receipt')
            ->singleFile();
    }
}
