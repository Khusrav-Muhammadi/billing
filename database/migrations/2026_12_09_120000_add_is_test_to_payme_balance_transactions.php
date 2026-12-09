<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Транзакции песочницы Payme (вызовы с тестовым ключом) отделяются от боевых:
     * PerformTransaction по ним не помечает КП оплаченным.
     */
    public function up(): void
    {
        Schema::table('payme_balance_transactions', function (Blueprint $table): void {
            if (!Schema::hasColumn('payme_balance_transactions', 'is_test')) {
                $table->boolean('is_test')->default(false)->after('state');
            }
        });
    }

    public function down(): void
    {
        Schema::table('payme_balance_transactions', function (Blueprint $table): void {
            if (Schema::hasColumn('payme_balance_transactions', 'is_test')) {
                $table->dropColumn('is_test');
            }
        });
    }
};
