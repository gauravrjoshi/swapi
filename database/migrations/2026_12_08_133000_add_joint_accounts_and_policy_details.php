<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            if (!Schema::hasColumn('accounts', 'include_in_net_worth')) {
                $table->boolean('include_in_net_worth')->default(true)->after('account_type');
            }
            if (!Schema::hasColumn('accounts', 'meta')) {
                $table->json('meta')->nullable()->after('remarks');
            }
        });

        if (!Schema::hasTable('account_user')) {
            Schema::create('account_user', function (Blueprint $table) {
                $table->id();
                $table->foreignId('account_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['account_id', 'user_id']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('account_user');

        Schema::table('accounts', function (Blueprint $table) {
            $columns = array_filter(
                ['include_in_net_worth', 'meta'],
                fn ($col) => Schema::hasColumn('accounts', $col)
            );
            if (!empty($columns)) {
                $table->dropColumn($columns);
            }
        });
    }
};
