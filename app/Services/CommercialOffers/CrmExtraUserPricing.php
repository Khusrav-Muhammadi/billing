<?php

namespace App\Services\CommercialOffers;

use App\Models\Currency;
use App\Models\ExtraUserPriceTier;
use App\Models\Tariff;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Цена доп. пользователя ровно как в конструкторе КП CRM (iframe public/kp_generator*, конфиг /kp/config).
 * Здесь только перенос того правила на сервер, своих правил нет. Источники:
 *
 *  - базовая цена (ConnectedClientServiceController::buildConfig, ~стр. 514-588): цены kind=base без organization_id
 *    у услуг «доп. пользователь» тарифа (is_extra_user, parent_tariff_id); если у них нет ни одной цены — цены
 *    kind=extra_user самого тарифа. На дату: start_date <= дата <= date; из нескольких — с более поздним start_date,
 *    при равном — с более поздним date (последняя подходящая строка). Нет цены в валюте — 0;
 *  - цена организации (ConnectedClientServiceController::buildClientPrices, ~стр. 1137-1227): то же по строкам
 *    с organization_id; kind=extra_user тарифа — только в валютах, где нет цены услуги доп. пользователя.
 *    В JS getExtraUserPricesMap: {...базовые, ...организации} — цена организации заменяет базовую в своей валюте;
 *  - ступени (buildExtraUserPriceTiersForTariff ~стр. 1057 и buildClientPrices ~стр. 1260): extra_user_price_tiers
 *    тарифа, действующие на дату, порядок min_total_users ↑, max_total_users ↑ (NULL последним), start_date ↓, id ↓;
 *    unit_price > 0, min_total_users > 0. getExtraUserPriceTiersMap: {...базовые, ...организации} по валютам —
 *    ступени организации в валюте целиком заменяют базовые в этой валюте;
 *  - выбор (getExtraUserTierPriceByTotalUsers / getExtraUserPriceByKey, kp_generator_renewal/app.js ~стр. 1798-1829):
 *    всего пользователей = пользователи тарифа (user_count) + доп. пользователи КП; первая ступень, где
 *    max(1, from) <= всего <= to (to пусто — без верхней границы). Есть ступени в валюте, но ни одна не подошла — 0.
 *    Ступеней в валюте нет — цена организации/базовая. Цена за пользователя в месяц, без скидки периода, × кол-во × мес.
 *
 * Сколько «доп. пользователей КП» в формуле: в КП доп. услуг (kp_generator_extra, initializeConnectionExtraServicesState)
 * поле начинается с 0 — это добавляемые; в КП продления (initializeRenewalState) — с текущего числа, то есть итог.
 */
class CrmExtraUserPricing
{
    /** Услуга «доп. пользователь» тарифа, как extraUserTariffId конфига КП; null — цена на самом тарифе. */
    public function serviceId(Tariff $tariff): ?int
    {
        $id = Tariff::query()->where('is_extra_user', true)->where('parent_tariff_id', $tariff->id)->orderBy('id')->value('id');

        return $id ? (int) $id : null;
    }

    /** Цены за доп. пользователя тарифа по валютам для организации (до ступеней). @return array<string, float> */
    public function prices(Tariff $tariff, ?int $organizationId, ?int $asOfTs = null): array
    {
        $tariff->loadMissing('prices.currency:id,symbol_code');

        return self::resolvePrices($this->serviceRows($tariff), $tariff->prices, $organizationId, $asOfTs ?? self::today());
    }

    /** Ступени по валютам для организации. @return array<string, list<array{from: int, to: ?int, unit_price: float}>> */
    public function tiers(Tariff $tariff, ?int $organizationId, ?int $asOfTs = null): array
    {
        if (! Schema::hasTable('extra_user_price_tiers')) {
            return [];
        }
        $rows = ExtraUserPriceTier::query()
            ->where('tariff_id', $tariff->id)
            ->where(fn ($q) => $organizationId ? $q->whereNull('organization_id')->orWhere('organization_id', $organizationId) : $q->whereNull('organization_id'))
            ->get();
        $codes = Currency::query()->pluck('symbol_code', 'id')->map(fn ($c) => strtoupper(trim((string) $c)))->all();

        return self::resolveTiers($rows, $codes, $organizationId, $asOfTs ?? self::today());
    }

    /** Цена за пользователя в месяц в валюте при totalUsers пользователей всего (тариф + доп.); 0 — цены нет. */
    public function unitPrice(Tariff $tariff, ?int $organizationId, string $currency, int $totalUsers, ?int $asOfTs = null): float
    {
        $currency = strtoupper($currency);

        return self::pick($this->prices($tariff, $organizationId, $asOfTs), $this->tiers($tariff, $organizationId, $asOfTs), $currency, $totalUsers);
    }

    /** Выбор цены: ступень по totalUsers, иначе цена в валюте. */
    public static function pick(array $prices, array $tiers, string $currency, int $totalUsers): float
    {
        $tier = self::tierPrice($tiers[$currency] ?? [], $totalUsers);

        return round($tier ?? (float) ($prices[$currency] ?? 0), 4);
    }

    /**
     * getExtraUserTierPriceByTotalUsers: null — ступеней в валюте нет; 0 — есть, но ни одна не подошла.
     *
     * @param  list<array{from: int, to: ?int, unit_price: float}>  $tiers  уже упорядоченные
     */
    public static function tierPrice(array $tiers, int $totalUsers): ?float
    {
        if ($tiers === []) {
            return null;
        }
        $users = max(0, $totalUsers);
        foreach ($tiers as $t) {
            $from = max(1, (int) ($t['from'] ?: 1));
            $to = $t['to'] === null ? null : max(1, (int) ($t['to'] ?: 1));
            if ($users >= $from && ($to === null || $users <= $to)) {
                return (float) $t['unit_price'];
            }
        }

        return 0.0;
    }

