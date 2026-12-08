<?php

use Illuminate\Support\Facades\Route;
use Barryvdh\DomPDF\Facade\Pdf;

//
Route::get('/', function () {
    if (auth()->check()) {
        return redirect('/dashboard');
    }
    return view('landing_page');
});

Route::middleware(['auth'])->group(function () {
    Route::get('/dashboard', function () {
        return view('dashboard_page');
    });

    Route::get('/transactions', function () {
        return view('all_transactions_page');
    });

    Route::get('/transactions/download', function (Illuminate\Http\Request $request) {
        $query = App\Models\Transaction::with(['mainAccount', 'fromAccount', 'toAccount', 'user', 'splits'])->latest();

        if ($request->search) {
            $query->where(function ($q) use ($request) {
                $q->where('description', 'like', '%' . $request->search . '%')
                    ->orWhere('transaction_details', 'like', '%' . $request->search . '%')
                    ->orWhere('tag', 'like', '%' . $request->search . '%')
                    ->orWhereHas('splits', function ($sq) use ($request) {
                        $sq->where('tag', 'like', '%' . $request->search . '%')
                            ->orWhere('note', 'like', '%' . $request->search . '%');
                    });
            });
        }

        if ($request->type) {
            $types = array_values(array_filter(array_map('trim', explode(',', (string) $request->type))));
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

        $canViewAllTransactions = auth()->user()->canViewAllTransactions();
        if (!$canViewAllTransactions) {
            $accessibleAccountIds = App\Models\Account::accessibleBy(auth()->id())->pluck('id')->all();
            $query->where(function ($q) use ($accessibleAccountIds) {
                $q->where('user_id', auth()->id());
                if (!empty($accessibleAccountIds)) {
                    $q->orWhereIn('account_id', $accessibleAccountIds)
                        ->orWhereIn('from_account_id', $accessibleAccountIds)
                        ->orWhereIn('to_account_id', $accessibleAccountIds);
                }
            });
        } elseif ($request->user) {
            $query->where('user_id', $request->user);
        }

        if ($request->account) {
            $accountIds = array_values(array_filter(array_map('intval', explode(',', (string) $request->account))));
            if (!empty($accountIds)) {
                $query->where(function ($q) use ($accountIds) {
                    $q->whereIn('account_id', $accountIds)
                        ->orWhereIn('from_account_id', $accountIds)
                        ->orWhereIn('to_account_id', $accountIds);
                });
            }
        }

        if ($request->tag) {
            $tags = array_values(array_filter(array_map('trim', explode('||', (string) $request->tag))));
            if (!empty($tags)) {
                $query->where(function ($q) use ($tags) {
                    $q->whereIn('tag', $tags)
                        ->orWhereHas('splits', fn ($sq) => $sq->whereIn('tag', $tags));
                });
            }
        }

        if ($request->from) {
            $query->whereDate('date', '>=', $request->from);
        }

        if ($request->to) {
            $query->whereDate('date', '<=', $request->to);
        }

        $transactions = $query->get();
        $filters = [
            'search' => $request->search,
            'type' => $request->type,
            'user' => $canViewAllTransactions ? $request->user : auth()->id(),
            'account' => $request->account,
            'from' => $request->from,
            'to' => $request->to,
        ];

        $pdf = Pdf::loadView('pdf.transactions', compact('transactions', 'filters'));
        return $pdf->download('transactions_report_' . now()->format('Ymd_His') . '.pdf');
    })->name('transactions.download');

    Route::get('/transactions/new', function () {
        return view('transaction_page');
    });

    Route::get('/transactions/{transaction}/edit', function (App\Models\Transaction $transaction) {
        if ($transaction->isReceivedTransferLeg()) {
            abort(403, 'Credited transfer entries are read-only. Please edit from the sender\'s debit transaction.');
        }
        if (!$transaction->canBeManagedBy(auth()->id())) {
            abort(403, 'You do not have permission to edit this transaction.');
        }

        return view('transaction_page', ['transaction' => $transaction]);
    });

    Route::get('/transactions/{transaction}/receipt', function (App\Models\Transaction $transaction) {
        if (
            !auth()->user()->canViewAllTransactions()
            && !$transaction->canBeManagedBy(auth()->id())
            && $transaction->user_id !== auth()->id()
        ) {
            abort(403);
        }

        $media = $transaction->getFirstMedia('receipt');
        if (!$media || !file_exists($media->getPath())) {
            abort(404);
        }

        return response()->file($media->getPath(), [
            'Content-Type' => $media->mime_type,
            'Cache-Control' => 'private, max-age=3600',
        ]);
    })->name('transactions.receipt');

    Route::get('/accounts', function () {
        return view('account_management_page');
    });

    Route::get('/accounts/new', function () {
        return view('account_form_page');
    });

    Route::get('/accounts/{account}/edit', function (App\Models\Account $account) {
        return view('account_edit_page', ['account' => $account]);
    });

    Route::get('/profile', function () {
        return view('profile_page');
    });

    Route::get('/tags', function () {
        return view('tag_management_page');
    });

    Route::get('/budgets', function () {
        return view('budget_management_page');
    });

    Route::get('/recurring', function () {
        return view('recurring_page');
    });

    Route::get('/subscriptions', function () {
        return redirect('/recurring?filterTab=subscription');
    });

    Route::get('/recurring-bills', function () {
        return redirect('/recurring?filterTab=bill');
    });

    Route::get('/notifications', function () {
        return view('notifications_page');
    });

    Route::get('/admin/users', function () {
        if (!auth()->user()->is_admin)
            abort(403);
        return view('user_management_page');
    });

    Route::get('/admin/roles', function () {
        if (!auth()->user()->is_admin)
            abort(403);
        return view('roles_permissions_page');
    });

    Route::get('/admin/impersonate/{user}', function (App\Models\User $user) {
        if (!auth()->user()->is_admin)
            abort(403);

        session(['impersonator_id' => auth()->id()]);
        auth()->login($user);

        return redirect('/dashboard')->with('success', "Now impersonating {$user->name}");
    })->name('impersonate');

    Route::get('/admin/stop-impersonating', function () {
        if (!session()->has('impersonator_id'))
            return redirect('/');

        $adminId = session('impersonator_id');
        session()->forget('impersonator_id');

        $admin = App\Models\User::findOrFail($adminId);
        auth()->login($admin);

        return redirect('/admin/users')->with('success', 'Welcome back, ' . $admin->name);
    })->name('stop-impersonating');
});

Route::get('/login', function () {
    return view('login_page');
})->name('login');

Route::post('/logout', function () {
    auth()->logout();
    request()->session()->invalidate();
    request()->session()->regenerateToken();
    return redirect('/login')->with('success', 'You have been logged out successfully.');
});
