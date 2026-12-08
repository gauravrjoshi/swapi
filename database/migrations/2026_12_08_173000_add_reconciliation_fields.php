<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            if (!Schema::hasColumn('transactions', 'exclude_from_stats')) {
                $table->boolean('exclude_from_stats')->default(false)->after('tag_id');
            }
            if (!Schema::hasColumn('transactions', 'is_reconciliation')) {
                $table->boolean('is_reconciliation')->default(false)->after('exclude_from_stats');
            }
        });

        Schema::table('accounts', function (Blueprint $table) {
            if (!Schema::hasColumn('accounts', 'last_reconciled_at')) {
                $table->timestamp('last_reconciled_at')->nullable()->after('include_in_net_worth');
            }
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $drop = [];
            if (Schema::hasColumn('transactions', 'is_reconciliation')) {
                $drop[] = 'is_reconciliation';
            }
            if (Schema::hasColumn('transactions', 'exclude_from_stats')) {
                $drop[] = 'exclude_from_stats';
            }
            if (!empty($drop)) {
                $table->dropColumn($drop);
            }
        });

        Schema::table('accounts', function (Blueprint $table) {
            if (Schema::hasColumn('accounts', 'last_reconciled_at')) {
                $table->dropColumn('last_reconciled_at');
            }
        });
    }
};
