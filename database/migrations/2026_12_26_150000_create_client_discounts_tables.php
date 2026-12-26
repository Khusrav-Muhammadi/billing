<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Документ «Скидка клиенту»: виртуальные деньги или процент. Не редактируется, остаток можно только отменить.
        Schema::create('client_discounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id')->index();
            $table->string('type', 16); // amount | percent
            $table->decimal('amount', 20, 4)->nullable();
            $table->unsignedBigInteger('currency_id')->nullable(); // валюта виртуальных денег: из страны клиента
            $table->decimal('percent', 7, 4)->nullable();
            $table->boolean('is_reusable')->default(false); // процент действует на все оплаты, а не на одну
            $table->date('starts_on');
            $table->date('expires_on')->nullable();
            $table->string('comment', 1000)->nullable();
            $table->unsignedBigInteger('author_id')->nullable();
            $table->timestamp('canceled_at')->nullable();
            $table->unsignedBigInteger('canceled_by')->nullable();
            $table->timestamps();
        });

        // Списания по документу. Остаток считаем отсюда: удалили неоплаченное КП — строка ушла, скидка вернулась.
        Schema::create('client_discount_usages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_discount_id')->constrained('client_discounts');
            $table->unsignedBigInteger('organization_id')->index();
            $table->unsignedBigInteger('commercial_offer_id')->index();
            $table->string('status', 16); // reserved | used | released
            $table->decimal('amount', 20, 4); // в валюте документа (для процента — в валюте КП)
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->decimal('offer_amount', 20, 4); // то же в валюте КП
            $table->unsignedBigInteger('offer_currency_id')->nullable();
            $table->boolean('is_replaceable')->default(false); // оплату создал сам клиент в CRM: новая оплата её заменяет
            $table->timestamp('held_until')->nullable(); // клиент уже у провайдера: до этого времени скидку не отдаём
            $table->timestamp('used_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamps();

            $table->unique(['client_discount_id', 'commercial_offer_id'], 'client_discount_usage_offer_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_discount_usages');
        Schema::dropIfExists('client_discounts');
    }
};