    /**
     * @param  iterable<object>  $serviceRows  цены услуг доп. пользователя тарифа
     * @param  iterable<object>  $tariffRows  цены самого тарифа
     * @return array<string, float>
     */
    public static function resolvePrices(iterable $serviceRows, iterable $tariffRows, ?int $organizationId, int $asOfTs): array
    {
        $serviceRows = collect($serviceRows);
        $tariffRows = collect($tariffRows);

        $base = self::best($serviceRows, null, 'base', $asOfTs);
        if ($base === []) {
            $base = self::best($tariffRows, null, 'extra_user', $asOfTs);
        }
        if (! $organizationId) {
            return $base;
        }

        $own = self::best($serviceRows, $organizationId, 'base', $asOfTs);
        $own += self::best($tariffRows, $organizationId, 'extra_user', $asOfTs);

        return array_replace($base, $own);
    }

    /**
     * @param  iterable<object>  $rows  extra_user_price_tiers тарифа (без организации и этой организации)
     * @param  array<int|string, string>  $codesById
     * @return array<string, list<array{from: int, to: ?int, unit_price: float}>>
     */
    public static function resolveTiers(iterable $rows, array $codesById, ?int $organizationId, int $asOfTs): array
    {
        $date = date('Y-m-d', $asOfTs);
        $active = collect($rows)->filter(function ($r) use ($date, $codesById) {
            $start = self::day(data_get($r, 'start_date'));
            $end = self::day(data_get($r, 'end_date'));

            return ($start === null || $start <= $date) && ($end === null || $end >= $date)
                && round((float) data_get($r, 'unit_price'), 4) > 0 && (int) data_get($r, 'min_total_users') > 0
                && ($codesById[(string) data_get($r, 'currency_id')] ?? '') !== '';
        })->sort(function ($a, $b) {
            $maxA = data_get($a, 'max_total_users');
            $maxB = data_get($b, 'max_total_users');

            return [(int) data_get($a, 'min_total_users'), $maxA === null ? 1 : 0, (int) $maxA, (string) self::day(data_get($b, 'start_date')), (int) data_get($b, 'id')]
                <=> [(int) data_get($b, 'min_total_users'), $maxB === null ? 1 : 0, (int) $maxB, (string) self::day(data_get($a, 'start_date')), (int) data_get($a, 'id')];
        });

        $base = [];
        $own = [];
        foreach ($active as $r) {
            $org = data_get($r, 'organization_id');
            if ($org !== null && (int) $org !== (int) $organizationId) {
                continue;
            }
            $code = $codesById[(string) data_get($r, 'currency_id')];
            $tier = [
                'from' => (int) data_get($r, 'min_total_users'),
                'to' => data_get($r, 'max_total_users') !== null ? (int) data_get($r, 'max_total_users') : null,
                'unit_price' => round((float) data_get($r, 'unit_price'), 4),
            ];
            if ($org === null) {
                $base[$code][] = $tier;
            } else {
                $own[$code][] = $tier;
            }
        }

        return array_replace($base, $own);
    }

    /** Лучшая цена по валютам: kind, организация (null — общие), активна на дату; поздний start, затем поздний конец. */
    private static function best(Collection $rows, ?int $organizationId, string $kind, int $asOfTs): array
    {
        $best = [];
        foreach ($rows as $row) {
            $org = data_get($row, 'organization_id');
            $own = $org !== null && (int) $org === $organizationId;
            if ($organizationId === null ? $org !== null : ! $own) {
                continue;
            }
            if ((string) data_get($row, 'kind') !== $kind) {
                continue;
            }
            $code = strtoupper(trim((string) data_get($row, 'currency.symbol_code', '')));
            if ($code === '') {
                continue;
            }
            $start = self::ts(data_get($row, 'start_date'));
            $end = self::ts(data_get($row, 'date'));
            if (($start !== null && $start > $asOfTs) || ($end !== null && $end < $asOfTs)) {
                continue;
            }
            $s = $start ?? 0;
            $e = $end ?? PHP_INT_MAX;
            $prev = $best[$code] ?? null;
            if ($prev === null || $s > $prev['s'] || ($s === $prev['s'] && $e >= $prev['e'])) {
                $best[$code] = ['s' => $s, 'e' => $e, 'sum' => (float) data_get($row, 'sum')];
            }
        }

        return array_map(fn ($b) => $b['sum'], $best);
    }

    /** @return Collection<int, object> */
    private function serviceRows(Tariff $tariff): Collection
    {
        return Tariff::query()
            ->where('is_extra_user', true)
            ->where('parent_tariff_id', $tariff->id)
            ->with('prices.currency:id,symbol_code')
            ->get()
            ->flatMap(fn (Tariff $t) => $t->prices);
    }

    /** Как parseDateToTs контроллеров КП: strtotime. */
    private static function ts(mixed $value): ?int
    {
        $raw = trim((string) ($value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value));
        if ($raw === '') {
            return null;
        }
        $ts = strtotime($raw);
        if ($ts !== false) {
            return $ts;
        }
        foreach (['Y-m-d', 'd.m.Y', 'd/m/Y', 'd-m-Y'] as $format) {
            $dt = \DateTime::createFromFormat($format, $raw);
            if ($dt instanceof \DateTime) {
                return $dt->getTimestamp();
            }
        }

        return null;
    }

    private static function day(mixed $value): ?string
    {
        $ts = self::ts($value);

        return $ts === null ? null : date('Y-m-d', $ts);
    }

    private static function today(): int
    {
        return strtotime(date('Y-m-d'));
    }
}
