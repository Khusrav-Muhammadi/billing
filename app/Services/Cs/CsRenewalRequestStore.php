<?php

namespace App\Services\Cs;

use Illuminate\Support\Facades\DB;

/** Таблица cs_renewal_requests (ключ идемпотентности, способ оплаты, ссылка, письмо). */
class CsRenewalRequestStore
{
    public function find(string $key): ?object
    {
        return DB::table('cs_renewal_requests')->where('idempotency_key', $key)->first();
    }

    public function insert(array $row): void
    {
        DB::table('cs_renewal_requests')->insert($row);
    }

    public function byInvoice(int $invoiceId): ?object
    {
        return DB::table('cs_renewal_requests')->where('invoice_id', $invoiceId)->first();
    }

    public function invoiceIdByOffer(int $offerId): ?int
    {
        $id = DB::table('cs_renewal_requests')->where('commercial_offer_id', $offerId)->value('invoice_id');

        return $id ? (int) $id : null;
    }
}
