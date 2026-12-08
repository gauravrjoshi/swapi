<?php

namespace App\Services;

use App\Models\Account;
use Illuminate\Support\Collection;

class AccountService
{
    protected $notificationService;

    public function __construct(NotificationService $notificationService)
    {
        $this->notificationService = $notificationService;
    }

    /**
     * Get all accounts for a user.
     *
     * @param int|null $userId
     * @param bool $workspaceWide
     * @return Collection
     */
    public function getAccounts(?int $userId = null, bool $workspaceWide = false): Collection
    {
        $query = Account::with(['user', 'holders'])
            ->orderBy('account_type', 'asc')
            ->orderBy('name', 'asc');

        if (!$workspaceWide) {
            $userId = $userId ?? auth()->id();
            if ($userId) {
                $query->accessibleBy((int) $userId);
            }
        }

        return $query->get();
    }

    /**
     * Create a new account.
     *
     * @param array $data
     * @return Account
     */
    public function createAccount(array $data): Account
    {
        $holderIds = $this->normalizeHolderIds($data['holder_ids'] ?? null);
        unset($data['holder_ids']);

        $data['user_id'] = $data['user_id'] ?? auth()->id();

        if (!empty($holderIds) && !in_array((int) $data['user_id'], $holderIds, true)) {
            $data['user_id'] = $holderIds[0];
        }

        if (isset($data['account_type'])) {
            $data['is_savings'] = ($data['account_type'] === 'savings');
        } elseif (isset($data['is_savings'])) {
            $data['account_type'] = $data['is_savings'] ? 'savings' : 'general';
        } else {
            $data['account_type'] = 'general';
            $data['is_savings'] = false;
        }

        if (!array_key_exists('include_in_net_worth', $data) || $data['include_in_net_worth'] === null) {
            $data['include_in_net_worth'] = ($data['account_type'] !== 'insurance');
        }

        if (!isset($data['balance']) && isset($data['initial_balance'])) {
            $data['balance'] = $data['initial_balance'];
        }

        if (isset($data['balance']) && !isset($data['initial_balance'])) {
            $data['initial_balance'] = $data['balance'];
        }

        $account = Account::create($data);

        $syncIds = !empty($holderIds)
            ? $holderIds
            : ($account->user_id ? [(int) $account->user_id] : []);
        if (!empty($syncIds)) {
            $account->holders()->sync($syncIds);
        }

        $account->load(['user', 'holders']);
        $this->sendAccountNotification($account, 'created');
        return $account;
    }

    /**
     * Update an account.
     *
     * @param Account $account
     * @param array $data
     * @return Account
     */
    public function updateAccount(Account $account, array $data): Account
    {
        $hasHolderIds = array_key_exists('holder_ids', $data);
        $holderIds = $hasHolderIds ? $this->normalizeHolderIds($data['holder_ids']) : null;
        unset($data['holder_ids']);

        if ($hasHolderIds && !empty($holderIds) && !in_array((int) $account->user_id, $holderIds, true)) {
            $data['user_id'] = $holderIds[0];
        }

        if (isset($data['account_type'])) {
            $data['is_savings'] = ($data['account_type'] === 'savings');
        } elseif (isset($data['is_savings'])) {
            $data['account_type'] = $data['is_savings'] ? 'savings' : 'general';
        }

        $account->update($data);

        if ($hasHolderIds) {
            $syncIds = !empty($holderIds)
                ? $holderIds
                : ($account->user_id ? [(int) $account->user_id] : []);
            $account->holders()->sync($syncIds);
        }

        $account->load(['user', 'holders']);
        $this->sendAccountNotification($account, 'updated');
        return $account;
    }

    /**
     * Normalize holder IDs to valid users in the active workspace.
     */
    protected function normalizeHolderIds($holderIds): array
    {
        if (!is_array($holderIds)) {
            return [];
        }

        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $holderIds))));
        if (empty($cleanIds)) {
            return [];
        }

        return \App\Models\User::whereIn('id', $cleanIds)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Delete an account.
     *
     * @param Account $account
     * @return bool
     */
    public function deleteAccount(Account $account): bool
    {
        $this->sendAccountNotification($account, 'deleted');
        return $account->delete();
    }

    /**
     * Find an account by name for a specific user.
     *
     * @param string $name
     * @param int $userId
     * @return Account|null
     */
    public function findByName(string $name, int $userId): ?Account
    {
        return Account::where('name', 'like', trim($name))
            ->accessibleBy($userId)
            ->first();
    }

    /**
     * Send a notification for account actions.
     *
     * @param Account $account
     * @param string $action
     * @return void
     */
    protected function sendAccountNotification(Account $account, string $action): void
    {
        $holderNames = $account->holder_names ?: ($account->user->name ?? 'User');

        $title = "Account Alert: " . ucfirst($action);
        $body = "Account '{$account->name}' has been {$action} for {$holderNames}.";

        $this->notificationService->broadcast($title, $body, [
            'account_id' => (string) $account->id,
            'type' => 'account',
            'action' => $action
        ], $account->getAllHolderIds());
    }
}
