<?php

namespace App\Services;

use App\Models\Budget;
use App\Models\Tag;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;

class TagService
{
    /**
     * System default tags.
     */
    private static array $defaultTags = [
        ['id' => -1, 'name' => 'Food & Drinks', 'color' => '#f87171'],
        ['id' => -2, 'name' => 'Shopping', 'color' => '#fb923c'],
        ['id' => -3, 'name' => 'Grocery', 'color' => '#fbbf24'],
        ['id' => -4, 'name' => 'Medical', 'color' => '#34d399'],
        ['id' => -5, 'name' => 'Entertainment', 'color' => '#60a5fa'],
        ['id' => -6, 'name' => 'Salary', 'color' => '#a78bfa'],
    ];

    /**
     * Get all default tags as virtual models.
     *
     * @param int|null $userId
     * @return Collection
     */
    public function getDefaultTags(?int $userId = null): Collection
    {
        $collection = new Collection();
        $targetUserId = $userId ?? Auth::id() ?? 0;
        $now = now()->toDateTimeString();
        foreach (self::$defaultTags as $tagData) {
            $tag = new Tag();
            $tagData['user_id'] = $targetUserId;
            $tagData['created_at'] = $now;
            $tagData['updated_at'] = $now;
            $tag->forceFill($tagData);
            $tag->exists = true;
            $collection->push($tag);
        }
        return $collection;
    }

    /**
     * Get all tags for a user with optional search.
     *
     * @param int $userId
     * @param string|null $search
     * @return Collection
     */
    public function getTags(int $userId, ?string $search = null): Collection
    {
        $query = Tag::query();

        if ($search) {
            $query->where('name', 'like', '%' . trim($search) . '%');
        }

        $userTags = $query->orderBy('name', 'asc')->get();

        $defaultTags = $this->getDefaultTags($userId);
        if ($search) {
            $searchTerm = trim(strtolower($search));
            $defaultTags = $defaultTags->filter(function ($tag) use ($searchTerm) {
                return str_contains(strtolower($tag->name), $searchTerm);
            });
        }

        $mergedTags = $userTags->concat($defaultTags);

        // Sort alphabetically by name
        $sorted = $mergedTags->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();

        return new Collection($sorted->all());
    }

    /**
     * Get a specific tag by ID and user ID.
     *
     * @param int $id
     * @param int $userId
     * @return Tag
     */
    public function getTagById(int $id, int $userId): Tag
    {
        if ($id < 0) {
            $defaultTag = $this->getDefaultTags($userId)->firstWhere('id', $id);
            if ($defaultTag) {
                return $defaultTag;
            }
        }

        $user = Auth::id() === $userId
            ? Auth::user()
            : \App\Models\User::withoutGlobalScopes()->find($userId);

        if ($user && $user->unid !== null) {
            return Tag::whereIn('user_id', function ($query) use ($user) {
                $query->select('id')
                    ->from('users')
                    ->where('unid', $user->unid);
            })->findOrFail($id);
        }

        return Tag::where('user_id', $userId)->findOrFail($id);
    }

    /**
     * Create a new tag.
     *
     * @param array $data
     * @return Tag
     */
    public function createTag(array $data): Tag
    {
        $data['user_id'] = $data['user_id'] ?? Auth::id();
        return Tag::create($data);
    }

    /**
     * Get all user IDs belonging to the same workspace (unid) as the given user.
     */
    protected function getWorkspaceUserIds(int $userId): array
    {
        $user = Auth::id() === $userId
            ? Auth::user()
            : User::withoutGlobalScopes()->find($userId);

        if ($user && $user->unid !== null) {
            return User::withoutGlobalScopes()
                ->where('unid', $user->unid)
                ->pluck('id')
                ->all();
        }

        return [$userId];
    }

