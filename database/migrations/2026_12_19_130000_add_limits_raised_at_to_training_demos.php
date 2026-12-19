<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('training_demos', function (Blueprint $table) {
            $table->timestamp('limits_raised_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('training_demos', fn (Blueprint $table) => $table->dropColumn('limits_raised_at'));
    }
};
