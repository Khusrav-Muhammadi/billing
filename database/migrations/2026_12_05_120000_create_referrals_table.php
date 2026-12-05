<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Пригласи друга»: клиент приглашает друга, после первой оплаты подключения
 * другом приглашающему зачисляется на баланс месячная сумма его услуг.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('referrals', function (Blueprint $table): void {
            $table->id();

            // Кто пригласил.
            $table->foreignId('inviter_client_id')->constrained('clients')->cascadeOnDelete();
            $table->foreignId('inviter_organization_id')->nullable()->constrained('organizations')->nullOnDelete();

            // Данные друга. По почте ищем друга при оплате, поэтому она уникальна.
            $table->string('friend_name');
            $table->string('friend_email')->unique();
            $table->string('friend_phone', 32)->nullable()->index();
            $table->string('friend_company')->nullable();
            $table->text('comment')->nullable();

            // invited → friend_paid → rewarded (или rejected).
            $table->string('status', 32)->default('invited')->index();

            // Оплата друга.
            $table->foreignId('friend_client_id')->nullable()->constrained('clients')->nullOnDelete();
            $table->foreignId('friend_commercial_offer_id')->nullable()->constrained('commercial_offers')->nullOnDelete();
            $table->dateTime('friend_paid_at')->nullable();

            // Бонус приглашающему.
            $table->foreignId('client_balance_id')->nullable()->constrained('client_balances')->nullOnDelete();
            $table->decimal('reward_sum', 20, 4)->nullable();
            $table->foreignId('reward_currency_id')->nullable()->constrained('currencies')->nullOnDelete();
            $table->dateTime('rewarded_at')->nullable();

            $table->string('source', 32)->nullable();
            $table->string('reject_reason')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('referrals');
    }
};