    /**
     * Count how many workspace transactions and budgets currently use this tag.
     */
    public function getTagUsage(int $id, int $userId): array
    {
        $tag = $this->getTagById($id, $userId);
        $workspaceUserIds = $this->getWorkspaceUserIds($userId);

        $txCount = Transaction::withoutGlobalScopes()
            ->whereIn('user_id', $workspaceUserIds)
            ->where(function ($q) use ($tag) {
                $q->where('tag_id', $tag->id)
                    ->orWhere('tag', $tag->name)
                    ->orWhereHas('splits', function ($sq) use ($tag) {
                        $sq->where('tag_id', $tag->id)
                            ->orWhere('tag', $tag->name);
                    });
            })
            ->count();

        $budgetCount = Budget::withoutGlobalScopes()
            ->whereIn('user_id', $workspaceUserIds)
            ->where(function ($q) use ($tag) {
                $q->where('tag_id', $tag->id)
                    ->orWhere('tag', $tag->name);
            })
            ->count();

        return [
            'transactions' => $txCount,
            'budgets' => $budgetCount,
        ];
    }

    /**
     * Update an existing tag and sync its name across workspace transactions & budgets.
     *
     * @param int $id
     * @param int $userId
     * @param array $data
     * @return Tag
     */
    public function updateTag(int $id, int $userId, array $data): Tag
    {
        if ($id < 0) {
            abort(422, 'System tags cannot be modified.');
        }

        return DB::transaction(function () use ($id, $userId, $data) {
            $tag = $this->getTagById($id, $userId);
            $oldName = $tag->name;
            $tag->update($data);

            if (isset($data['name']) && $data['name'] !== $oldName) {
                $workspaceUserIds = $this->getWorkspaceUserIds($userId);

                Transaction::withoutGlobalScopes()
                    ->whereIn('user_id', $workspaceUserIds)
                    ->where(function ($q) use ($tag, $oldName) {
                        $q->where('tag_id', $tag->id)
                            ->orWhere('tag', $oldName);
                    })
                    ->update([
                        'tag' => $tag->name,
                        'tag_id' => $tag->id,
                    ]);

                \App\Models\TransactionSplit::whereIn('transaction_id', function ($query) use ($workspaceUserIds) {
                    $query->select('id')->from('transactions')->whereIn('user_id', $workspaceUserIds);
                })
                    ->where(function ($q) use ($tag, $oldName) {
                        $q->where('tag_id', $tag->id)
                            ->orWhere('tag', $oldName);
                    })
                    ->update([
                        'tag' => $tag->name,
                        'tag_id' => $tag->id,
                    ]);

                Budget::withoutGlobalScopes()
                    ->whereIn('user_id', $workspaceUserIds)
                    ->where(function ($q) use ($tag, $oldName) {
                        $q->where('tag_id', $tag->id)
                            ->orWhere('tag', $oldName);
                    })
                    ->update([
                        'tag' => $tag->name,
                        'tag_id' => $tag->id,
                    ]);
            }

            return $tag;
        });
    }

