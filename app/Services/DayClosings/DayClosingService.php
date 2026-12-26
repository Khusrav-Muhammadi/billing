<?php

namespace App\Services\DayClosings;

use App\Jobs\ActivationJob;
use App\Models\Client;
use App\Models\ClientBalance;
use App\Models\CommercialOffer;
use App\Models\ConnectedClientServices;
use App\Models\DayClosing;
use App\Models\DayClosingClientDetails;
use App\Models\DayClosingDetail;
use App\Models\Organization;
use App\Models\OrganizationConnectionStatus;
use App\Services\OrganizationConnectionStatuses\OrganizationConnectionStatusRegistryService;
use Carbon\CarbonPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DayClosingService
{
    /** @var array<int, int> */
    private array $offerPeriodMonthsCache = [];

    public function __construct(private OrganizationConnectionStatusRegistryService $organizationConnectionStatusRegistryService)
    {
    }

    /**
     * @return Collection<int, DayClosing>
     *
     */
    public function createDocumentsForPeriod(Carbon $dateFrom, Carbon $dateTo, int $authorId): Collection
    {
        $from = $dateFrom->copy()->startOfDay();
        $to = $dateTo->copy()->startOfDay();

        $this->deleteDocumentsForPeriod($from, $to);

        $created = collect();
        $period = CarbonPeriod::create($from, '1 day', $to);

        foreach ($period as $date) {
            $created->push(
                $this->createDocumentForDate(Carbon::parse($date), $authorId)
            );
        }

        return $created;
    }

    private function createDocumentForDate(Carbon $date, int $authorId): DayClosing
    {
        return DB::transaction(function () use ($date, $authorId) {
            $dayClosing = DayClosing::query()->create([
                'date' => $date->copy()->setTime(23, 30, 0),
                'doc_number' => '',
                'author_id' => $authorId,
                'client_amount' => 0,
                'status' => true,
            ]);

            $dayClosing->update([
                'doc_number' => $this->formatDocNumber((int)$dayClosing->id),
            ]);

            $organizationsCount = 0;
            $hasInsufficientBalance = false;
            $deactivationBatchesByClient = [];


            $asOfDateTime = $date->copy()->endOfDay()->format('Y-m-d H:i:s');

            $organizations = Organization::query()
                ->with(['client:id,name,country_id,sub_domain', 'client.country:id,currency_id'])
                ->whereHas('connections')
                ->orderBy('id')
                ->get();

            foreach ($organizations as $organization) {
                $client = $organization->client;
                if (!$client) {
                    continue;
                }

                $latestConnection = OrganizationConnectionStatus::query()
                    ->where('organization_id', $organization->id)
                    ->where('status_date', '<=', $asOfDateTime)
                    ->orderByDesc('status_date')
                    ->orderByDesc('updated_at') // на случай если ID старый, но обновлен только что (updateOrCreate)
                    ->first();

                if (!$latestConnection || $latestConnection->status !== 'connected') {
                    continue;
                }

                $services = ConnectedClientServices::query()
                    ->with('tariff:id,is_external,is_one_time')
                    ->where('client_id', (int)$organization->id)
                    ->whereDate('date', '<=', $date->toDateString())
                    ->where(function ($q) use ($date) {
                        $q->whereNull('deactivated_at')
                            // Заменённые в этот же день (продление, смена тарифа) не списываем: списываются новые.
                            ->orWhereDate('deactivated_at', '>', $date->toDateString());
                    })
                    ->get([
                        'id',
                        'tariff_id',
                        'service_total_amount',
                        'payable_currency_id',
                        'offer_currency_id',
                    ]);

                $services = $services
                    ->filter(fn (ConnectedClientServices $service): bool =>
                        !(bool) ($service->tariff?->is_external ?? false)
                        && !(bool) ($service->tariff?->is_one_time ?? false)
                    )
                    ->values();

                if ($services->isEmpty()) {
                    continue;
                }

                $currencyId = (int)($services->first()->offer_currency_id
                    ?: $services->first()->payable_currency_id
                        ?: ($client->country?->currency_id ?? 0));

                $services = $this->filterServicesByCurrency($services, $currencyId);
                if ($services->isEmpty()) {
                    continue;
                }

                $daysInMonth = max(1, $date->daysInMonth);
                $dailyAccrual = 0.0;

                $serviceRows = [];
                foreach ($services as $service) {
                    $monthlySum = round((float)$service->service_total_amount, 4);
                    if ($monthlySum <= 0) {
                        continue;
                    }

                    $dailySum = round($monthlySum / $daysInMonth, 4);
                    $dailyAccrual += $dailySum;

                    $serviceRows[] = [
                        'client_id' => (int)$client->id,
                        'tariff_id' => (int)$service->tariff_id,
                        'monthly_sum' => $monthlySum,
                        'daily_sum' => $dailySum,
                    ];
                }

                if (empty($serviceRows)) {
                    continue;
                }

                $dailyAccrual = round($dailyAccrual, 4);
                $balanceBeforeAccrual = $this->calculateBalance(
                    (int)$organization->id,
                    $currencyId > 0 ? $currencyId : null,
                    // До конца дня: оплата между 23:30 и запуском закрытия тоже спасает от отключения.
                    $date->copy()->endOfDay()
                );

                $canAccrue = $dailyAccrual > 0 && $balanceBeforeAccrual >= $dailyAccrual;
                $balanceAfterAccrual = $canAccrue
                    ? round($balanceBeforeAccrual - $dailyAccrual, 4)
                    : $balanceBeforeAccrual;

                $detail = DayClosingDetail::query()->create([
                    'day_closing_id' => (int)$dayClosing->id,
                    'organization_id' => (int)$organization->id,
                    'currency_id' => $currencyId > 0 ? $currencyId : null,
                    'balance_before_accrual' => $balanceBeforeAccrual,
                    'balance_after_accrual' => $balanceAfterAccrual,
                    'status_after_accrual' => $canAccrue,
                ]);

                foreach ($serviceRows as $row) {
                    DayClosingClientDetails::query()->create([
                        'day_closing_details_id' => (int)$detail->id,
                        'client_id' => $row['client_id'],
                        'tariff_id' => $row['tariff_id'],
                        'monthly_sum' => $row['monthly_sum'],
                        'daily_sum' => $row['daily_sum'],
                    ]);
                }

                if ($canAccrue) {
                    ClientBalance::query()->create([
                        'date' => $date->copy()->setTime(23, 30, 0),
                        'organization_id' => (int)$organization->id,
                        'sum' => $dailyAccrual,
                        'currency_id' => $currencyId > 0 ? $currencyId : null,
                        'type' => 'outcome',
                    ]);
                } elseif ($this->reconnectedAfter((int)$organization->id, $asOfDateTime)) {
                    // Пересоздаём закрытие за прошлый день, а клиент с тех пор уже оплатил: не отключаем.
                    $hasInsufficientBalance = true;
                } else {
                    $hasInsufficientBalance = true;
                    $this->organizationConnectionStatusRegistryService->registerDisconnected(
                        (int)$organization->id,
                        $dayClosing->date ?: $date->copy()->setTime(23, 30, 0),
                        (int)$dayClosing->id,
                        $authorId,
                        'insufficient_balance'
                    );

                    $clientId = (int)$client->id;
                    $subDomain = trim((string)($client->sub_domain ?? ''));
                    if ($clientId > 0 && $subDomain !== '') {
                        if (!isset($deactivationBatchesByClient[$clientId])) {
                            $deactivationBatchesByClient[$clientId] = [
                                'sub_domain' => $subDomain,
                                'organization_ids' => [],
                            ];
                        }

                        $deactivationBatchesByClient[$clientId]['organization_ids'][] = (int)$organization->id;
                    }
                }

                $organizationsCount++;
            }

            foreach ($deactivationBatchesByClient as $batch) {
                $organizationIds = array_values(array_unique(array_map('intval', (array)($batch['organization_ids'] ?? []))));
                $subDomain = trim((string)($batch['sub_domain'] ?? ''));

                if (empty($organizationIds) || $subDomain === '') {
                    continue;
                }

                ActivationJob::dispatch(
                    $organizationIds,
                    $subDomain,
                    false,
                    true,
                    $authorId,
                    'insufficient_balance'
                );
            }

            $dayClosing->update([
                'client_amount' => $organizationsCount,
                'status' => !$hasInsufficientBalance,
            ]);

            return $dayClosing;
        });
    }

    private function reconnectedAfter(int $organizationId, string $dateTime): bool
    {
        return OrganizationConnectionStatus::query()
            ->where('organization_id', $organizationId)
            ->where('status_date', '>', $dateTime)
            ->where('status', 'connected')
            ->exists();
    }

    private function deleteDocumentsForPeriod(Carbon $dateFrom, Carbon $dateTo): void
    {
        DB::transaction(function () use ($dateFrom, $dateTo): void {
            $dayClosings = DayClosing::query()
                ->whereDate('date', '>=', $dateFrom->toDateString())
                ->whereDate('date', '<=', $dateTo->toDateString())
                ->get(['id']);

            $dayClosingIds = $dayClosings->pluck('id');

            // Очищаем только списания закрытия дня; отмены CLICK с source сохраняются.
            $period = CarbonPeriod::create($dateFrom->copy()->startOfDay(), '1 day', $dateTo->copy()->startOfDay());
            $outcomeDateTimes = [];
            foreach ($period as $dt) {
                $outcomeDateTimes[] = Carbon::parse($dt)->setTime(23, 30, 0)->format('Y-m-d H:i:s');
            }

            if (!empty($outcomeDateTimes)) {
                ClientBalance::query()
                    ->where('type', 'outcome')
                    ->whereNull('source')
                    ->whereIn('date', $outcomeDateTimes)
                    ->delete();
            }

            if ($dayClosingIds->isEmpty()) {
                return;
            }

            $detailIds = DayClosingDetail::query()
                ->whereIn('day_closing_id', $dayClosingIds->all())
                ->pluck('id');

            if ($detailIds->isNotEmpty()) {
                DayClosingClientDetails::query()
                    ->whereIn('day_closing_details_id', $detailIds->all())
                    ->delete();
            }

            $orgIdsToRestoreAccess = OrganizationConnectionStatus::query()
                ->whereIn('day_closing_id', $dayClosingIds->all())
                ->pluck('organization_id')
                ->unique();

            if ($orgIdsToRestoreAccess->isNotEmpty()) {
                Organization::query()
                    ->whereIn('id', $orgIdsToRestoreAccess->all())
                    ->update(['has_access' => true]);

                $clientIds = Organization::query()
                    ->whereIn('id', $orgIdsToRestoreAccess->all())
                    ->pluck('client_id')
                    ->filter()
                    ->unique();

                if ($clientIds->isNotEmpty()) {
                    Client::query()
                        ->whereIn('id', $clientIds->all())
                        ->update(['is_active' => true]);
                }
            }

            OrganizationConnectionStatus::query()
                ->whereIn('day_closing_id', $dayClosingIds->all())
                ->delete();

            DayClosingDetail::query()
                ->whereIn('day_closing_id', $dayClosingIds->all())
                ->delete();

            DayClosing::query()
                ->whereIn('id', $dayClosingIds->all())
                ->forceDelete();
        });
    }

    private function formatDocNumber(int $id): string
    {
        return str_pad((string)max(1, $id), 9, '0', STR_PAD_LEFT);
    }

    /**
     * @param Collection<int, ConnectedClientServices> $services
     * @return Collection<int, ConnectedClientServices>
     */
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

        if ($filtered->isNotEmpty()) {
            return $filtered;
        }

        return $services->values();
    }

    private function calculateBalance(int $organizationId, ?int $currencyId, ?Carbon $asOfDateTime = null): float
    {
        $query = ClientBalance::query()->where('organization_id', $organizationId);
        if (!empty($currencyId)) {
            $query->where('currency_id', $currencyId);
        }
        if ($asOfDateTime) {
            $query->where('date', '<=', $asOfDateTime->format('Y-m-d H:i:s'));
        }

        $income = (clone $query)->where('type', 'income')->sum('sum');
        $outcome = (clone $query)->where('type', 'outcome')->sum('sum');

        return round((float)$income - (float)$outcome, 4);
    }

    private function ensureOrganizationHasActiveConnectionOnDate(
        int        $organizationId,
        Carbon     $date,
        DayClosing $dayClosing,
        int        $authorId
    ): bool
    {
        if ($organizationId <= 0) {
            return false;
        }

        $asOfDateTime = $date->copy()->endOfDay();
        $latestStatus = OrganizationConnectionStatus::query()
            ->where('organization_id', $organizationId)
            ->where('status_date', '<=', $asOfDateTime->format('Y-m-d H:i:s'))
            ->orderByDesc('status_date')
            ->orderByDesc('id')
            ->first([
                'id',
                'status',
                'status_date',
                'commercial_offer_id',
            ]);

        if (!$latestStatus || (string)$latestStatus->status !== 'connected') {
            return false;
        }

        $commercialOfferId = (int)($latestStatus->commercial_offer_id ?? 0);
        if ($commercialOfferId <= 0) {
            return true;
        }

        $periodMonths = $this->resolveOfferPeriodMonths($commercialOfferId);

        if ($periodMonths <= 0) {
            return true;
        }

        $expirationDateTime = Carbon::parse((string)$latestStatus->status_date)
            ->startOfDay()
            ->addMonthsNoOverflow($periodMonths)
            ->startOfDay();

        if ($expirationDateTime->greaterThan($asOfDateTime)) {
            return true;
        }

        $this->organizationConnectionStatusRegistryService->registerDisconnected(
            $organizationId,
            $expirationDateTime,
            (int)$dayClosing->id,
            $authorId,
            'period_expired'
        );

        return false;
    }

    private function resolveOfferPeriodMonths(int $commercialOfferId): int
    {
        if ($commercialOfferId <= 0) {
            return 0;
        }

        if (array_key_exists($commercialOfferId, $this->offerPeriodMonthsCache)) {
            return (int)$this->offerPeriodMonthsCache[$commercialOfferId];
        }

        $periodMonths = (int)(CommercialOffer::query()
            ->where('id', $commercialOfferId)
            ->value('period_months') ?? 0);

        $this->offerPeriodMonthsCache[$commercialOfferId] = $periodMonths;

        return $periodMonths;
    }
}
