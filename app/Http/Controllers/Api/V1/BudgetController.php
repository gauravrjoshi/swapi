<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Budget;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class BudgetController extends Controller
{
    /**
     * Display a listing of the budgets with current month's spent amount.
     */
    public function index(Request $request): JsonResponse
    {
        $budgets = Budget::with('user:id,name')->get();

        $startOfMonth = now()->startOfMonth()->toDateString();
        $endOfMonth = now()->endOfMonth()->toDateString();

        $monthlyDebits = Transaction::with('splits')
            ->where('type', 'debit')
            ->where('exclude_from_stats', false)
            ->whereBetween('date', [$startOfMonth, $endOfMonth])
            ->get(['id', 'amount', 'tag', 'tag_id']);

        foreach ($budgets as $budget) {
            $budget->spent = $this->calculateSpentForBudget($budget, $monthlyDebits);
        }

        return response()->json($budgets);
    }

    protected function calculateSpentForBudget(Budget $budget, $monthlyDebits): float
    {
        $budgetTagLower = mb_strtolower((string) $budget->tag);
        $spent = 0.0;

        foreach ($monthlyDebits as $tx) {
            if ($tx->splits->isNotEmpty()) {
                foreach ($tx->splits as $split) {
                    if (
                        mb_strtolower((string) $split->tag) === $budgetTagLower
                        || ($budget->tag_id !== null && $split->tag_id !== null && (int) $split->tag_id === (int) $budget->tag_id)
                    ) {
                        $spent += (float) $split->amount;
                    }
                }
            } elseif (
                mb_strtolower((string) $tx->tag) === $budgetTagLower
                || ($budget->tag_id !== null && $tx->tag_id !== null && (int) $tx->tag_id === (int) $budget->tag_id)
            ) {
                $spent += (float) $tx->amount;
            }
        }

        return (float) $spent;
    }

    /**
     * Store or update a budget (upsert behavior).
     */
    public function store(Request $request): JsonResponse
    {
        $userId = $request->user()->id;

        $validated = $request->validate([
            'tag' => 'required|string|max:255',
            'tag_id' => 'nullable|integer',
            'amount' => 'required|numeric|min:0.01',
        ]);

        // Find existing budget by tag or tag_id (scoped to family automatically)
        $budget = Budget::where(function ($query) use ($validated) {
                $query->where('tag', $validated['tag']);
                if (!empty($validated['tag_id'])) {
                    $query->orWhere('tag_id', $validated['tag_id']);
                }
            })
            ->first();

        if ($budget) {
            // Update existing budget limit
            $budget->update([
                'amount' => $validated['amount'],
                'tag_id' => $validated['tag_id'] ?? $budget->tag_id,
                'tag' => $validated['tag'], // Update name if it changed slightly
            ]);
        } else {
            // Create a new budget
            $budget = Budget::create([
                'user_id' => $userId,
                'tag_id' => $validated['tag_id'] ?? null,
                'tag' => $validated['tag'],
                'amount' => $validated['amount'],
            ]);
        }

        // Calculate and attach spent for the response
        $startOfMonth = now()->startOfMonth()->toDateString();
        $endOfMonth = now()->endOfMonth()->toDateString();

        $monthlyDebits = Transaction::with('splits')
            ->where('type', 'debit')
            ->where('exclude_from_stats', false)
            ->whereBetween('date', [$startOfMonth, $endOfMonth])
            ->get(['id', 'amount', 'tag', 'tag_id']);

        $budget->spent = $this->calculateSpentForBudget($budget, $monthlyDebits);
        $budget->load('user:id,name');

        return response()->json($budget, 201);
    }

    /**
     * Remove the specified budget limit.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $budget = Budget::findOrFail($id);
        $budget->delete();

        return response()->json(null, 204);
    }
}
