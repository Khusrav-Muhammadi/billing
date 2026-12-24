<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Учебные демо кандидатов из онбординга (onboarding.shamcrm.com). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('training_demos', function (Blueprint $table) {
            $table->id();
            // id карточки кандидата в онбординге
            $table->unsignedBigInteger('candidate_id')->unique();
            $table->unsignedBigInteger('demo_request_id')->nullable();
            // Одно демо — одному кандидату
            $table->unsignedBigInteger('client_id')->nullable()->unique();
            // Обучение закончено: демо снова живёт по общим правилам (14 дней)
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });

        Schema::table('demo_requests', function (Blueprint $table) {
            // training — учебное демо: не заявка, в продажи и партнёрам не уходит
            $table->string('purpose', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('training_demos');
        Schema::table('demo_requests', fn (Blueprint $table) => $table->dropColumn('purpose'));
    }
};
