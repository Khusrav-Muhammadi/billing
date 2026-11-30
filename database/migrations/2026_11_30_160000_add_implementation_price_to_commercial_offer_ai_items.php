<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commercial_offer_ai_items', function (Blueprint $table): void {
            // Сумма внедрения ИИ, введённая вручную. Без неё после сохранения внедрение пропадало из итога.
            if (! Schema::hasColumn('commercial_offer_ai_items', 'implementation_price')) {
                $table->decimal('implementation_price', 16, 4)->default(0)->after('implementation_discount_percent');
            }
            if (! Schema::hasColumn('commercial_offer_ai_items', 'implementation_price_manual')) {
                $table->boolean('implementation_price_manual')->default(false)->after('implementation_price');
            }
        });
    }

    public function down(): void
    {
        Schema::table('commercial_offer_ai_items', function (Blueprint $table): void {
            $table->dropColumn(['implementation_price', 'implementation_price_manual']);
        });
    }
};
