<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Счета на продление, выставленные по запросу Customer Success (POST /api/cs/v1/clients/{id}/renewal-invoices).
 * idempotency_key: повтор с тем же ключом отдаёт тот же счёт и не шлёт второе письмо.
 * commercial_offer_id: КП, через которое реально проходит оплата (Payme, Click, подтверждение вручную);
 * когда КП оплачено, счёт переводится в success и уходит вебхук invoice.paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cs_renewal_requests', function (Blueprint $table) {
            $table->id();
            $table->string('idempotency_key', 191)->unique();
            $table->unsignedBigInteger('client_id');
            $table->string('request_hash', 64);
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedBigInteger('commercial_offer_id')->nullable()->index();
            $table->string('payment_method', 10);
            $table->text('payment_url')->nullable();
            $table->string('emailed_to')->nullable();
            $table->string('email_status', 10);
            $table->string('actor', 191)->nullable();
            $table->timestamps();

            $table->foreign('invoice_id')->references('id')->on('invoices')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cs_renewal_requests');
    }
};
