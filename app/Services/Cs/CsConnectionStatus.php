<?php

namespace App\Services\Cs;

use Illuminate\Support\Facades\DB;

/**
 * Подключение системы клиента (organization_connection_statuses) для CS.
 * Раздел «Клиенты» billing (OrganizationRepository::index) показывает организации, у которых есть хоть одна запись
 * подключения (whereHas('connections')): connected или disconnected. CS выводит тот же набор клиентов.
 * Статус организации — последняя запись по status_date (как latestConnection), при равенстве — по id.
 * Статус клиента: connected, если подключена хоть одна его организация; disconnected, если записи есть, но все последние —
 * отключение; null — записей нет (в «Клиентах» billing клиента нет).
 */
class CsConnectionStatus
{
    /**
     * @param  list<int>  $clientIds
     * @return array<int, string> client_id => connected|disconnected (клиентов без записей в ответе нет)
     */
    public static function forClients(array $clientIds): array
    {
        if ($clientIds === []) {
            return [];
        }

        $rows = DB::table('organization_connection_statuses as s')
            ->join('organizations as o', 'o.id', '=', 's.organization_id')
            ->whereIn('o.client_id', $clientIds)
            ->orderBy('s.status_date')
            ->orderBy('s.id')
            ->get(['o.client_id', 's.organization_id', 's.status']);

        return self::fold($rows);
    }

    /**
     * @param  iterable<object{client_id:int|string,organization_id:int|string,status:string}>  $rows  по возрастанию status_date, id
     * @return array<int, string>
     */
    public static function fold(iterable $rows): array
    {
        $latestByOrg = [];
        foreach ($rows as $r) {
            $latestByOrg[(int) $r->organization_id] = [(int) $r->client_id, (string) $r->status];
        }

        $out = [];
        foreach ($latestByOrg as [$clientId, $status]) {
            if ($status === 'connected' || !isset($out[$clientId])) {
                $out[$clientId] = $status === 'connected' ? 'connected' : 'disconnected';
            }
        }

        return $out;
    }
}
