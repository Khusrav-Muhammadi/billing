<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** КП платежа: деньги по прежней ссылке находят своё КП, даже если в нём уже стоит новая. */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            // Без внешнего ключа: после удаления КП номер остаётся, чтобы было видно, за что пришли деньги.
            $table->unsignedBigInteger('commercial_offer_id')->nullable()->index();
        });

        DB::table('commercial_offers')->whereNotNull('payment_id')->orderBy('id')->select(['id', 'payment_id'])
            ->each(function (object $offer): void {
                DB::table('payments')->where('id', $offer->payment_id)->update(['commercial_offer_id' => $offer->id]);
            });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['commercial_offer_id']);
            $table->dropColumn('commercial_offer_id');
        });
    }
};
