<?php

namespace App\Services;

use App\Models\Transaction;
use App\Enums\PermissionEmnum;
use Illuminate\Support\Collection;

class DashboardService
{
    protected $accountService;
    protected $tagService;

    public function __construct(AccountService $accountService, TagService $tagService)
    {
        $this->accountService = $accountService;
        $this->tagService = $tagService;
    }

    /**
     * Get all dashboard data for a specific user or workspace wide.
     *
     * @param int|null $userId
     * @param string|null $startDate
     * @param string|null $endDate
     * @return array
     */
    public function getDashboardData(?int $userId = null, ?string $startDate = null, ?string $endDate = null): array
    {
        $authUser = auth()->user();
        $workspaceWide = false;

        if ($authUser) {
            $hasPermission = $authUser->is_admin ||
                $authUser->hasRole('admin', 'web') ||
                $authUser->hasPermissionTo(PermissionEmnum::VIEW_ALL_DASHBOARDS->value, 'web');
            if ($hasPermission) {
                if ($userId === null) {
                    $workspaceWide = true;
                }
            } else {
                $userId = $authUser->id;
            }
        } else {
            if ($userId === null) {
                $workspaceWide = true;
            }
        }

        $accounts = $this->accountService->getAccounts($userId, $workspaceWide);

        $summary = $this->getFinancialSummary($userId, $startDate, $endDate, $accounts);
        $monthlySavings = $this->getSavingsMetrics($userId, $startDate, $endDate);
        $chartData = $this->getMonthlyChartData($userId, $startDate, $endDate);
        $expenseChart = $this->getExpenseChartData($userId, $startDate, $endDate);
        $budgets = $this->getBudgetsSummary($userId);

        return array_merge($summary, [
            'accounts' => $accounts,
            'monthlySavings' => $monthlySavings,
            'chartData' => $chartData,
            'expenseChart' => $expenseChart,
            'budgets' => $budgets,
        ]);
    }

    /**
     * Calculate financial summaries and aggregated balances.
     *
     * @param int|null $userId
     * @param string|null $startDate
     * @param string|null $endDate
     * @param Collection $accounts
     * @return array
     */
    protected function getFinancialSummary(?int $userId, ?string $startDate, ?string $endDate, Collection $accounts): array
    {
        $creditsQuery = Transaction::where('type', 'credit')->where('exclude_from_stats', false);
        $debitsQuery = Transaction::where('type', 'debit')->where('exclude_from_stats', false);

        if ($userId) {
            $creditsQuery->where('user_id', $userId);
            $debitsQuery->where('user_id', $userId);
        }

        if ($startDate) {
            $creditsQuery->where('date', '>=', $startDate);
            $debitsQuery->where('date', '>=', $startDate);
        }
        if ($endDate) {
            $creditsQuery->where('date', '<=', $endDate);
            $debitsQuery->where('date', '<=', $endDate);
        }

        $credits = (float) $creditsQuery->sum('amount');
        $debits = (float) $debitsQuery->sum('amount');
        $net = $credits - $debits;

        // Liquid / Wallet balance = salary + general + cash
        $totalSalary = (float) $accounts->where('account_type', 'salary')->sum('balance');
        $totalCash = (float) $accounts->where('account_type', 'cash')->sum('balance');
        $totalGeneralOnly = (float) $accounts->where('account_type', 'general')->sum('balance');
        $totalGeneral = $totalSalary + $totalGeneralOnly + $totalCash;

        $totalSavings = (float) $accounts->where('account_type', 'savings')->sum('balance');
        $totalInvestment = (float) $accounts->where('account_type', 'investment')->sum('balance');
        $totalInsurance = (float) $accounts->where('account_type', 'insurance')->sum('balance');

        // Total assets = non-liability accounts that count toward net worth
        // (Insurance / Policy accounts are excluded by default unless opted in)
        $totalLiabilities = (float) $accounts->where('account_type', 'liability')->sum('balance');
        $totalAssets = (float) $accounts
            ->filter(fn ($acc) => $acc->account_type !== 'liability' && $acc->countsInNetWorth())
            ->sum('balance');
        $netWorth = $totalAssets - $totalLiabilities;

        return [
            'totalCredits' => $credits,
            'totalDebits' => $debits,
            'netProfit' => $net,
            'totalGeneral' => $totalGeneral,
            'totalSalary' => $totalSalary,
            'totalCash' => $totalCash,
            'totalSavings' => $totalSavings,
            'totalInvestment' => $totalInvestment,
            'totalInsurance' => $totalInsurance,
            'totalAssets' => $totalAssets,
            'totalLiabilities' => $totalLiabilities,
            'netWorth' => $netWorth,
        ];
    }

