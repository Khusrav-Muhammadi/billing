<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Курс сум → доллар (0.0000843) в шести знаках превращался в 0.000084: сумма КП уходила на 0,4%. */
return new class extends Migration
{
    private const TABLES = ['commercial_offers', 'implementation_currency_registries'];

    public function up(): void
    {
        $this->resize(12);
    }

    public function down(): void
    {
        $this->resize(6);
    }

    private function resize(int $scale): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        foreach (self::TABLES as $table) {
            DB::statement("ALTER TABLE {$table} MODIFY conversion_rate DECIMAL(20, {$scale}) NULL");
        }
    }
};
