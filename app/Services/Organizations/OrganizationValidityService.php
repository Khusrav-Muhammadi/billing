<?php

namespace App\Services\Organizations;

use App\Models\ClientBalance;
use App\Models\CommercialOffer;
use App\Models\ConnectedClientServices;
use App\Models\Organization;
use App\Models\OrganizationConnectionStatus;
use App\Services\ClientBalances\ClientBalanceRegistryService;
use App\Support\CurrencyResolver;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class OrganizationValidityService
{
    public function __construct(private readonly ClientBalanceRegistryService $balanceRegistry)
    {
    }

    public function hydrate(Collection|LengthAwarePaginator $organizations, ?Carbon $asOf = null): void
    {
        $items = $organizations instanceof LengthAwarePaginator
            ? $organizations->getCollection()
            : $organizations;

        foreach ($items as $organization) {
            $organization->setAttribute(
                'calculated_valid_until',
                $this->calculateValidUntil($organization, $asOf)
            );
        }
    }

    /**
     * День, в который закрытие дня не сможет списать дневную стоимость и отключит организацию.
     * Считает так же, как DayClosingService: разовые и внешние услуги не списываются, дневная стоимость — по дням каждого месяца.
     * Деньги за разовые услуги приходят на тот же баланс, но на подписку не идут — вычитаются из остатка.
     */
    public function calculateValidUntil(Organization $organization, ?Carbon $asOf = null): ?Carbon
    {
        $asOf = ($asOf ?: now())->copy()->endOfDay();

        if (!$this->hasActiveConnection($organization, $asOf)) {
            return null;
        }

        $services = $this->activeServices($organization, $asOf);
        if ($services->isEmpty()) {
            return null;
        }

        $client = $organization->client;
        $currencyId = (int)($services->first()->offer_currency_id
            ?: $services->first()->payable_currency_id
                ?: ($client?->country?->currency_id ?? 0));

        $services = $this->filterServicesByCurrency($services, $currencyId);

        $monthlySums = $services
            ->map(fn (ConnectedClientServices $service): float => round((float)$service->service_total_amount, 4))
            ->filter(fn (float $sum): bool => $sum > 0)
            ->values()
            ->all();
        if ($monthlySums === []) {
            return null;
        }

        $balance = $this->calculateBalance(
            (int)$organization->id,
            $currencyId > 0 ? $currencyId : null,
            $asOf
        ) - $this->oneTimePaid((int)$organization->id, $currencyId, $asOf);

        // Списание за этот день уже прошло — следующее будет завтра.
        $from = $asOf->copy()->startOfDay();
        if ($this->isChargedOn((int)$organization->id, $from)) {
            $from->addDay();
        }

        return self::projectValidUntil($from, $monthlySums, $balance);
    }

    /**
     * Первый день, на который не хватает денег, если списывать с $from включительно.
     *
     * @param list<float> $monthlySums месячные суммы списываемых услуг
     */
    public static function projectValidUntil(Carbon $from, array $monthlySums, float $balance): Carbon
    {
        $date = $from->copy()->startOfDay();

        // Предел — 100 лет: защита от копеечной стоимости при большом остатке.
        for ($month = 0; $month < 1200; $month++) {
            $rate = 0.0;
            foreach ($monthlySums as $sum) {
                $rate += round($sum / $date->daysInMonth, 4);
            }
            $rate = round($rate, 4);
            if ($rate <= 0) {
                break;
            }

            $daysLeftInMonth = $date->daysInMonth - $date->day + 1;
            $affordable = (int)floor((max(0, $balance) + 0.00001) / $rate);
            if ($affordable < $daysLeftInMonth) {
                return $date->addDays($affordable);
            }

            $balance = round($balance - $rate * $daysLeftInMonth, 4);
            $date->addDays($daysLeftInMonth);
        }

        return $date;
    }

    /** Сколько денег в приходах организации пришлось на разовые услуги (по оплаченным КП). */
    private function oneTimePaid(int $organizationId, int $currencyId, Carbon $asOf): float
    {
        $offers = CommercialOffer::query()
            ->with('items.tariff:id,is_external,is_one_time')
            ->where('organization_id', $organizationId)
            ->whereHas('offerStatuses', fn ($q) => $q
                ->where('status', 'paid')
                ->whereDate('status_date', '<=', $asOf->toDateString()))
            ->whereHas('items.tariff', fn ($q) => $q->where('is_one_time', true))
            ->get();

        return round((float)$offers
            ->filter(fn (CommercialOffer $offer): bool => $currencyId <= 0
                || CurrencyResolver::idFromCode((string)$offer->currency) === $currencyId)
            ->sum(fn (CommercialOffer $offer): float => $this->balanceRegistry->oneTimeAmount($offer)), 4);
    }

    private function isChargedOn(int $organizationId, Carbon $date): bool
    {
        return ClientBalance::query()
            ->where('organization_id', $organizationId)
            ->where('type', 'outcome')
            ->whereNull('source')
            ->whereDate('date', $date->toDateString())
            ->exists();
    }

    private function hasActiveConnection(Organization $organization, Carbon $asOf): bool
    {
        $latestConnection = OrganizationConnectionStatus::query()
            ->where('organization_id', (int)$organization->id)
            ->where('status_date', '<=', $asOf->format('Y-m-d H:i:s'))
            ->orderByDesc('status_date')
            ->orderByDesc('updated_at')
            ->first(['id', 'status']);

        return (string)($latestConnection?->status ?? '') === 'connected';
    }

    private function activeServices(Organization $organization, Carbon $asOf): Collection
    {
        $date = $asOf->toDateString();

        return ConnectedClientServices::query()
            ->with('tariff:id,is_external,is_one_time')
            ->where('client_id', (int)$organization->id)
            ->whereDate('date', '<=', $date)
            ->where(function ($q) use ($date) {
                $q->whereNull('deactivated_at')
                    ->orWhereDate('deactivated_at', '>=', $date);
            })
            ->get([
                'id',
                'tariff_id',
                'service_total_amount',
                'payable_currency_id',
                'offer_currency_id',
            ])
            // Те же услуги, что списывает закрытие дня.
            ->filter(fn (ConnectedClientServices $service): bool =>
                !(bool)($service->tariff?->is_external ?? false)
                && !(bool)($service->tariff?->is_one_time ?? false))
            ->values();
    }

    private function filterServicesByCurrency(Collection $services, int $currencyId): Collection
    {
        if ($currencyId <= 0) {
            return $services->values();
        }

        $filtered = $services
            ->filter(function (ConnectedClientServices $service) use ($currencyId): bool {
                $serviceCurrencyId = (int)($service->offer_currency_id ?: $service->payable_currency_id ?: 0);

                return $serviceCurrencyId === 0 || $serviceCurrencyId === $currencyId;
            })
            ->values();

        return $filtered->isNotEmpty() ? $filtered : $services->values();
    }

    private function calculateBalance(int $organizationId, ?int $currencyId, Carbon $asOf): float
    {
        $query = ClientBalance::query()
            ->where('organization_id', $organizationId)
            ->where('date', '<=', $asOf->format('Y-m-d H:i:s'));

        if (!empty($currencyId)) {
            $query->where('currency_id', $currencyId);
        }

        $income = (clone $query)->where('type', 'income')->sum('sum');
        $outcome = (clone $query)->where('type', 'outcome')->sum('sum');

        return round((float)$income - (float)$outcome, 4);
    }
}
