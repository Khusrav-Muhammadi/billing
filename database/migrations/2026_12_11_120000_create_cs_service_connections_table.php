<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Подключения доп. услуг по запросу Customer Success (POST /api/cs/v1/clients/{id}/service-connections).
 * Само подключение — обычное КП connection_extra_services с платежом и ссылкой (SiteOfferCheckoutService),
 * здесь только ключ идемпотентности, автор и комментарий. Когда КП оплачено, уходит вебхук service_connection.paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cs_service_connections', function (Blueprint $table) {
            $table->id();
            $table->string('idempotency_key', 191)->unique();
            $table->unsignedBigInteger('client_id')->index();
            $table->string('request_hash', 64);
            $table->unsignedBigInteger('commercial_offer_id')->unique();
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->string('payment_type', 10);
            $table->text('payment_url')->nullable();
            $table->text('comment')->nullable();
            $table->string('actor', 191)->nullable();
            $table->timestamps();

            $table->foreign('commercial_offer_id')->references('id')->on('commercial_offers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cs_service_connections');
    }
};