    /**
     * Delete a tag, optionally reassigning linked transactions & budgets to another category.
     *
     * @param int $id
     * @param int $userId
     * @param string|null $reassignToTagName
     * @return bool|null
     */
    public function deleteTag(int $id, int $userId, ?string $reassignToTagName = null): ?bool
    {
        if ($id < 0) {
            abort(422, 'System tags cannot be deleted.');
        }

        return DB::transaction(function () use ($id, $userId, $reassignToTagName) {
            $tag = $this->getTagById($id, $userId);
            $workspaceUserIds = $this->getWorkspaceUserIds($userId);

            if ($reassignToTagName !== null && trim($reassignToTagName) !== '') {
                $target = $this->resolveTag($userId, null, $reassignToTagName);

                if ($target && (int) $target->id !== (int) $tag->id) {
                    Transaction::withoutGlobalScopes()
                        ->whereIn('user_id', $workspaceUserIds)
                        ->where(function ($q) use ($tag) {
                            $q->where('tag_id', $tag->id)
                                ->orWhere('tag', $tag->name);
                        })
                        ->update([
                            'tag' => $target->name,
                            'tag_id' => $target->id,
                        ]);

                    \App\Models\TransactionSplit::whereIn('transaction_id', function ($query) use ($workspaceUserIds) {
                        $query->select('id')->from('transactions')->whereIn('user_id', $workspaceUserIds);
                    })
                        ->where(function ($q) use ($tag) {
                            $q->where('tag_id', $tag->id)
                                ->orWhere('tag', $tag->name);
                        })
                        ->update([
                            'tag' => $target->name,
                            'tag_id' => $target->id,
                        ]);

                    $targetBudgetExists = Budget::withoutGlobalScopes()
                        ->whereIn('user_id', $workspaceUserIds)
                        ->where(function ($q) use ($target) {
                            $q->where('tag_id', $target->id)
                                ->orWhere('tag', $target->name);
                        })
                        ->exists();

                    $oldBudgetsQuery = Budget::withoutGlobalScopes()
                        ->whereIn('user_id', $workspaceUserIds)
                        ->where(function ($q) use ($tag) {
                            $q->where('tag_id', $tag->id)
                                ->orWhere('tag', $tag->name);
                        });

                    if ($targetBudgetExists) {
                        $oldBudgetsQuery->delete();
                    } else {
                        $oldBudgetsQuery->update([
                            'tag' => $target->name,
                            'tag_id' => $target->id,
                        ]);
                    }
                }
            } else {
                // Keep historical text label, clear stale tag_id reference
                Transaction::withoutGlobalScopes()
                    ->whereIn('user_id', $workspaceUserIds)
                    ->where('tag_id', $tag->id)
                    ->update(['tag_id' => null]);

                \App\Models\TransactionSplit::whereIn('transaction_id', function ($query) use ($workspaceUserIds) {
                    $query->select('id')->from('transactions')->whereIn('user_id', $workspaceUserIds);
                })
                    ->where('tag_id', $tag->id)
                    ->update(['tag_id' => null]);

                Budget::withoutGlobalScopes()
                    ->whereIn('user_id', $workspaceUserIds)
                    ->where('tag_id', $tag->id)
                    ->update(['tag_id' => null]);
            }

            return $tag->delete();
        });
    }

    /**
     * Get the validation rules for tag name.
     *
     * @param \App\Models\User|mixed $user
     * @param int|null $ignoreId
     * @return array
     */
    public function getNameRules($user, ?int $ignoreId = null): array
    {
        $uniqueRule = Rule::unique('tags', 'name')
            ->where(fn($q) => $q->whereIn('user_id', function ($query) use ($user) {
                $query->select('id')
                    ->from('users')
                    ->where('unid', $user->unid);
            }));

        if ($ignoreId) {
            $uniqueRule->ignore($ignoreId);
        }

        $defaultNames = $this->getDefaultTags()->pluck('name')->all();

        return [
            'required',
            'string',
            'max:50',
            $uniqueRule,
            function ($attribute, $value, $fail) use ($defaultNames) {
                if (in_array(strtolower(trim($value)), array_map('strtolower', $defaultNames))) {
                    $fail('The ' . $attribute . ' cannot be a system/default tag name.');
                }
            }
        ];
    }

    /**
     * Get the validation rules for tag color.
     *
     * @return string
     */
    public function getColorRules(): string
    {
        return 'required|string|max:7';
    }

    /**
     * Resolve a tag (either default or custom) by ID or name for a given user.
     *
     * @param int $userId
     * @param int|null $tagId
     * @param string|null $tagName
     * @return Tag|null
     */
    public function resolveTag(int $userId, $tagId = null, $tagName = null): ?Tag
    {
        $tags = $this->getTags($userId);
        if ($tagId !== null) {
            return $tags->firstWhere('id', (int) $tagId);
        }
        if ($tagName !== null && trim($tagName) !== '') {
            $nameLower = strtolower(trim($tagName));
            return $tags->first(function ($t) use ($nameLower) {
                return strtolower(trim($t->name)) === $nameLower;
            });
        }
        return null;
    }
}
