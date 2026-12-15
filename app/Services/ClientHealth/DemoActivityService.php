<?php

namespace App\Services\ClientHealth;

use App\Models\ClientHealthSnapshot;

/**
 * Активность демо-клиентов в работе: блок «Рабочее место» в CRM.
 * Берёт последние снимки светофора (client_type = demo), только клиенты Узбекистана.
 *
 * Группы:
 *  using              - зелёные: входили и есть работа в CRM;
 *  logged_not_working - жёлтые и красные «демо заканчивается, а работы нет»: входили, но не работают;
 *  never_logged       - красные demo_no_login: никто не входил.
 * Серые (первые дни демо, цвет ещё не ставится) в расчёт не входят, отдаются как too_early.
 */
class DemoActivityService
{
    public const COUNTRY_NAME = 'Узбекистан';

    public function __construct(private readonly ClientHealthReadService $health)
    {
    }

    public function build(bool $withClients = false): array
    {
        $date = $this->health->latestDate();

        $empty = [
            'date' => $date,
            'total' => 0,
            'using' => 0,
            'logged_not_working' => 0,
            'never_logged' => 0,
            'too_early' => 0,
            'percent' => 0,
        ];
        if ($date === null) {
            return $withClients ? $empty + ['clients' => []] : $empty;
        }

        $snapshots = ClientHealthSnapshot::query()
            ->whereDate('date', $date)
            ->where('client_type', 'demo')
            ->whereHas('client', fn ($c) => $c
                ->where('nfr', false)
                ->whereHas('country', fn ($k) => $k->where('name', self::COUNTRY_NAME)))
            ->with('client:id,name,sub_domain,last_activity,partner_id,manager_id')
            ->get();

        $result = $empty;
        $clients = [];

        foreach ($snapshots as $s) {
            $group = $this->group($s);
            if ($group === 'too_early') {
                $result['too_early']++;
            } else {
                $result[$group]++;
                $result['total']++;
            }

            if ($withClients) {
                $clients[] = [
                    'client_id' => (int) $s->client_id,
                    'name' => $s->client?->name,
                    'sub_domain' => $s->client?->sub_domain,
                    'group' => $group,
                    'last_activity' => $s->client?->last_activity?->toDateTimeString(),
                    'days_left' => $s->paid_until ? (int) $s->date->diffInDays($s->paid_until, false) : null,
                    'reason' => $s->reason_text,
                ];
            }
        }

        $result['percent'] = $result['total'] > 0
            ? (int) round($result['using'] / $result['total'] * 100)
            : 0;

        if ($withClients) {
            $order = ['never_logged' => 0, 'logged_not_working' => 1, 'using' => 2, 'too_early' => 3];
            usort($clients, fn ($a, $b) => [$order[$a['group']], $a['client_id']] <=> [$order[$b['group']], $b['client_id']]);
            $result['clients'] = $clients;
        }

        return $result;
    }

    private function group(ClientHealthSnapshot $s): string
    {
        if ($s->color === ClientHealthSnapshot::GREY) {
            return 'too_early';
        }
        if ($s->color === ClientHealthSnapshot::GREEN) {
            return 'using';
        }
        if ($s->color === ClientHealthSnapshot::RED) {
            $code = $s->reasons[0]['code'] ?? null;

            return $code === 'demo_no_login' ? 'never_logged' : 'logged_not_working';
        }

        return 'logged_not_working';
    }
}
