<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Traits\BelongsToUnid;

class Account extends Model
{
    use HasFactory, BelongsToUnid, SoftDeletes;

    public const TYPES = [
        'salary',
        'general',
        'savings',
        'cash',
        'investment',
        'liability',
        'insurance',
    ];

    public const BANK_TYPES = ['salary', 'general', 'savings'];
    public const LIQUID_TYPES = ['salary', 'general', 'cash'];
    public const WEALTH_TYPES = ['savings', 'investment'];

    protected $fillable = [
        'name',
        'balance',
        'initial_balance',
        'is_savings',
        'user_id',
        'bank_name',
        'account_holder_name',
        'account_number',
        'ifsc_code',
        'branch_address',
        'remarks',
        'account_type',
        'include_in_net_worth',
        'last_reconciled_at',
        'meta',
    ];

    protected $casts = [
        'include_in_net_worth' => 'boolean',
        'last_reconciled_at' => 'datetime',
        'meta' => 'array',
    ];

    protected $appends = ['user_name', 'is_joint', 'holder_names'];

    public function getUserNameAttribute()
    {
        return $this->user?->name;
    }

    public function isSalary(): bool
    {
        return $this->account_type === 'salary';
    }

    public function isGeneral(): bool
    {
        return $this->account_type === 'general';
    }

    public function isSavings(): bool
    {
        return $this->account_type === 'savings';
    }

    public function isCash(): bool
    {
        return $this->account_type === 'cash';
    }

    public function isInvestment(): bool
    {
        return $this->account_type === 'investment';
    }

    public function isLiability(): bool
    {
        return $this->account_type === 'liability';
    }

    public function isInsurance(): bool
    {
        return $this->account_type === 'insurance';
    }

    public function isBankType(): bool
    {
        return in_array($this->account_type, self::BANK_TYPES, true);
    }

    public function isAsset(): bool
    {
        return !$this->isLiability();
    }

    public function countsInNetWorth(): bool
    {
        if ($this->isInsurance()) {
            return (bool) $this->include_in_net_worth;
        }

        return $this->include_in_net_worth !== false;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function holders()
    {
        return $this->belongsToMany(User::class, 'account_user')->withTimestamps();
    }

    public function getAllHolderIds(): array
    {
        $ids = [];
        if ($this->user_id) {
            $ids[] = (int) $this->user_id;
        }

        if ($this->exists) {
            $holderIds = $this->relationLoaded('holders')
                ? $this->holders->pluck('id')->all()
                : $this->holders()->pluck('users.id')->all();

            foreach ($holderIds as $hid) {
                $ids[] = (int) $hid;
            }
        }

        return array_values(array_unique(array_filter($ids)));
    }

    public function allHolders(): \Illuminate\Support\Collection
    {
        $users = collect();
        if ($this->user) {
            $users->push($this->user);
        }

        if ($this->exists) {
            $holders = $this->relationLoaded('holders')
                ? $this->holders
                : $this->holders()->get();
            $users = $users->concat($holders);
        }

        return $users->unique('id')->values();
    }

    public function isOwnedBy($user): bool
    {
        if (!$user) {
            return false;
        }

        $userId = is_object($user) ? (int) $user->id : (int) $user;
        if ((int) $this->user_id === $userId) {
            return true;
        }

        if (!$this->exists) {
            return false;
        }

        if ($this->relationLoaded('holders')) {
            return $this->holders->contains(fn ($holder) => (int) $holder->id === $userId);
        }

        return $this->holders()->where('users.id', $userId)->exists();
    }

    public function isJoint(): bool
    {
        return count($this->getAllHolderIds()) > 1;
    }

    public function getIsJointAttribute(): bool
    {
        return $this->isJoint();
    }

    public function getHolderNamesAttribute(): string
    {
        $names = $this->allHolders()
            ->map(fn ($u) => strtok((string) $u->name, ' '))
            ->filter()
            ->values();

        if ($names->isEmpty()) {
            return 'System';
        }

        if ($names->count() === 2) {
            return $names[0] . ' & ' . $names[1];
        }

        return $names->implode(', ');
    }

    public function scopeAccessibleBy($query, int $userId)
    {
        return $query->where(function ($q) use ($userId) {
            $q->where('accounts.user_id', $userId)
                ->orWhereHas('holders', fn ($hq) => $hq->where('users.id', $userId));
        });
    }

    public function transactions()
    {
        return $this->hasMany(Transaction::class, 'account_id')
            ->orWhere('from_account_id', $this->id)
            ->orWhere('to_account_id', $this->id);
    }
}