    /**
     * Get period savings transfers.
     *
     * @param int|null $userId
     * @param string|null $startDate
     * @param string|null $endDate
     * @return float
     */
    protected function getSavingsMetrics(?int $userId, ?string $startDate, ?string $endDate): float
    {
        $savingsQuery = Transaction::where('type', 'transfer')
            ->where('tag', 'like', 'savings');

        if ($userId) {
            $savingsQuery->where('user_id', $userId);
        }

        if ($startDate) {
            $savingsQuery->where('date', '>=', $startDate);
        }
        if ($endDate) {
            $savingsQuery->where('date', '<=', $endDate);
        }

        return (float) $savingsQuery->sum('amount');
    }

    /**
     * Get monthly chart data for a selected period or default last 6 months.
     *
     * @param int|null $userId
     * @param string|null $startDate
     * @param string|null $endDate
     * @return array
     */
    protected function getMonthlyChartData(?int $userId, ?string $startDate = null, ?string $endDate = null): array
    {
        $chartData = [];
        $referenceEnd = $endDate ? \Carbon\Carbon::parse($endDate)->endOfMonth() : now()->endOfMonth();

        if ($startDate && $endDate) {
            $start = \Carbon\Carbon::parse($startDate)->startOfMonth();
            $diffMonths = (int) $start->diffInMonths($referenceEnd);
            // Show at least 6 months leading up to the selected end date, or the full range if longer (capped at 12)
            $monthsToShow = max(5, min($diffMonths, 11));
        } else {
            $monthsToShow = 5;
        }

        for ($i = $monthsToShow; $i >= 0; $i--) {
            $month = $referenceEnd->copy()->subMonthsNoOverflow($i);
            $monthStart = $month->copy()->startOfMonth();
            $monthEnd = $month->copy()->endOfMonth();

            $mSavingsQuery = Transaction::where('type', 'transfer')
                ->whereHas('toAccount', function ($q) {
                    $q->where('account_type', 'savings')
                        ->orWhere('is_savings', true);
                })
                ->whereBetween('date', [$monthStart, $monthEnd]);

            $mIncomeQuery = Transaction::where('type', 'credit')
                ->where('exclude_from_stats', false)
                ->where(function ($q) {
                    $q->whereNull('from_account_id')
                        ->orWhereNull('to_account_id');
                })
                ->whereBetween('date', [$monthStart, $monthEnd]);

            $mExpenseQuery = Transaction::where('type', 'debit')
                ->where('exclude_from_stats', false)
                ->where(function ($q) {
                    $q->whereNull('from_account_id')
                        ->orWhereNull('to_account_id');
                })
                ->whereBetween('date', [$monthStart, $monthEnd]);

            if ($userId) {
                $mSavingsQuery->where('user_id', $userId);
                $mIncomeQuery->where('user_id', $userId);
                $mExpenseQuery->where('user_id', $userId);
            }

            $chartData[] = [
                'label' => $month->format('M Y'),
                'income' => (float) $mIncomeQuery->sum('amount'),
                'expense' => (float) $mExpenseQuery->sum('amount'),
                'savings' => (float) $mSavingsQuery->sum('amount'),
            ];
        }

        return $chartData;
    }

    /**
     * Get aggregated debits/expenses grouped by tags.
     *
     * @param int|null $userId
     * @param string|null $startDate
     * @param string|null $endDate
     * @return array
     */
    protected function getExpenseChartData(?int $userId, ?string $startDate, ?string $endDate): array
    {
        $debitsPeriod = $this->getDebitTransactions($userId, $startDate, $endDate);

        $targetUserId = $userId ?: auth()->id();
        /** @var Collection $tags */
        $tags = $targetUserId ? $this->tagService->getTags($targetUserId) : collect();

        return $this->buildExpenseChartMap($debitsPeriod, $tags);
    }

