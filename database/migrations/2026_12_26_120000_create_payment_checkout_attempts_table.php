<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Попытки оплаты картой. Ссылка Octo живёт 15 минут, а после отказа банка мертва сразу, поэтому у одного платежа
 * может быть несколько ссылок. Храним каждую: по ней вебхук находит платёж и сверяет сумму и валюту.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_checkout_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('payments')->cascadeOnDelete();
            $table->string('provider', 32);
            $table->string('shop_transaction_id', 64);
            $table->string('provider_payment_id', 191)->nullable()->index();
            $table->text('url')->nullable();
            $table->decimal('amount', 20, 4);
            $table->string('currency', 10);
            $table->string('status', 32)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'shop_transaction_id'], 'payment_checkout_attempts_shop_tx_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_checkout_attempts');
    }
};
