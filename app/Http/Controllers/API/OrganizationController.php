<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\Organization\AddPackRequest;
use App\Http\Requests\Organization\LegalInfoRequest;
use App\Http\Requests\Organization\StoreRequest;
use App\Jobs\SendBillingNumberJob;
use App\Models\ClientBalance;
use App\Models\ClientHealthSnapshot;
use App\Models\ConnectedClientServices;
use App\Models\Client;
use App\Models\IntegrationActionLog;
use App\Models\Organization;
use App\Models\OrganizationConnectionStatus;
use App\Models\OrganizationPack;
use App\Models\Pack;
use App\Models\Tariff;
use App\Models\Transaction;
use App\Models\User;
use App\Repositories\Contracts\OrganizationRepositoryInterface;
use App\Services\Organizations\OrganizationValidityService;
use App\Services\Sale\SaleService;
use App\Support\ClientAccess;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class OrganizationController extends Controller
{
    public function __construct(public OrganizationRepositoryInterface $repository)
    {
    }

    public function store(Client $client, StoreRequest $request): JsonResponse
    {
        abort_unless(ClientAccess::ownsClient(auth()->user(), $client), 404);

        $organization = $this->repository->store($client, $request->validated());

        if (!$organization) {
            return response()->json([
                'error' => 'Не удалось создать организацию, попробуйте позже'
            ], 400);
        }

        return response()->json(['success' => true]);
    }

    public function show(Organization $organization)
    {
        abort_unless(ClientAccess::canViewOrganization(auth()->user(), $organization), 404);

        $packs = Pack::where('tariff_id', $organization->client?->tariff_id)->with('tariff')->get();

        return response()->json(['success' => true, 'packs' => $packs, 'organization' => $organization->load('packs.pack', 'businessType')]);
    }

    public function update(Organization $organization, \App\Http\Requests\Organization\UpdateRequest $request)
    {
        abort_unless(ClientAccess::canManageOrganization(auth()->user(), $organization), 404);

        $this->repository->update($organization, $request->validated());

        return response()->json(['success' => true]);
    }

    public function destroy(Organization $organization)
    {
        // Удалить организацию может только админ: партнёр раньше мог удалить любую по id.
        abort_unless(ClientAccess::isAdmin(auth()->user()), 403, 'Недостаточно прав.');

        $this->repository->destroy($organization);

        return response()->json(['success' => true]);
    }

    public function access(Organization $organization)
    {
        $this->repository->access($organization, []);

        return response()->json(['success' => true]);
    }

    public function addPack(int $id, AddPackRequest $request)
    {
        $organization = Organization::find($id);
        $this->repository->addPack($organization, $request->validated());

        return response()->json(['success' => true]);

    }

    public function deletePack(int $id)
    {
        OrganizationPack::where('id', $id)->delete();

        return response()->json(['success' => true]);
    }

    public function indexV2(Request $request): JsonResponse
    {
        $organizations = $this->repository->index($request->all());
        $this->hydrateRealBalances($organizations);
        app(OrganizationValidityService::class)->hydrate($organizations);
        return response()->json([
            'organizations' => $organizations,
        ]);
    }
    public function active(Request $request): JsonResponse
    {
        $organizations = $this->repository->active($request->all());
        $this->hydrateRealBalances($organizations);
        return response()->json([
            'organizations' => $organizations,
        ]);
    }

    public function inActive(Request $request): JsonResponse
    {
        $organizations = $this->repository->inActive($request->all());
        $this->hydrateRealBalances($organizations);
        return response()->json([
            'organizations' => $organizations,
        ]);
    }
    public function nfr(Request $request): JsonResponse
    {
        $organizations = $this->repository->nfr($request->all());
        $this->hydrateRealBalances($organizations);
        return response()->json([
            'organizations' => $organizations,
        ]);
    }
    public function demo(Request $request): JsonResponse
    {
        $authUser = auth()->user();

        $organizationsQuery = Organization::query()
            ->with([
                'client:id,name,email,phone,sub_domain,last_activity,is_active,is_demo,partner_id,country_id,manager_id,nfr,created_at',
                'client.country:id,name,currency_id',
                'client.country.currency:id,name,symbol_code',
                'client.partner:id,name'
            ])
            ->where(function ($query) use ($request) {
                $query->whereHas('balances')
                    ->orWhereHas('client', function (Builder $clientQuery) use ($request) {
                        $this->applyV2ClientFilters($clientQuery, $request);
                    });
            })
            ->whereDoesntHave('connections')
            ->whereHas('client', function (Builder $clientQuery) use ($authUser) {
                $clientQuery
                    ->where('nfr', false);

                // Админ портала видит все демо (раньше только пользователи 1 и 11).
                if ((int)$authUser->id === 11 || (int)$authUser->id === 1 || ClientAccess::isAdmin($authUser)) {
                    return;
                }

                $partnerId = (int)$authUser->id;
                $countryId = (int)($authUser->country_id ?? 0);

                $clientQuery->where(function (Builder $accessQuery) use ($partnerId, $countryId): void {
                    $accessQuery->where('partner_id', $partnerId);

                    if ($countryId > 0) {
                        $accessQuery->orWhere(function (Builder $countryQuery) use ($countryId): void {
                            $countryQuery
                                ->where('country_id', $countryId)
                                ->whereNull('partner_id');
                        });
                    }
                });
            });

        if ($request->filled('country')) {
            $countryId = (int)$request->query('country');
            $organizationsQuery->whereHas('client', function (Builder $clientQuery) use ($countryId): void {
                $clientQuery->where('country_id', $countryId);
            });
        }

        if ($request->filled('partner')) {
            $partnerId = (int)$request->query('partner');
            $organizationsQuery->whereHas('client', function (Builder $clientQuery) use ($partnerId): void {
                $clientQuery->where('partner_id', $partnerId);
            });
        }

        if ($request->query('status') !== null && $request->query('status') !== '') {
            $isActiveDemo = (bool)$request->query('status');
            $cutoff = now()->subDays(14);
            $organizationsQuery->whereHas('client', function (Builder $clientQuery) use ($isActiveDemo, $cutoff): void {
                if ($isActiveDemo) {
                    $clientQuery->where('created_at', '>', $cutoff);
                    return;
                }

                $clientQuery->where('created_at', '<=', $cutoff);
            });
        }

        if ($request->filled('date_from')) {
            $demoEndsFrom = Carbon::parse((string)$request->query('date_from'))->subWeeks(2)->startOfDay();
            $organizationsQuery->whereHas('client', function (Builder $clientQuery) use ($demoEndsFrom): void {
                $clientQuery->where('created_at', '>=', $demoEndsFrom);
            });
        }

        if ($request->filled('date_to')) {
            $demoEndsTo = Carbon::parse((string)$request->query('date_to'))->subWeeks(2)->endOfDay();
            $organizationsQuery->whereHas('client', function (Builder $clientQuery) use ($demoEndsTo): void {
                $clientQuery->where('created_at', '<=', $demoEndsTo);
            });
        }

        if ($request->filled('create_at_from')) {
            $createdFrom = Carbon::parse((string)$request->query('create_at_from'))->startOfDay();
            $organizationsQuery->whereHas('client', function (Builder $clientQuery) use ($createdFrom): void {
                $clientQuery->where('created_at', '>=', $createdFrom);
            });
        }

        if ($request->filled('create_at_to')) {
            $createdTo = Carbon::parse((string)$request->query('create_at_to'))->endOfDay();
            $organizationsQuery->whereHas('client', function (Builder $clientQuery) use ($createdTo): void {
                $clientQuery->where('created_at', '<=', $createdTo);
            });
        }

        $search = trim((string)$request->query('search', ''));
        if ($search !== '') {
            $this->applyV2OrganizationSearch($organizationsQuery, $search);
        }

        $health = (string) $request->query('health', '');
        if (in_array($health, ClientHealthSnapshot::COLOR_ORDER, true)) {
            $healthDate = ClientHealthSnapshot::query()->max('date');
            if ($healthDate === null) {
                $organizationsQuery->whereRaw('1 = 0');
            } else {
                $organizationsQuery->whereIn('client_id', ClientHealthSnapshot::query()
                    ->whereDate('date', $healthDate)
                    ->where('client_type', 'demo')
                    ->where('color', $health)
                    ->select('client_id'));
            }
        }

        $this->applyDemoOrganizationSorting($organizationsQuery, $request);

        $organizations = $organizationsQuery
            ->paginate(50)
            ->withQueryString();

        $this->hydrateRealBalances($organizations);
        $this->hydrateDemoValidateDates($organizations);

        return response()->json([
            'organizations' => $organizations,
        ]);
    }


    public function showV2(Organization $organization): JsonResponse
    {
        abort_unless(ClientAccess::canViewOrganization(auth()->user(), $organization), 404);

        $organization->load([
            'client:id,name,email,phone,sub_domain,last_activity,is_active,is_demo,partner_id,country_id,manager_id,created_at',
            'client.country:id,name,currency_id',
            'client.country.currency:id,name,symbol_code',
            'client.partner:id,name'
        ]);


        $connectedServices = ConnectedClientServices::query()
            ->where('client_id', (int)$organization->id)
            ->with([
                'tariff:id,name',
                'offerCurrency:id,name,symbol_code',
            ])
            ->orderBy('date')
            ->get();

        $connectionStatusHistory = OrganizationConnectionStatus::query()
            ->where('organization_id', (int)$organization->id)
            ->with([
                'author:id,name',
                'commercialOffer:id,request_type',
                'dayClosing:id,doc_number,date',
            ])
            ->orderByDesc('status_date')
            ->orderByDesc('id')
            ->get();

        $tx = request('tx');
        $balanceOperations = ClientBalance::query()
            ->where('organization_id', (int)$organization->id)
            ->with('currency:id,name,symbol_code')
            ->when(in_array($tx, ['income', 'outcome'], true), fn ($q) => $q->where('type', $tx))
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate(100)
            ->withQueryString();

        $realBalance = $this->calculateRealBalance($organization);

        $integrationLogs = IntegrationActionLog::query()
            ->where(function ($query) use ($organization): void {
                $query->where('organization_id', (int)$organization->id);

                if ($organization->client_id) {
                    $query->orWhere('client_id', (int)$organization->client_id);
                }
            })
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        return response()->json([
            'organization' => $organization,
            'connected_services' => $connectedServices,
            'connection_status_history' => $connectionStatusHistory,
            'balance_operations' => $balanceOperations->items(),
            'balance_operations_meta' => [
                'current_page' => $balanceOperations->currentPage(),
                'last_page' => $balanceOperations->lastPage(),
                'per_page' => $balanceOperations->perPage(),
                'total' => $balanceOperations->total(),
                'from' => $balanceOperations->firstItem(),
                'to' => $balanceOperations->lastItem(),
            ],
            'real_balance' => $realBalance,
            'integration_logs' => $integrationLogs,
        ]);
    }

    public function becomePartner(Organization $organization): JsonResponse
    {
        $authUser = auth()->user();
        $organization->load('client:id,is_demo,partner_id,country_id');

        if (!$organization->client || !$organization->client->is_demo) {
            return response()->json([
                'message' => 'Партнером можно стать только для демо-клиента.',
            ], 422);
        }

        if ($organization->client->partner_id !== null) {
            return response()->json([
                'message' => 'У этого клиента уже есть партнер.',
            ], 422);
        }

        if ((int)$authUser->id !== 11 && (int)($authUser->country_id ?? 0) !== (int)$organization->client->country_id) {
            return response()->json([
                'message' => 'Этот демо-клиент относится к другой стране.',
            ], 403);
        }

        $organization->client->partner_id = (int)$authUser->id;
        $organization->client->save();

        return response()->json([
            'success' => true,
            'message' => 'Вы стали партнером этого демо-клиента.',
        ]);
    }

    public function tariffInfo(Organization $organization)
    {
        $transaction = Transaction::where('organization_id', $organization->id)->first();

        $client = $organization->client;

        $tariffPrice = $client->tariffPrice;

        $currentMonth = Carbon::now();

        $daysInMonth = $currentMonth->daysInMonth;

        $sum = $tariffPrice->tariff_price / $daysInMonth;

        $saleTariffPrice = 0;

        $saleService = new SaleService();
        $activeSales = $saleService->getActiveSales();
        foreach ($activeSales as $activeSale) {
            if ($activeSale->min_months != 12) {
                continue;
            }
            if ($activeSale->apply_to == 'progressive') {
                $saleTariffPrice = $tariffPrice->tariff_price * ($activeSale->amount / 100) * 12;
            }
        }

        $days = $client->is_demo ? 14 : ($organization->balance + $saleTariffPrice) / round($sum, 7);

        $startDate = $client->is_demo ? $client->created_at : $transaction->created_at;

        $endDate = Carbon::now()->addDays($days);

        return [
            'name' => $tariffPrice->tariff?->name,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'users_count' => $tariffPrice->tariff->user_count,
            'price' => $tariffPrice->tariff_price,
            'balance' => $organization->balance,
//            'license_price' => $tariffPrice->license_price,
            'id' => $tariffPrice->id,
            'country' => $client->country,
            'is_demo' => $client->is_demo,
            'days_left' => (int)$days
        ];
    }

    public function getLegalInfo(Organization $organization)
    {
        return [
            'legal_name' => $organization->legal_name,
            'legal_legal_address' => $organization->legal_address,
            'legal_INN' => $organization->INN,
            'legal_phone' => $organization->phone,
            'legal_director' => $organization->director,
            // Лицевой счёт для назначения платежа в счёте, который печатает CRM.
            'order_number' => $organization->order_number,
        ];
    }

    public function addLegalInfo(Organization $organization, LegalInfoRequest $request)
    {
        return $this->repository->addLegalInfo($organization, $request->validated());
    }

    public function addOrganization(StoreRequest $request)
    {
        $data = $request->validated();
        $data['sub_domain'] = parse_url($request->fullUrl(), PHP_URL_HOST);

        $organization = $this->repository->addOrganization($data);

        // CRM создаёт у себя организацию после этого ответа, поэтому шлём номер с задержкой.
        SendBillingNumberJob::dispatch((int) $organization->id)->delay(30);

        return [
            'organization' => $organization,
            'tariff_id' => $organization->client->tariff_id
        ];
    }

    private function applyV2ClientFilters(
        Builder $query,
        Request $request
    ): void
    {


        $clientType = trim((string)$request->query('clientType', ''));
        if ($clientType === 'Клиенты') {
            $query->where('nfr', false);
        } elseif ($clientType === 'Партнеры') {
            $query->where('nfr', true);
        }

        $statusRaw = $request->query('status');
        if ($statusRaw !== null && $statusRaw !== '') {
            $query->where('is_active', (bool)$statusRaw);
        }

        $tariffId = (int)$request->query('tariff', 0);
        if ($tariffId > 0) {
//            $query->where('tariff_id', $tariffId);
        }
    }

    private function applyV2OrganizationSearch(Builder $query, string $search): void
    {
        $searchTerm = '%' . $search . '%';
        $digits = preg_replace('/\D+/', '', $search);
        $digits = is_string($digits) ? $digits : '';

        $query->where(function (Builder $builder) use ($searchTerm, $digits): void {
            $builder
                ->where('name', 'like', $searchTerm)
                ->orWhere('phone', 'like', $searchTerm)
                ->orWhere('email', 'like', $searchTerm)
                ->orWhereHas('client', function (Builder $clientQuery) use ($searchTerm): void {
                    $clientQuery
                        ->where('name', 'like', $searchTerm)
                        ->orWhere('email', 'like', $searchTerm)
                        ->orWhere('phone', 'like', $searchTerm)
                        ->orWhere('sub_domain', 'like', $searchTerm);
                });

            if ($digits !== '') {
                $builder->orWhere('order_number', 'like', '%' . $digits . '%');
                if (strlen($digits) < 9) {
                    $builder->orWhere('order_number', 'like', '%' . Organization::formatOrderNumber((int)$digits) . '%');
                }
            }
        });
    }

    private function applyDemoOrganizationSorting(Builder $query, Request $request): void
    {
        $sort = (string)$request->query('sort', '');
        $direction = strtolower((string)$request->query('direction', 'asc')) === 'desc' ? 'desc' : 'asc';

        match ($sort) {
            'order_number' => $query->orderBy('organizations.order_number', $direction),
            'name' => $query->orderBy('organizations.name', $direction),
            'phone' => $query->orderBy('organizations.phone', $direction),
            'created_at' => $query->orderBy('organizations.created_at', $direction),
            'email' => $query->orderBy($this->clientColumnSubquery('clients.email'), $direction),
            'country' => $query->orderBy($this->clientColumnSubquery('countries.name', true), $direction),
            'tariff' => $query->orderBy($this->tariffNameSubquery(), $direction),
            'users_count' => $query->orderBy($this->usersCountSubquery(), $direction),
            'balance' => $query->orderBy($this->balanceSubquery(), $direction),
            'valid_until' => $query->orderBy($this->clientColumnSubquery('clients.created_at'), $direction),
            'last_activity' => $query->orderBy($this->clientColumnSubquery('clients.last_activity'), $direction),
            'status' => $query->orderBy($this->demoStatusSubquery(), $direction),
            'partner' => $query->orderBy($this->clientColumnSubquery('partners.name', false, true), $direction),
            'sub_domain' => $query->orderBy($this->clientColumnSubquery('clients.sub_domain'), $direction),
            default => $query->orderByDesc('organizations.id'),
        };

        if ($sort !== '') {
            $query->orderBy('organizations.id');
        }
    }

    private function clientColumnSubquery(string $column, bool $joinCountry = false, bool $joinPartner = false)
    {
        $query = DB::table('clients')
            ->whereColumn('clients.id', 'organizations.client_id')
            ->limit(1);

        if ($joinCountry) {
            $query->leftJoin('countries', 'countries.id', '=', 'clients.country_id');
        }

        if ($joinPartner) {
            $query->leftJoin('users as partners', 'partners.id', '=', 'clients.partner_id');
        }

        return $query->select($column);
    }

    private function tariffNameSubquery()
    {
        return DB::table('connected_client_services')
            ->join('tariffs', 'tariffs.id', '=', 'connected_client_services.tariff_id')
            ->whereColumn('connected_client_services.client_id', 'organizations.id')
            ->where('tariffs.is_tariff', true)
            ->orderBy('connected_client_services.id')
            ->limit(1)
            ->select('tariffs.name');
    }

    private function usersCountSubquery()
    {
        return DB::table('connected_client_services')
            ->join('tariffs', 'tariffs.id', '=', 'connected_client_services.tariff_id')
            ->whereColumn('connected_client_services.client_id', 'organizations.id')
            ->selectRaw("
                COALESCE(SUM(
                    CASE
                        WHEN tariffs.is_tariff = 1 THEN tariffs.user_count
                        WHEN tariffs.is_extra_user = 1 THEN COALESCE(connected_client_services.quantity, 1) * COALESCE(tariffs.user_count, 1)
                        ELSE 0
                    END
                ), 0)
            ");
    }

    private function balanceSubquery()
    {
        $clientCurrencySubquery = "
            SELECT countries.currency_id
            FROM clients
            LEFT JOIN countries ON countries.id = clients.country_id
            WHERE clients.id = organizations.client_id
            LIMIT 1
        ";

        return DB::table('client_balances')
            ->whereColumn('client_balances.organization_id', 'organizations.id')
            ->whereRaw("
                (
                    client_balances.currency_id = ($clientCurrencySubquery)
                    OR NOT EXISTS (
                        SELECT 1
                        FROM client_balances AS same_currency_balances
                        WHERE same_currency_balances.organization_id = organizations.id
                          AND same_currency_balances.currency_id = ($clientCurrencySubquery)
                    )
                )
            ")
            ->selectRaw("
                COALESCE(SUM(
                    CASE
                        WHEN client_balances.type = 'income' THEN client_balances.sum
                        WHEN client_balances.type = 'outcome' THEN -client_balances.sum
                        ELSE 0
                    END
                ), 0)
            ");
    }

    private function demoStatusSubquery()
    {
        $cutoff = now()->subDays(14)->format('Y-m-d H:i:s');

        return DB::table('clients')
            ->whereColumn('clients.id', 'organizations.client_id')
            ->limit(1)
            ->selectRaw("CASE WHEN clients.created_at > '{$cutoff}' THEN 1 ELSE 0 END");
    }

    /**
     * Adds computed `real_balance` attribute for every organization item.
     *
     * Repository methods may return either Eloquent Collection (indexV2, demo)
     * or LengthAwarePaginator (active/inActive/nfr). Support both to keep APIs stable.
     */
    private function hydrateRealBalances(Collection|LengthAwarePaginator $organizations): void
    {
        $items = $organizations instanceof LengthAwarePaginator
            ? $organizations->getCollection()
            : $organizations;

        if ($items->isEmpty()) {
            return;
        }

        $organizationIds = $items->pluck('id')->map(fn($id) => (int)$id)->all();

        $balanceByOrganization = ClientBalance::query()
            ->selectRaw("
                organization_id,
                currency_id,
                COALESCE(SUM(CASE WHEN type = 'income' THEN sum ELSE 0 END), 0) AS total_income,
                COALESCE(SUM(CASE WHEN type = 'outcome' THEN sum ELSE 0 END), 0) AS total_outcome
            ")
            ->whereIn('organization_id', $organizationIds)
            ->groupBy('organization_id', 'currency_id')
            ->get()
            ->groupBy('organization_id');

        foreach ($items as $organization) {
            $rows = $balanceByOrganization->get((int)$organization->id, collect());
            $targetCurrencyId = (int)($organization->client?->country?->currency_id ?? 0);

            if ($targetCurrencyId > 0) {
                $sameCurrencyRows = $rows->where('currency_id', $targetCurrencyId)->values();
                if ($sameCurrencyRows->isNotEmpty()) {
                    $rows = $sameCurrencyRows;
                }
            }

            $income = (float)$rows->sum('total_income');
            $outcome = (float)$rows->sum('total_outcome');

            $organization->setAttribute('real_balance', round($income - $outcome, 4));
        }

        if ($organizations instanceof LengthAwarePaginator) {
            $organizations->setCollection($items);
        }
    }

    private function hydrateDemoValidateDates(Collection|LengthAwarePaginator $organizations): void
    {
        $items = $organizations instanceof LengthAwarePaginator
            ? $organizations->getCollection()
            : $organizations;

        foreach ($items as $organization) {
            if (!$organization->client || !$organization->client->is_demo) {
                continue;
            }

            $organization->client->setAttribute(
                'validate_date',
                optional($organization->client->created_at)->copy()?->addWeeks(2)
            );
        }

        if ($organizations instanceof LengthAwarePaginator) {
            $organizations->setCollection($items);
        }
    }

    private function calculateRealBalance(Organization $organization): float
    {
        $query = ClientBalance::query()->where('organization_id', (int) $organization->id);
        $targetCurrencyId = (int) ($organization->client?->country?->currency_id ?? 0);

        if ($targetCurrencyId > 0 && (clone $query)->where('currency_id', $targetCurrencyId)->exists()) {
            $query->where('currency_id', $targetCurrencyId);
        }

        $income = (float) (clone $query)->where('type', 'income')->sum('sum');
        $outcome = (float) (clone $query)->where('type', 'outcome')->sum('sum');

        return round($income - $outcome, 4);
    }

}