    /**
     * Get debit transactions with optionally filtered date and user.
     *
     * @param int|null $userId
     * @param string|null $startDate
     * @param string|null $endDate
     * @return Collection
     */
    protected function getDebitTransactions(?int $userId, ?string $startDate, ?string $endDate): Collection
    {
        $debitsPeriodQuery = Transaction::with('splits')
            ->where('type', 'debit')
            ->where('exclude_from_stats', false)
            ->where(function ($q) {
                $q->whereNull('from_account_id')
                    ->orWhereNull('to_account_id');
            });

        if ($userId) {
            $debitsPeriodQuery->where('user_id', $userId);
        }

        if ($startDate) {
            $debitsPeriodQuery->where('date', '>=', $startDate);
        }
        if ($endDate) {
            $debitsPeriodQuery->where('date', '<=', $endDate);
        }

        return $debitsPeriodQuery->get();
    }

    /**
     * Construct expense chart data from debit transactions and tags (including split lines).
     *
     * @param Collection $debitsPeriod
     * @param Collection $tags
     * @return array
     */
    protected function buildExpenseChartMap(Collection $debitsPeriod, Collection $tags): array
    {
        /** @var array<string, string> $tagColorMap */
        $tagColorMap = $tags->pluck('color', 'name')->toArray();
        /** @var array<string, int|null> $tagIdMap */
        $tagIdMap = $tags->pluck('id', 'name')->toArray();

        $totalsByTag = [];
        foreach ($debitsPeriod as $tx) {
            if ($tx->relationLoaded('splits') && $tx->splits->isNotEmpty()) {
                foreach ($tx->splits as $split) {
                    $label = ($split->tag !== null && trim((string) $split->tag) !== '') ? $split->tag : 'Uncategorized';
                    $totalsByTag[$label] = ($totalsByTag[$label] ?? 0.0) + (float) $split->amount;
                }
            } else {
                $label = ($tx->tag !== null && trim((string) $tx->tag) !== '') ? $tx->tag : 'Uncategorized';
                $totalsByTag[$label] = ($totalsByTag[$label] ?? 0.0) + (float) $tx->amount;
            }
        }

        $expenseChartMap = [];
        foreach ($totalsByTag as $name => $amount) {
            if ((float) $amount == 0.0) {
                continue;
            }
            $expenseChartMap[$name] = [
                'label' => $name,
                'amount' => (float) $amount,
                'color' => $tagColorMap[$name] ?? '#94a3b8',
                'tag_id' => $tagIdMap[$name] ?? null,
            ];
        }

        return collect($expenseChartMap)
            ->sortBy(fn($item) => [-$item['amount'], $item['label']])
            ->values()
            ->toArray();
    }

    protected function getBudgetsSummary(?int $userId): array
    {
        $user = $userId ? \App\Models\User::find($userId) : auth()->user();
        if (!$user) {
            return [];
        }

        $budgets = \App\Models\Budget::whereIn('user_id', function ($query) use ($user) {
            $query->select('id')
                ->from('users')
                ->where('unid', $user->unid);
        })->get();

        $tags = $this->tagService->getTags($user->id);
        $tagColorMap = $tags->pluck('color', 'name')->all();

        $startOfMonth = now()->startOfMonth()->toDateString();
        $endOfMonth = now()->endOfMonth()->toDateString();

        $monthlyDebits = Transaction::with('splits')
            ->whereIn('user_id', function ($query) use ($user) {
                $query->select('id')
                    ->from('users')
                    ->where('unid', $user->unid);
            })
            ->where('type', 'debit')
            ->where('exclude_from_stats', false)
            ->whereBetween('date', [$startOfMonth, $endOfMonth])
            ->get(['id', 'amount', 'tag', 'tag_id']);

        foreach ($budgets as $b) {
            $budgetTagLower = mb_strtolower((string) $b->tag);
            $spent = 0.0;

            foreach ($monthlyDebits as $tx) {
                if ($tx->splits->isNotEmpty()) {
                    foreach ($tx->splits as $split) {
                        if (
                            mb_strtolower((string) $split->tag) === $budgetTagLower
                            || ($b->tag_id !== null && $split->tag_id !== null && (int) $split->tag_id === (int) $b->tag_id)
                        ) {
                            $spent += (float) $split->amount;
                        }
                    }
                } elseif (
                    mb_strtolower((string) $tx->tag) === $budgetTagLower
                    || ($b->tag_id !== null && $tx->tag_id !== null && (int) $tx->tag_id === (int) $b->tag_id)
                ) {
                    $spent += (float) $tx->amount;
                }
            }

            $b->spent = (float) $spent;
            $b->color = $tagColorMap[$b->tag] ?? '#6366f1';
        }

        return $budgets->toArray();
    }
}
