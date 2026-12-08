<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use App\Traits\BelongsToUnid;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, BelongsToUnid, HasRoles, LogsActivity;

    public function transactions()
    {
        return $this->hasMany(Transaction::class);
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'fcm_token',
        'is_admin',
        'unid',
        'profile_photo_path',
        // Device telemetry
        'app_version',
        'app_build',
        'platform',
        'os_version',
        'device_model',
        'device_last_seen',
    ];

    public function isAdmin(): bool
    {
        return (bool) $this->is_admin;
    }

    public function canViewAllTransactions(): bool
    {
        if ($this->isAdmin() || $this->hasRole(\App\Enums\RoleEnums::ADMIN->value, 'web')) {
            return true;
        }

        try {
            if ($this->hasPermissionTo(\App\Enums\PermissionEmnum::VIEW_ALL_TRANSACTIONS->value, 'web')) {
                return true;
            }

            if ($this->roles()->doesntExist()) {
                $memberRole = \Spatie\Permission\Models\Role::where('name', \App\Enums\RoleEnums::MEMBER->value)
                    ->where('guard_name', 'web')
                    ->first();

                return $memberRole
                    ? $memberRole->hasPermissionTo(\App\Enums\PermissionEmnum::VIEW_ALL_TRANSACTIONS->value, 'web')
                    : false;
            }
        } catch (\Spatie\Permission\Exceptions\PermissionDoesNotExist $e) {
            return false;
        }

        return false;
    }

    public function accounts()
    {
        return $this->hasMany(Account::class);
    }

    public function jointAccounts()
    {
        return $this->belongsToMany(Account::class, 'account_user')->withTimestamps();
    }

    public function tags()
    {
        return $this->hasMany(Tag::class);
    }

    public function databaseNotifications()
    {
        return $this->hasMany(DatabaseNotification::class, 'user_id');
    }
    // protected $guarded = [];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['*'])
            ->logOnlyDirty();
    }
}
