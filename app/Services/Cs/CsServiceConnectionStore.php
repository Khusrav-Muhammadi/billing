<?php

namespace App\Services\Cs;

use Illuminate\Support\Facades\DB;

/** Таблица cs_service_connections (ключ идемпотентности, КП, платёж, ссылка, комментарий). */
class CsServiceConnectionStore
{
    public function find(string $key): ?object
    {
        return DB::table('cs_service_connections')->where('idempotency_key', $key)->first();
    }

    public function byOffer(int $offerId): ?object
    {
        return DB::table('cs_service_connections')->where('commercial_offer_id', $offerId)->first();
    }

    public function insert(array $row): void
    {
        DB::table('cs_service_connections')->insert($row);
    }
}
