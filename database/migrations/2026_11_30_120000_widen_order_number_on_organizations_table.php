<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Новые организации получают номер из 14 цифр (unix-время + 4 случайные),
     * в varchar(9) он не помещается. Старые 9-значные номера не меняются.
     * Уникальный индекс organizations_order_number_unique сохраняется.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE organizations MODIFY order_number VARCHAR(20) NULL');
    }

    /**
     * Откат упадёт на строгом MySQL, если в таблице уже есть 14-значные номера:
     * так и задумано, чтобы не обрезать их молча.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE organizations MODIFY order_number VARCHAR(9) NULL');
    }
};
