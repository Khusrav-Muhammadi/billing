<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Exceptions\CurrencyRateMissingException;
use App\Models\Client;
use App\Models\CommercialOffer;
use App\Models\CommercialOfferItem;
use App\Models\ConnectedClientServices;
use App\Models\Currency;
use App\Models\CurrencyRate;
use App\Models\ExchangeRate;
use App\Models\ExtraUserPriceTier;
use App\Models\ImplementationDiscountCap;
use App\Models\Organization;
use App\Models\PartnerProcent;
use App\Models\Tariff;
use App\Models\TariffCurrency;
use App\Models\User;
use App\Services\CommercialOffers\CommercialOfferListFilter;
use App\Services\CommercialOffers\UnpaidCommercialOfferDeletionService;
use App\Support\ClientAccess;
use App\Services\Discounts\ClientDiscountService;
use App\Services\Payment\CardPaymentCurrencyService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class CommercialFooferController extends Controller
{
    private const REQUEST_TYPES = [
        'connection',
        'connection_extra_services',
        'renewal',
        'renewal_no_changes',
    ];

    public function offers(Request $request): JsonResponse
    {
        $perPage = (int)$request->query('per_page', 20);
        $perPage = max(1, min(100, $perPage));

        $filters = $this->resolveOfferListFilters($request);
        $filterService = app(CommercialOfferListFilter::class);

        $query = $this->ownedOffersQuery()
            ->with([
                'tariff:id,name',
                'organization:id,name,phone,email,order_number',
                'partner:id,name',
                'latestOfferStatus' => static function ($query) {
                    $query->select([
                        'commercial_offer_statuses.id',
                        'commercial_offer_statuses.commercial_offer_id',
                        'commercial_offer_statuses.status',
                        'commercial_offer_statuses.status_date',
                        'commercial_offer_statuses.payment_method',
                    ]);
                },
            ]);

        // search обрабатываем отдельно — API-поиск шире, чем в admin filter
        $filterService->apply($query, array_merge($filters, ['search' => '']));

        $search = (string) ($filters['search'] ?? '');
        if ($search !== '') {
            $this->applyOfferSearch($query, $search);
        }

        $offers = $query
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        return response()->json($offers);
    }

    private function resolveOfferListFilters(Request $request): array
    {
        return [
            'partner_id' => (int) $request->query('partner_id', 0),
            'request_type' => trim((string) $request->query('request_type', '')),
            'tariff_id' => (int) $request->query('tariff_id', 0),
            'period_months' => (int) $request->query('period_months', 0),
            'date_from' => trim((string) $request->query('date_from', '')),
            'date_to' => trim((string) $request->query('date_to', '')),
            'operation_status' => trim((string) $request->query('operation_status', '')),
            'search' => trim((string) $request->query('search', '')),
        ];
    }

    private function applyOfferSearch(Builder $query, string $search): void
    {
        $searchTerm = '%' . $search . '%';
        $digits = preg_replace('/\D+/', '', $search);
        $digits = is_string($digits) ? $digits : '';

        $query->where(function (Builder $builder) use ($search, $searchTerm, $digits): void {
            $builder
                ->where('commercial_offers.client_name', 'like', $searchTerm)
                ->orWhere('commercial_offers.client_phone', 'like', $searchTerm)
                ->orWhere('commercial_offers.client_email', 'like', $searchTerm)
                ->orWhere('commercial_offers.partner_name', 'like', $searchTerm)
                ->orWhere('commercial_offers.partner_phone', 'like', $searchTerm)
                ->orWhere('commercial_offers.partner_email', 'like', $searchTerm)
                ->orWhere('commercial_offers.manager_name', 'like', $searchTerm)
                ->orWhere('commercial_offers.status', 'like', $searchTerm)
                ->orWhere('commercial_offers.request_type', 'like', $searchTerm)
                ->orWhereHas('organization', function (Builder $organizationQuery) use ($searchTerm, $digits): void {
                    $organizationQuery
                        ->where('name', 'like', $searchTerm)
                        ->orWhere('phone', 'like', $searchTerm)
                        ->orWhere('email', 'like', $searchTerm)
                        ->orWhere('order_number', 'like', $searchTerm)
                        ->orWhereHas('client', function (Builder $clientQuery) use ($searchTerm): void {
                            $clientQuery
                                ->where('name', 'like', $searchTerm)
                                ->orWhere('email', 'like', $searchTerm)
                                ->orWhere('phone', 'like', $searchTerm)
                                ->orWhere('sub_domain', 'like', $searchTerm)
                                ->orWhere('contact_person', 'like', $searchTerm);
                        });

                    if ($digits !== '') {
                        $organizationQuery->orWhere('order_number', 'like', '%' . $digits . '%');

                        if (strlen($digits) < 9) {
                            $organizationQuery->orWhere('order_number', 'like', '%' . Organization::formatOrderNumber((int)$digits) . '%');
                        }
                    }
                })
                ->orWhereHas('partner', function (Builder $partnerQuery) use ($searchTerm): void {
                    $partnerQuery
                        ->where('name', 'like', $searchTerm)
                        ->orWhere('email', 'like', $searchTerm)
                        ->orWhere('phone', 'like', $searchTerm);
                })
                ->orWhereHas('tariff', function (Builder $tariffQuery) use ($searchTerm): void {
                    $tariffQuery->where('name', 'like', $searchTerm);
                });

            if ($digits !== '') {
                $builder
                    ->orWhere('commercial_offers.client_phone', 'like', '%' . $digits . '%')
                    ->orWhere('commercial_offers.partner_phone', 'like', '%' . $digits . '%');
            }

            if (ctype_digit($search)) {
                $builder->orWhereKey((int)$search);
            }
        });
    }

    public function index(Request $request): JsonResponse
    {
        $asOfTs = $this->getAsOfTs($request);
        // Цены выбранной свободной организации нужны генератору после поиска по номеру заказа
        // (портал зовёт сюда уже с organization_id). store() её тоже принимает.
        $clients = $this->buildOrganizationsForCurrentUser($request, true);
        $organizationIds = collect($clients)
            ->map(static fn($row): int => (int)data_get($row, 'id', 0))
            ->filter(static fn(int $id): bool => $id > 0)
            ->values()
            ->all();
        $allowedOrganizationIds = array_values(array_filter($organizationIds, static fn(int $id): bool => $id > 0));

        $config = $this->buildCommercialConfig($asOfTs);
        $clientPrices = $this->buildClientPricesForOrganizations($asOfTs, $organizationIds);
        $organizationId = (int)$request->query('organization_id', 0);
        if ($organizationId > 0) {
            if (!in_array($organizationId, $allowedOrganizationIds, true)) {
                return response()->json([
                    'message' => 'Организация не найдена или недоступна.',
                ], 403);
            }

            $config = $this->applyOrganizationOverridesToConfig(
                $config,
                (array)($clientPrices[$organizationId] ?? [])
            );
        }

        return response()->json([
            'organization_id' => $organizationId > 0 ? $organizationId : null,
            'config' => $config,
            'client_prices' => $clientPrices,
            'ai_tariff_plans' => app(\App\Services\Ai\AiTariffPlanCatalogService::class)->forCommercialOffer(
                $asOfTs > 0 ? date('Y-m-d', $asOfTs) : null
            ),
        ]);
    }

    /**
     * GET /api/crm/kp-config?date= — прайс для генератора КП (kp.shamcrm.com).
     *
     * Вызывает только CRM (crm.token): генератор открывается из CRM с токеном сотрудника,
     * CRM проверяет его и идёт сюда с сервисным токеном. Отдаём общий каталог в формате
     * бывшего открытого get/application-data, но без client_prices: генератор их не применял
     * (organization_id не передавал), а открытый маршрут отдавал в них цены всех организаций.
     * Пользователя биллинга здесь нет, поэтому каталог тот же, что видел открытый маршрут.
     */
    public function crmKpConfig(Request $request): JsonResponse
    {
        $asOfTs = $this->getAsOfTs($request);

        return response()->json([
            'organization_id' => null,
            'config' => $this->buildCommercialConfig($asOfTs),
            'client_prices' => (object) [],
            'ai_tariff_plans' => app(\App\Services\Ai\AiTariffPlanCatalogService::class)->forCommercialOffer(
                $asOfTs > 0 ? date('Y-m-d', $asOfTs) : null
            ),
        ]);
    }

    public function organizations(Request $request): JsonResponse
    {
        // Телефон свободной организации по одному id отдаём, только если партнёр и так видит её карточку
        // (демо в его стране); иначе нужен точный номер заказа.
        $organizationId = (int)$request->query('organization_id', 0);
        $allowFreeById = false;
        if ($organizationId > 0) {
            $organization = Organization::query()->with('client')->find($organizationId);
            $allowFreeById = $organization !== null
                && ClientAccess::canViewOrganization(Auth::user(), $organization);
        }

        $organizations = $this->buildOrganizationsForCurrentUser($request, $allowFreeById);

        return response()->json([
            'organizations' => $organizations
        ]);
    }

    public function partners(Request $request): JsonResponse
    {
        return response()->json([
            'partners' => $this->buildCurrentPartnerRows($request, $this->getAsOfTs($request)),
        ]);
    }

    public function show(CommercialOffer $commercialOffer): JsonResponse
    {
        $offer = $this->ownedOffersQuery()
            ->whereKey($commercialOffer->id)
            ->with([
                'items:id,commercial_offer_id,tariff_id,quantity,unit_price,months,discount_percent,partner_percent,total_price',
                'items.tariff:id,name,is_tariff,is_extra_user,can_increase,parent_tariff_id',
                'tariff:id,name',
                'organization:id,name,phone,email,order_number',
                'partner:id,name,phone,email,payment_methods',
                'payment:id,payment_type',
                'aiItems.plan:id,name,category',
                'latestOfferStatus' => static function ($query) {
                    $query->select([
                        'commercial_offer_statuses.id',
                        'commercial_offer_statuses.commercial_offer_id',
                        'commercial_offer_statuses.status',
                        'commercial_offer_statuses.status_date',
                        'commercial_offer_statuses.payment_method',
                        'commercial_offer_statuses.account_id',
                        'commercial_offer_statuses.payment_order_number',
                        'commercial_offer_statuses.author_id',
                    ]);
                },
            ])
            ->firstOrFail();

        return response()->json([
            'offer' => [
                'id' => $offer->id,
                'locked' => $offer->locked_at !== null,
                'status' => (string)($offer->status ?? 'draft'),
                'latest_status' => (string)($offer->latestOfferStatus?->status ?? $offer->status ?? 'draft'),
                'payment_type' => (string)($offer->payment?->payment_type ?? ''),
                'payment_link' => (string)($offer->payment_link ?? ''),
                'organization' => $this->buildOrganizationSnapshot($offer->organization),
                'payload' => $this->buildOfferPayload($offer),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        // Партнёр с неодобренной заявкой (портал partners.shamcrm.com) не может создавать КП.
        $authUser = Auth::user();
        if ($authUser && $authUser->role === 'partner' && ($authUser->approval_status ?? 'approved') !== 'approved') {
            return response()->json(['message' => 'Заявка партнёра ещё не одобрена.'], 403);
        }

        $validated = $request->validate([
            'offer_id' => ['nullable', 'integer', 'exists:commercial_offers,id'],
            'organization_id' => ['required', 'integer', 'exists:organizations,id'],
            'payload' => ['required', 'string'],
        ]);

        $payload = json_decode((string)$validated['payload'], true);
        if (!is_array($payload)) {
            throw ValidationException::withMessages([
                'payload' => 'Некорректный формат данных КП.',
            ]);
        }

        $offer = DB::transaction(function () use ($validated, $payload) {
            $offerId = isset($validated['offer_id']) ? (int)$validated['offer_id'] : null;
            $organizationId = (int)$validated['organization_id'];

            // КП только на свою организацию (как в списке application-data/organizations):
            // иначе партнёр мог оформить подключение чужого клиента на себя.
            $organizationQuery = Organization::query()->with('client:id,phone,email,partner_id');
            if (!\App\Support\ClientAccess::isAdmin(Auth::user())) {
                $this->applyCurrentUserOrganizationScope($organizationQuery);
            }
            $organization = $organizationQuery->find($organizationId);
            if (!$organization) {
                throw ValidationException::withMessages([
                    'organization_id' => 'Эта организация закреплена за другим партнёром.',
                ]);
            }

            if ($offerId) {
                $offer = $this->ownedOffersQuery()->lockForUpdate()->findOrFail($offerId);
                if ($offer->locked_at) {
                    throw ValidationException::withMessages([
                        'offer_id' => 'КП заблокировано и не может быть изменено.',
                    ]);
                }
            } else {
                $offer = new CommercialOffer();
                $offer->created_by = Auth::id();
            }

            $requestType = $this->normalizeRequestType((string)data_get($payload, 'request_type', 'connection'));

            $selectedTariffId = $this->toNullableInt(data_get($payload, 'selected_tariff_id'));
            if (!$selectedTariffId) {
                $selectedTariffId = $this->extractTariffIdFromKey((string)data_get($payload, 'selected_tariff_key', ''));
            }

            $tariff = null;
            if ($selectedTariffId) {
                $tariff = Tariff::query()->select('id', 'name')->find($selectedTariffId);
            }

            $partnerId = (int)Auth::id();
            $partner = User::query()
                ->select('id', 'name', 'phone', 'email')
                ->find($partnerId);

            $clientName = (string)($organization->name ?? data_get($payload, 'client_name', ''));
            $clientPhone = (string)($organization->phone ?: ($organization->client?->phone ?: data_get($payload, 'client_phone', '')));
            $clientEmail = (string)($organization->email ?: ($organization->client?->email ?: data_get($payload, 'client_email', '')));

            $partnerName = (string)(($partner?->name) ?: data_get($payload, 'partner_name', ''));
            $partnerPhone = (string)(($partner?->phone) ?: data_get($payload, 'partner_phone', ''));
            $partnerEmail = (string)(($partner?->email) ?: data_get($payload, 'partner_email', ''));

            $periodMonths = max(1, (int)data_get($payload, 'period_months', 6));
            $offerCurrencyCode = $this->toCurrencyCode(data_get($payload, 'currency', 'USD'));
            $payableCurrencyCode = $this->toCurrencyCode(data_get($payload, 'payable_currency', $offerCurrencyCode));
            try {
                $payable = app(CardPaymentCurrencyService::class)->normalizeSaved(
                    offerCurrency: $offerCurrencyCode,
                    payableCurrency: $payableCurrencyCode,
                    sentCurrency: $payableCurrencyCode,
                    sentTotal: $this->toDecimal(data_get($payload, 'payable_total', data_get($payload, 'grand_total', 0))),
                    sentRate: $this->toNullableDecimal(data_get($payload, 'conversion_rate')),
                    pricingDate: $this->toNullableDate(data_get($payload, 'pricing_date')),
                );
            } catch (CurrencyRateMissingException $e) {
                throw ValidationException::withMessages(['payload' => $e->getMessage()]);
            }

            app(ClientDiscountService::class)->forget($offer);
            $offer->fill([
                'organization_id' => $organization->id,
                'partner_id' => $partner?->id,
                'tariff_id' => $tariff?->id,
                'status' => 'draft',
                'request_type' => $requestType,
                'saved_at' => now(),
                'status_date' => $this->toNullableDate(data_get($payload, 'status_date')),
                'pricing_date' => $this->toNullableDate(data_get($payload, 'pricing_date')),
                'currency' => $offerCurrencyCode,
                'payable_currency' => $payableCurrencyCode,
                'card_payment_type' => (string)data_get($payload, 'card_payment_type', 'octo'),
                'period_months' => $periodMonths,
                'extra_users' => max(0, (int)data_get($payload, 'extra_users', 0)),
                'client_name' => $clientName,
                'client_phone' => $clientPhone,
                'client_email' => $clientEmail,
                'partner_name' => $partnerName !== '' ? $partnerName : null,
                'partner_phone' => $partnerPhone !== '' ? $partnerPhone : null,
                'partner_email' => $partnerEmail !== '' ? $partnerEmail : null,
                'payer_type' => (string)data_get($payload, 'payer.type', 'client'),
                'manager_name' => (string)data_get($payload, 'manager_name', ''),
                'original_total' => $this->toDecimal(data_get($payload, 'original_total', data_get($payload, 'grand_total', 0))),
                'monthly_total' => $this->toDecimal(data_get($payload, 'monthly_total', 0)),
                'period_total' => $this->toDecimal(data_get($payload, 'period_total', data_get($payload, 'grand_total', 0))),
                'grand_total' => $this->toDecimal(data_get($payload, 'grand_total', 0)),
                'payable_total' => $payable['payable_total'],
                'conversion_rate' => $payable['conversion_rate'],
            ]);

            if (Schema::hasColumn('commercial_offers', 'snapshot')) {
                // Сумма к оплате пересчитана выше, прежний пересчёт под карту больше не действует.
                $offer->snapshot = $this->mergeSnapshotImplementation(
                    Arr::except($this->normalizeOfferSnapshotValue($offer->snapshot) ?? [], CardPaymentCurrencyService::SNAPSHOT_KEY) ?: null,
                    data_get($payload, 'implementation')
                );
            }

            $offer->save();

            $rows = data_get($payload, 'items', []);
            if (!is_array($rows)) {
                $rows = [];
            }

            $offer->items()->delete();

            // Процент партнёра в строках КП приходит из браузера. Для партнёра ограничиваем его ставкой
            // из partner_procents на дату цен; админ может указать любой процент, но не больше 100.
            $isAdminUser = mb_strtolower(trim((string) (Auth::user()?->role ?? ''))) === 'admin';
            $pricingTs = $offer->pricing_date ? strtotime((string) $offer->pricing_date) : time();
            $contractPercents = $this->resolvePartnerPercents((int) ($offer->partner_id ?? 0), $pricingTs ?: time());

            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }

                $serviceKey = (string)data_get($row, 'service_key', '');
                $isImplementationLine = $this->isImplementationItemKey($serviceKey);
                // Внедрение / доп. услуги / AI — только в snapshot/ai_item, не в commercial_offer_items.
                if ($isImplementationLine || $this->isAiItemKey($serviceKey)) {
                    continue;
                }
                $tariffId = $this->toNullableInt(data_get($row, 'tariff_id'));
                if (!$tariffId) {
                    $tariffId = $this->extractTariffIdFromAnyKey($serviceKey);
                }

                if (!$tariffId) {
                    continue;
                }

                $itemTariff = Tariff::query()->select('id', 'is_one_time', 'is_external', 'is_tariff', 'is_extra_user')->find($tariffId);
                if (!$itemTariff) {
                    continue;
                }

                $quantity = max(1, (float)data_get($row, 'quantity', 1));
                $isOneTimeLine = (bool)($itemTariff->is_one_time ?? false);
                $isExternalLine = (bool)($itemTariff->is_external ?? false) || (bool)data_get($row, 'is_external', false);
                $months = max(1, (int)data_get($row, 'months', $periodMonths));
                if ($isOneTimeLine) {
                    $months = 1;
                }
                $totalPrice = $this->toDecimal(data_get($row, 'total_price', data_get($row, 'price', 0)));
                $unitPrice = $this->toDecimal(data_get($row, 'unit_price', 0));
                if ($isOneTimeLine && $unitPrice > 0) {
                    $totalPrice = $this->toDecimal($unitPrice * $quantity);
                }
                if ($totalPrice <= 0) {
                    continue;
                }
                if ($unitPrice <= 0) {
                    $unitPrice = $this->toDecimal($totalPrice / max(1, $quantity));
                }

                $partnerPercent = ($isExternalLine || $isImplementationLine)
                    ? 0.0
                    : max(0.0, min(100.0, $this->toDecimal(data_get($row, 'partner_percent', 0))));
                if (!$isAdminUser) {
                    $isTariffLine = (bool) ($itemTariff->is_tariff ?? false) && !(bool) ($itemTariff->is_extra_user ?? false);
                    $partnerPercent = min($partnerPercent, (float) ($isTariffLine ? $contractPercents['tariff'] : $contractPercents['pack']));
                }

                $offer->items()->create([
                    'tariff_id' => (int)$itemTariff->id,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'months' => $months,
                    'discount_percent' => max(0.0, min(100.0, $this->toDecimal(data_get($row, 'discount_percent', 0)))),
                    'partner_percent' => $partnerPercent,
                    'total_price' => $totalPrice,
                ]);
            }

            if ($offer->items()->count() === 0 && (float)$offer->grand_total <= 0) {
                throw ValidationException::withMessages([
                    'payload' => 'В КП нет позиций для сохранения.',
                ]);
            }

            $isBaseTariff = $tariff && Tariff::isBaseTariffName($tariff->name);
            app(\App\Services\Ai\CommercialOfferAiItemsSync::class)->sync(
                $offer,
                $payload,
                $organization,
                (bool) $isBaseTariff
            );

            return $offer;
        });

        $offer->load([
            'items:id,commercial_offer_id,tariff_id,quantity,unit_price,months,discount_percent,partner_percent,total_price',
            'items.tariff:id,name,is_tariff,is_extra_user,can_increase,parent_tariff_id',
            'tariff:id,name',
            'organization:id,name,phone,email,order_number',
            'partner:id,name,phone,email,payment_methods',
            'aiItems.plan:id,name,category',
        ]);

        return response()->json([
            'offer' => [
                'id' => $offer->id,
                'locked' => $offer->locked_at !== null,
                'organization' => $this->buildOrganizationSnapshot($offer->organization),
                'payload' => $this->buildOfferPayload($offer),
            ],
        ]);
    }

    public function update(Request $request, CommercialOffer $commercialOffer): JsonResponse
    {
        $request->merge(['offer_id' => $commercialOffer->id]);

        return $this->store($request);
    }

    public function destroy(CommercialOffer $commercialOffer, UnpaidCommercialOfferDeletionService $deletionService): JsonResponse
    {
        // Партнёр удаляет только свои КП (создал сам или указан партнёром), админ любые.
        $offer = $this->ownedOffersQuery()
            ->whereKey($commercialOffer->id)
            ->firstOrFail();

        // Оплаченные не удаляем: по ним уже есть реестры и деньги.
        if ($offer->isPaid()) {
            return response()->json([
                'message' => 'Нельзя удалить оплаченное подключение.',
            ], 422);
        }

        $deletionService->delete($offer);

        return response()->json([
            'message' => 'Подключение и связанные данные удалены.',
        ]);
    }

    public function connectionContext(Organization $organization): JsonResponse
    {
        // Подключения и баланс чужой организации партнёру не отдаём (раньше открывалось по любому id).
        if (!\App\Support\ClientAccess::isAdmin(Auth::user())) {
            $query = Organization::query()->whereKey($organization->id);
            $this->applyCurrentUserOrganizationScope($query);
            abort_unless($query->exists(), 404);
        }

        $columns = [
            'id',
            'partner_id',
            'tariff_id',
            'commercial_offer_id',
            'date',
        ];
        if (Schema::hasColumn('connected_client_services', 'quantity')) {
            $columns[] = 'quantity';
        }

        $rows = ConnectedClientServices::query()
            ->where('client_id', $organization->id)
            ->where('status', true)
            ->whereNotNull('date')
            ->whereDate('date', '<=', now()->toDateString())
            ->orderByDesc('id')
            ->get($columns);

        if ($rows->isEmpty()) {
            return response()->json([
                'has_successful_connection' => false,
                'has_active_connected_service' => false,
                'organization' => [
                    'id' => $organization->id,
                    'name' => $organization->name,
                    'order_number' => $organization->order_number,
                ],
                'message' => 'У этой организации нет подключения, сначала сделайте подключение.',
                'connection_create_url' => null,
            ]);
        }

        $tariffIds = $rows->pluck('tariff_id')
            ->filter()
            ->map(fn ($value) => (int) $value)
            ->unique()
            ->values()
            ->all();

        $tariffsById = Tariff::query()
            ->whereIn('id', $tariffIds)
            ->get(['id', 'name', 'is_tariff', 'is_extra_user', 'can_increase'])
            ->keyBy('id');

        $connectionRow = $rows->first(function ($row) use ($tariffsById) {
            $tariff = $tariffsById->get((int) $row->tariff_id);
            if (!$tariff) {
                return false;
            }

            return (bool) $tariff->is_tariff && !(bool) $tariff->is_extra_user;
        });

        if (!$connectionRow) {
            return response()->json([
                'has_successful_connection' => false,
                'has_active_connected_service' => true,
                'organization' => [
                    'id' => $organization->id,
                    'name' => $organization->name,
                    'order_number' => $organization->order_number,
                ],
                'message' => 'У этой организации нет подключения, сначала сделайте подключение.',
                'connection_create_url' => null,
            ]);
        }

        $selectedTariffId = (int) $connectionRow->tariff_id;
        $selectedServices = $this->buildSelectedServicesFromConnectedRows(
            $selectedTariffId,
            $rows,
            $tariffsById->all()
        );
        $extraUsers = $this->resolveExtraUsersFromConnectedRows(
            $rows,
            $tariffsById->all()
        );

        $partnerId = (int) ($organization->client?->partner_id ?? 0);
        if ($partnerId <= 0) {
            $partnerId = (int) ($connectionRow->partner_id ?? 0);
        }
        $partnerId = $partnerId > 0 ? $partnerId : null;

        $partnerName = null;
        if ($partnerId !== null) {
            $partnerName = User::query()
                ->where('id', $partnerId)
                ->whereRaw('LOWER(role) = ?', ['partner'])
                ->value('name');
        }

        return response()->json([
            'has_successful_connection' => true,
            'has_active_connected_service' => true,
            'organization' => [
                'id' => $organization->id,
                'name' => $organization->name,
                'order_number' => $organization->order_number,
            ],
            'connection_offer' => [
                'id' => $connectionRow->commercial_offer_id ? (int) $connectionRow->commercial_offer_id : null,
                'selected_tariff_key' => $selectedTariffId ? ('tariff-' . (int) $selectedTariffId) : null,
                'partner_id' => $partnerId,
                'partner_name' => $partnerName,
                'extra_users' => $extraUsers,
                'selected_services' => $selectedServices,
            ],
        ]);
    }

    private function resolveConnectedRowQuantity($row): int
    {
        $qty = $row->quantity ?? null;
        if ($qty === null) {
            return 1;
        }

        return max(1, (int)round((float)$qty));
    }

    private function buildSelectedServicesFromConnectedRows(
        ?int $selectedTariffId,
        $rows,
        array $tariffsById
    ): array {
        $selectedServices = [];
        $processedCountableKeys = [];

        foreach ($rows as $row) {
            $tariff = $tariffsById[(int) $row->tariff_id] ?? null;
            if (!$tariff) {
                continue;
            }

            if ((bool) $tariff->is_tariff || (bool) $tariff->is_extra_user) {
                continue;
            }

            $serviceKey = 'service-' . (int) $tariff->id;
            $quantity = $this->resolveConnectedRowQuantity($row);
            if ($quantity <= 0) {
                $quantity = 1;
            }

            $hasChannels = (bool) $tariff->can_increase;
            if ($hasChannels) {
                $countableKey = $this->buildConnectedCountableKey($row);
                if (isset($processedCountableKeys[$countableKey])) {
                    continue;
                }
                $processedCountableKeys[$countableKey] = true;

                $currentChannels = (int) data_get($selectedServices, $serviceKey . '.channels', 0);
                $selectedServices[$serviceKey] = [
                    'enabled' => true,
                    'channels' => $currentChannels + $quantity,
                ];
                continue;
            }

            $selectedServices[$serviceKey] = [
                'enabled' => true,
                'channels' => 1,
            ];
        }

        return $this->normalizeSelectedServices($selectedServices);
    }

    private function resolveExtraUsersFromConnectedRows($rows, array $tariffsById): int
    {
        $extraUsers = 0;
        $processedCountableKeys = [];

        foreach ($rows as $row) {
            $tariff = $tariffsById[(int) $row->tariff_id] ?? null;
            if (!$tariff || !(bool) $tariff->is_extra_user) {
                continue;
            }

            $countableKey = $this->buildConnectedCountableKey($row);
            if (isset($processedCountableKeys[$countableKey])) {
                continue;
            }
            $processedCountableKeys[$countableKey] = true;

            $extraUsers += $this->resolveConnectedRowQuantity($row);
        }

        return max(0, (int) $extraUsers);
    }

    private function buildConnectedCountableKey($row): string
    {
        $offerId = (int) ($row->commercial_offer_id ?? 0);
        $tariffId = (int) ($row->tariff_id ?? 0);
        if ($offerId > 0 && $tariffId > 0) {
            return $offerId . ':' . $tariffId;
        }

        return 'row:' . (int) ($row->id ?? 0);
    }

    private function getAsOfTs(Request $request): int
    {
        $raw = trim((string)$request->query('date', ''));
        $parsed = $this->parseDateToTs($raw);

        return $parsed ?? strtotime(date('Y-m-d'));
    }

    private function parseDateToTs(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        $raw = trim((string)$value);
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

    /**
     * Организации для генератора КП. Админ видит все. Партнёр и менеджер — только свои
     * (раньше список отдавал все организации с телефонами любому, кто вошёл по API).
     *
     * Свободную организацию (клиент без партнёра) партнёр может оформить на себя, как и в store(),
     * поэтому её отдаём только по точному номеру заказа или по id, если $allowFreeById.
     */
    private function buildOrganizationsForCurrentUser(Request $request, bool $allowFreeById = false): array
    {
        $search = trim((string)$request->query('order_number', $request->query('search', '')));
        $organizationId = (int)$request->query('organization_id', 0);

        $query = Organization::query();
        if (!ClientAccess::isAdmin(Auth::user())) {
            $includeFree = $search !== '' || ($organizationId > 0 && $allowFreeById);
            $this->applyCurrentUserOrganizationScope($query, $includeFree);
        }

        $organizations = $query
            ->select('id', 'name', 'phone', 'client_id', 'order_number', 'ai_gift_promo_used')
            ->with(['client.country.currency'])
            ->when($organizationId > 0, function (Builder $query) use ($organizationId) {
                $query->whereKey($organizationId);
            })
            ->when($search !== '', function (Builder $query) use ($search) {
                $query->where(function (Builder $q) use ($search) {
                    $q->where('order_number', $search);
                });
            })
            ->orderBy('name')
            ->get();

        $operationStartDates = $this->getOrganizationOperationStartDates(
            $organizations->pluck('id')->map(static fn($id): int => (int)$id)->all()
        );

        return $organizations
            ->map(static function ($o) use ($operationStartDates): array {
                $organizationId = (int)$o->id;

                return [
                    'id' => $organizationId,
                    'name' => (string)$o->name,
                    'email' => '',
                    'phone' => (string)($o->phone ?? ''),
                    'order_number' => (string)($o->order_number ?? ''),
                    'country_id' => data_get($o, 'client.country_id'),
                    'currency_id' => data_get($o, 'client.country.currency_id'),
                    'currency' => data_get($o, 'client.country.currency.symbol_code'),
                    'operation_start_date' => $operationStartDates[$organizationId] ?? null,
                    'ai_gift_promo_used' => (bool) ($o->ai_gift_promo_used ?? false),
                ];
            })
            ->values()
            ->all();
    }

    private function applyCurrentUserOrganizationScope(Builder $query, bool $includeFree = true): void
    {
        $user = Auth::user();
        if (!$user) {
            $query->whereRaw('1 = 0');
            return;
        }

        $userId = (int)$user->id;
        $role = mb_strtolower(trim((string)($user->role ?? '')));

        if ($role === 'partner') {
            $query->where(function (Builder $orgScope) use ($userId, $includeFree) {
                $orgScope
                    // Свой клиент или свободный (без партнёра): партнёр находит его по номеру заказа
                    // и оформляет подключение. Чужих клиентов по-прежнему не даём.
                    ->whereHas('client', function (Builder $clientQuery) use ($userId, $includeFree) {
                        $clientQuery->where(function (Builder $owner) use ($userId, $includeFree) {
                            $owner->where('partner_id', $userId);
                            if ($includeFree) {
                                $owner->orWhereNull('partner_id');
                            }
                        });
                    })
                    ->orWhereExists(function ($subQuery) use ($userId) {
                        $subQuery->selectRaw('1')
                            ->from('commercial_offers')
                            ->whereColumn('commercial_offers.organization_id', 'organizations.id')
                            ->where('commercial_offers.partner_id', $userId);
                    })
                    ->orWhereExists(function ($subQuery) use ($userId) {
                        $subQuery->selectRaw('1')
                            ->from('connected_client_services')
                            ->whereColumn('connected_client_services.client_id', 'organizations.id')
                            ->where('connected_client_services.partner_id', $userId);
                    });
            });

            return;
        }

        if ($role === 'manager') {
            $query->whereHas('client', function (Builder $clientQuery) use ($userId) {
                $clientQuery->where('manager_id', $userId);
            });
            return;
        }

        $query->whereRaw('1 = 0');
    }

    private function getOrganizationOperationStartDates(array $organizationIds): array
    {
        $ids = array_values(array_filter(array_map('intval', $organizationIds), static fn(int $id): bool => $id > 0));
        if (empty($ids)) {
            return [];
        }

        $rows = ConnectedClientServices::query()
            ->whereIn('client_id', $ids)
            ->where('status', true)
            ->select('client_id', DB::raw('MIN(`date`) as operation_start_at'))
            ->groupBy('client_id')
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $organizationId = (int)($row->client_id ?? 0);
            if ($organizationId <= 0) {
                continue;
            }

            $value = trim((string)($row->operation_start_at ?? ''));
            if ($value === '') {
                continue;
            }

            $ts = strtotime($value);
            if ($ts === false) {
                continue;
            }

            $result[$organizationId] = date('Y-m-d', $ts);
        }

        return $result;
    }

    private function applyCurrentUserClientScope(Builder $query): void
    {
        $user = Auth::user();
        if (!$user) {
            $query->whereRaw('1 = 0');
            return;
        }

        $userId = (int)$user->id;
        $role = mb_strtolower(trim((string)($user->role ?? '')));

        if ($role === 'partner') {
            $query->where('partner_id', $userId);
            return;
        }

        if ($role === 'manager') {
            $query->where('manager_id', $userId);
            return;
        }

        // For this endpoint we expose only data strictly tied to current user.
        $query->whereRaw('1 = 0');
    }

    private function buildCurrentPartnerRows(Request $request, int $asOfTs): array
    {
        $user = Auth::user();
        if (!$user) {
            return [];
        }

        $search = mb_strtolower(trim((string)$request->query('search', '')));
        $row = [
            'id' => (int)$user->id,
            'name' => (string)($user->name ?? ''),
            'email' => (string)($user->email ?? ''),
            'phone' => (string)($user->phone ?? ''),
        ];

        if ($search !== '') {
            $haystack = mb_strtolower(implode(' ', [
                (string)$row['name'],
                (string)$row['email'],
                (string)$row['phone'],
            ]));
            if (!str_contains($haystack, $search)) {
                return [];
            }
        }

        $percents = $this->resolvePartnerPercents((int)$user->id, $asOfTs);

        return [[
            'id' => (int)$user->id,
            'name' => (string)($user->name ?? ''),
            'email' => (string)($user->email ?? ''),
            'phone' => (string)($user->phone ?? ''),
            'procent_from_tariff' => (int)($percents['tariff'] ?? 0),
            'procent_from_pack' => (int)($percents['pack'] ?? 0),
            'has_implementation' => (bool)($user->has_implementation ?? false),
            'implementation_required' => Schema::hasColumn('users', 'implementation_required')
                ? (bool)($user->implementation_required ?? false)
                : false,
            'payment_methods' => $this->normalizePaymentMethods($user->payment_methods ?? null),
        ]];
    }

    private function resolvePartnerPercents(int $partnerId, int $asOfTs): array
    {
        if ($partnerId <= 0) {
            return ['tariff' => 0, 'pack' => 0];
        }

        $asOfDate = date('Y-m-d', $asOfTs);
        $row = PartnerProcent::query()
            ->where('partner_id', $partnerId)
            ->where(function (Builder $query) use ($asOfDate) {
                $query->whereNull('date')
                    ->orWhereDate('date', '<=', $asOfDate);
            })
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->first(['procent_from_tariff', 'procent_from_pack']);

        if (!$row) {
            return ['tariff' => 0, 'pack' => 0];
        }

        $tariff = (int)max(0, min(100, (int)($row->procent_from_tariff ?? 0)));
        $pack = (int)max(0, min(100, (int)($row->procent_from_pack ?? 0)));

        return [
            'tariff' => $tariff,
            'pack' => $pack,
        ];
    }

    private function normalizePaymentMethods(mixed $methods): array
    {
        $allowed = ['card', 'invoice', 'cash'];
        $defaults = ['card', 'invoice'];

        if (is_string($methods)) {
            $decoded = json_decode($methods, true);
            if (is_array($decoded)) {
                $methods = $decoded;
            }
        }

        if (!is_array($methods)) {
            return $defaults;
        }

        $set = [];
        foreach ($methods as $method) {
            $code = mb_strtolower(trim((string)$method));
            if (in_array($code, $allowed, true)) {
                $set[$code] = true;
            }
        }

        if (empty($set)) {
            return $defaults;
        }

        $ordered = [];
        foreach ($allowed as $method) {
            if (isset($set[$method])) {
                $ordered[] = $method;
            }
        }

        return $ordered;
    }

    private function buildCommercialConfig(int $asOfTs): array
    {
        $template = $this->readConfigTemplate();
        $templateTariffs = is_array(data_get($template, 'tariffs')) ? data_get($template, 'tariffs') : [];
        $visiblePartnerId = $this->currentPartnerId();

        $currencyRows = Currency::query()
            ->select('id', 'symbol_code', 'name')
            ->orderBy('id')
            ->get();

        $currencies = [];
        $currenciesById = [];
        foreach ($currencyRows as $currency) {
            $code = strtoupper(trim((string)$currency->symbol_code));
            if ($code === '') {
                continue;
            }
            $currencies[$code] = [
                'symbol' => $code === 'USD' ? '$' : $code,
                'name' => (string)$currency->name,
            ];
            $currenciesById[(string)$currency->id] = $code;
        }

        if (empty($currencies)) {
            $currencies = (array)data_get($template, 'currencies', [
                'USD' => ['symbol' => '$', 'name' => 'Доллар'],
                'UZS' => ['symbol' => 'UZS', 'name' => 'Сум'],
                'TJS' => ['symbol' => 'TJS', 'name' => 'Сомони'],
            ]);
        }

        if (empty($currenciesById)) {
            $currenciesById = [
                '1' => 'USD',
                '2' => 'UZS',
                '3' => 'TJS',
            ];
        }

        $currencyCodes = array_keys($currencies);
        $templateUsdRates = (array)data_get($template, 'usdRates', [
            'USD' => 1,
            'UZS' => 1,
            'TJS' => 1,
        ]);
        $dbUsdRates = $this->buildUsdRatesFromCurrencyRows($currencyRows, $asOfTs);
        $usdRates = $this->normalizeUsdRates(
            array_replace($templateUsdRates, $dbUsdRates),
            $currencyCodes
        );

        $tariffs = Tariff::query()
            ->where('is_tariff', true)
            ->forCommercialPartner($visiblePartnerId)
            ->where(function (Builder $query) {
                $query->whereNull('is_extra_user')->orWhere('is_extra_user', false);
            })
            ->with([
                'prices.currency:id,symbol_code',
                'includedServices:id,name,is_tariff,is_extra_user,can_increase',
            ])
            ->orderBy('id')
            ->get();

        $tariffCurrencyRows = TariffCurrency::query()
            ->whereIn('tariff_id', $tariffs->pluck('id')->all())
            ->get(['tariff_id', 'currency_id', 'tariff_price']);

        $tariffCurrencyMap = [];
        foreach ($tariffCurrencyRows as $row) {
            $tariffId = (int)$row->tariff_id;
            $currencyCode = (string)($currenciesById[(string)$row->currency_id] ?? '');
            $price = (float)$row->tariff_price;
            if ($tariffId <= 0 || $currencyCode === '' || $price <= 0) {
                continue;
            }
            $tariffCurrencyMap[$tariffId][$currencyCode] = round($price, 4);
        }

        $extraUserServicesByTariffId = Tariff::query()
            ->where('is_extra_user', true)
            ->forCommercialPartner($visiblePartnerId)
            ->with(['prices.currency:id,symbol_code'])
            ->get()
            ->groupBy('parent_tariff_id');

        $tariffsForJs = [];
        foreach ($tariffs as $tariff) {
            $endTs = $this->parseDateToTs($tariff->end_date);
            if ($endTs !== null && $endTs < $asOfTs) {
                continue;
            }

            $templateTariff = $this->findTemplateTariffData($templateTariffs, (string)$tariff->name);

            $pricesFromRows = $this->pickActivePrices(
                $this->filterBasePriceRows($tariff->prices),
                $asOfTs
            );
            $prices = array_replace(
                (array)($tariffCurrencyMap[(int)$tariff->id] ?? []),
                (array)data_get($templateTariff, 'prices', []),
                $pricesFromRows
            );
            $prices = $this->normalizeCurrencyPrices(
                $prices,
                $currencyCodes,
                $usdRates,
                round((float)($tariff->price ?? 0), 4)
            );
            if (empty($prices)) {
                continue;
            }

            $implementationPrices = $this->pickActivePrices(
                $this->filterImplementationPriceRows($tariff->prices),
                $asOfTs
            );
            $implementationPrices = $this->normalizeExplicitCurrencyPrices(
                $implementationPrices,
                $currencyCodes
            );

            $extraServices = $extraUserServicesByTariffId->get((int)$tariff->id);
            $extraUserTariffId = ($extraServices && $extraServices->isNotEmpty())
                ? (int)$extraServices->first()->id
                : null;

            $extraUserPrices = [];
            if ($extraServices) {
                foreach ($extraServices as $extraService) {
                    $candidate = $this->pickActivePrices(
                        $this->filterBasePriceRows($extraService->prices),
                        $asOfTs
                    );
                    foreach ($candidate as $currencyCode => $value) {
                        $extraUserPrices[$currencyCode] = (float)$value;
                    }
                }
            }

            if (empty($extraUserPrices)) {
                $extraUserPrices = $this->pickActivePrices(
                    $this->filterExtraUserPriceRows($tariff->prices),
                    $asOfTs
                );
            }

            $extraUserPrices = array_replace(
                (array)data_get($templateTariff, 'extraUserPrice', []),
                $extraUserPrices
            );
            $extraUserPrices = $this->normalizeCurrencyPrices(
                $extraUserPrices,
                $currencyCodes,
                $usdRates
            );

            $includedServices = [];
            $includedQuantities = [];
            $includedPaid = [];
            foreach ($tariff->includedServices as $includedService) {
                if (Tariff::isDedicatedTelegramChannelLine($includedService->name)) {
                    continue;
                }
                $serviceKey = 'service-' . (int)$includedService->id;
                $includedServices[] = $serviceKey;
                $includedQuantities[$serviceKey] = max(1, (int)($includedService->pivot?->quantity ?? 1));
                $includedPaid[$serviceKey] = (bool)($includedService->pivot?->is_paid ?? false);
            }

            $tariffsForJs['tariff-' . (int)$tariff->id] = [
                'id' => (int)$tariff->id,
                'name' => (string)$tariff->name,
                'category' => $tariff->category !== null && $tariff->category !== '' ? (string)$tariff->category : null,
                'isPublic' => (bool)($tariff->is_public ?? false),
                'partnerId' => $tariff->commercialPartnerId(),
                'users' => (int)($tariff->user_count ?? 0),
                'extraUserTariffId' => $extraUserTariffId,
                'prices' => $prices,
                'prices12Months' => array_map(static fn(float $v) => round($v * 0.85, 4), $prices),
                'suggestedImplementationPrice' => $implementationPrices,
                'extraUserPrice' => $extraUserPrices,
                'extraUserPrices' => $extraUserPrices,
                'extraUserPriceTiers' => $this->buildExtraUserPriceTiersForTariff(
                    (int)$tariff->id,
                    null,
                    $currenciesById,
                    $currencyCodes,
                    $asOfTs
                ),
                'includedServices' => $includedServices,
                'includedServiceQuantities' => $includedQuantities,
                'includedServicePaidFlags' => $includedPaid,
                'features' => Tariff::sanitizeOfferLines((array)data_get($templateTariff, 'features', [])),
                'tariffFeatures' => Tariff::sanitizeTariffFeatures((array)data_get($templateTariff, 'tariffFeatures', [])),
            ];
        }

        $services = Tariff::query()
            ->where('is_tariff', false)
            ->forCommercialPartner($visiblePartnerId)
            ->where(function (Builder $query) {
                $query->whereNull('is_extra_user')->orWhere('is_extra_user', false);
            })
            ->with(['prices.currency:id,symbol_code'])
            ->orderBy('id')
            ->get();

        $servicesForJs = [];
        foreach ($services as $service) {
            if (Tariff::isDedicatedTelegramChannelLine($service->name)) {
                continue;
            }
            $endTs = $this->parseDateToTs($service->end_date);
            if ($endTs !== null && $endTs < $asOfTs) {
                continue;
            }

            $prices = $this->pickActivePrices(
                $this->filterBasePriceRows($service->prices),
                $asOfTs
            );
            $prices = $this->normalizeCurrencyPrices(
                $prices,
                $currencyCodes,
                $usdRates,
                round((float)($service->price ?? 0), 4)
            );
            if (empty($prices)) {
                continue;
            }

            $implementationPrices = $this->pickActivePrices(
                $this->filterImplementationPriceRows($service->prices),
                $asOfTs
            );
            $implementationPrices = $this->normalizeExplicitCurrencyPrices(
                $implementationPrices,
                $currencyCodes
            );

            $servicesForJs['service-' . (int)$service->id] = [
                'id' => (int)$service->id,
                'name' => (string)$service->name,
                'category' => $service->category !== null && $service->category !== '' ? (string)$service->category : null,
                'partnerId' => $service->partner_id ? (int)$service->partner_id : null,
                'description' => '',
                'type' => 'monthly',
                'prices' => $prices,
                'suggestedImplementationPrice' => $implementationPrices,
                'hasChannels' => (bool)$service->can_increase,
                'isOneTime' => (bool)($service->is_one_time ?? false),
                'oneTimeLabel' => (string)($service->one_time_label ?? ''),
                'isExternal' => (bool)($service->is_external ?? false),
                'isPublic' => (bool)($service->is_public ?? false),
                'isAvailableOnDate' => true,
                'excludedOrganizationIds' => [],
            ];
        }

        return [
            'currencies' => $currencies,
            'currenciesById' => $currenciesById,
            'usdRates' => $usdRates,
            'paymentPeriods' => (array)data_get($template, 'paymentPeriods', [
                ['months' => 6, 'discount' => 0, 'label' => '6 месяцев'],
                ['months' => 12, 'discount' => 15, 'label' => '12 месяцев (скидка 15%)'],
            ]),
            'tariffs' => $tariffsForJs,
            'services' => $servicesForJs,
            'implementation' => [
                'discount_caps' => $this->buildImplementationDiscountCapsForJs(),
            ],
            'company' => (array)data_get($template, 'company', [
                'name' => 'SHAMCRM',
                'phone' => '+998785557416',
                'email' => 'info@shamcrm.com',
                'website' => 'shamcrm.com',
            ]),
        ];
    }

    private function buildImplementationDiscountCapsForJs(): array
    {
        if (!Schema::hasTable('implementation_discount_caps')) {
            return [
                'by_type' => [],
                'default' => ['standard' => 0, 'months_12' => 0, 'ai' => 0],
            ];
        }

        $hasCurrency = Schema::hasColumn('implementation_discount_caps', 'currency_code');

        $select = ['period_type', 'max_percent'];
        if ($hasCurrency) {
            $select[] = 'currency_code';
        }

        $caps = ImplementationDiscountCap::query()
            ->where('is_active', true)
            ->orderByDesc('id')
            ->get($select);

        if (!$hasCurrency) {
            $byType = [];
            foreach ($caps as $cap) {
                $type = (string)$cap->period_type;
                if (!array_key_exists($type, \App\Models\ImplementationDiscountCap::PERIOD_TYPES)) {
                    continue;
                }
                if (!array_key_exists($type, $byType)) {
                    $byType[$type] = (float)$cap->max_percent;
                }
            }

            return [
                'by_type' => $byType,
                'default' => ['standard' => 0, 'months_12' => 0, 'ai' => 0],
            ];
        }

        $byCurrency = [];

        foreach ($caps as $cap) {
            $type = (string)$cap->period_type;
            if (!array_key_exists($type, \App\Models\ImplementationDiscountCap::PERIOD_TYPES)) {
                continue;
            }

            $currency = strtoupper(trim((string)($cap->currency_code ?? '')));
            if ($currency === '') {
                continue;
            }

            if (!isset($byCurrency[$currency])) {
                $byCurrency[$currency] = [];
            }
            if (!array_key_exists($type, $byCurrency[$currency])) {
                $byCurrency[$currency][$type] = (float)$cap->max_percent;
            }
        }

        return [
            'by_currency' => $byCurrency,
            'by_type' => [], // disable global caps when currency-based caps exist
            'default' => ['standard' => 0, 'months_12' => 0, 'ai' => 0],
        ];
    }

    private function buildExtraUserPriceTiersForTariff(
        int $tariffId,
        ?int $organizationId,
        array $currenciesById,
        array $currencyCodes,
        int $asOfTs
    ): array {
        $result = [];
        foreach ($currencyCodes as $currencyCode) {
            $code = strtoupper(trim((string)$currencyCode));
            if ($code !== '') {
                $result[$code] = [];
            }
        }

        if ($tariffId <= 0 || !Schema::hasTable('extra_user_price_tiers')) {
            return $result;
        }

        $rows = ExtraUserPriceTier::query()
            ->where('tariff_id', $tariffId)
            ->when(
                $organizationId !== null && $organizationId > 0,
                fn ($query) => $query->where('organization_id', $organizationId),
                fn ($query) => $query->whereNull('organization_id')
            )
            ->where(function ($query) use ($asOfTs) {
                $asOfDate = date('Y-m-d', $asOfTs);
                $query->whereNull('start_date')->orWhereDate('start_date', '<=', $asOfDate);
            })
            ->where(function ($query) use ($asOfTs) {
                $asOfDate = date('Y-m-d', $asOfTs);
                $query->whereNull('end_date')->orWhereDate('end_date', '>=', $asOfDate);
            })
            ->orderBy('min_total_users')
            ->orderByRaw('CASE WHEN max_total_users IS NULL THEN 1 ELSE 0 END')
            ->orderBy('max_total_users')
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->get();

        foreach ($rows as $row) {
            $currencyCode = strtoupper(trim((string)($currenciesById[(string)$row->currency_id] ?? '')));
            $unitPrice = round((float)$row->unit_price, 4);
            $minTotalUsers = (int)$row->min_total_users;
            $maxTotalUsers = $row->max_total_users !== null ? (int)$row->max_total_users : null;

            if ($currencyCode === '' || $unitPrice <= 0 || $minTotalUsers <= 0) {
                continue;
            }

            if (!isset($result[$currencyCode])) {
                $result[$currencyCode] = [];
            }

            $result[$currencyCode][] = [
                'from' => $minTotalUsers,
                'to' => $maxTotalUsers,
                'unitPrice' => $unitPrice,
            ];
        }

        return $result;
    }

    private function currentPartnerId(): ?int
    {
        $user = Auth::user();
        if (!$user || mb_strtolower(trim((string)($user->role ?? ''))) !== 'partner') {
            return null;
        }

        return (int)$user->id;
    }

    private function buildClientPricesForOrganizations(int $asOfTs, array $organizationIds): array
    {
        $allowedOrgIds = array_values(array_filter(array_map('intval', $organizationIds), static fn(int $id): bool => $id > 0));
        if (empty($allowedOrgIds)) {
            return [];
        }
        $allowed = array_fill_keys($allowedOrgIds, true);
        $currenciesById = Currency::query()
            ->get(['id', 'symbol_code'])
            ->mapWithKeys(static function ($currency): array {
                return [(string)$currency->id => strtoupper(trim((string)$currency->symbol_code))];
            })
            ->all();

        $tariffs = Tariff::query()
            ->where('is_tariff', true)
            ->where(function (Builder $query) {
                $query->whereNull('is_extra_user')->orWhere('is_extra_user', false);
            })
            ->with(['prices.currency:id,symbol_code'])
            ->get();

        $services = Tariff::query()
            ->where('is_tariff', false)
            ->where(function (Builder $query) {
                $query->whereNull('is_extra_user')->orWhere('is_extra_user', false);
            })
            ->with(['prices.currency:id,symbol_code'])
            ->get();

        $extraUserServicesByTariffId = Tariff::query()
            ->where('is_extra_user', true)
            ->with(['prices.currency:id,symbol_code'])
            ->get()
            ->groupBy('parent_tariff_id');

        $result = [];

        foreach ($tariffs as $tariff) {
            $tariffKey = 'tariff-' . (int)$tariff->id;

            $extraServices = $extraUserServicesByTariffId->get((int)$tariff->id);
            if ($extraServices) {
                foreach ($extraServices as $extraService) {
                    $rows = $this->filterBasePriceRows($extraService->prices, false)->whereNotNull('organization_id');
                    foreach ($rows as $priceRow) {
                        $orgId = (int)data_get($priceRow, 'organization_id', 0);
                        if ($orgId <= 0 || !isset($allowed[$orgId])) {
                            continue;
                        }

                        $symbol = strtoupper(trim((string)data_get($priceRow, 'currency.symbol_code', '')));
                        if ($symbol === '') {
                            continue;
                        }

                        $startTs = $this->parseDateToTs(data_get($priceRow, 'start_date'));
                        $endTs = $this->parseDateToTs(data_get($priceRow, 'date'));
                        if ($startTs !== null && $startTs > $asOfTs) {
                            continue;
                        }
                        if ($endTs !== null && $endTs < $asOfTs) {
                            continue;
                        }

                        $sum = round((float)data_get($priceRow, 'sum', 0), 4);
                        if ($sum <= 0) {
                            continue;
                        }

                        $this->assignClientPrice(
                            $result,
                            $orgId,
                            'extra_users',
                            $tariffKey,
                            $symbol,
                            $sum,
                            $startTs ?? 0,
                            $endTs ?? PHP_INT_MAX,
                            false
                        );
                    }
                }
            }

            $tariffRows = $this->filterBasePriceRows($tariff->prices, false)->whereNotNull('organization_id');
            foreach ($tariffRows as $priceRow) {
                $orgId = (int)data_get($priceRow, 'organization_id', 0);
                if ($orgId <= 0 || !isset($allowed[$orgId])) {
                    continue;
                }

                $symbol = strtoupper(trim((string)data_get($priceRow, 'currency.symbol_code', '')));
                if ($symbol === '') {
                    continue;
                }

                $startTs = $this->parseDateToTs(data_get($priceRow, 'start_date'));
                $endTs = $this->parseDateToTs(data_get($priceRow, 'date'));
                if ($startTs !== null && $startTs > $asOfTs) {
                    continue;
                }
                if ($endTs !== null && $endTs < $asOfTs) {
                    continue;
                }

                $sum = round((float)data_get($priceRow, 'sum', 0), 4);
                if ($sum <= 0) {
                    continue;
                }

                $this->assignClientPrice(
                    $result,
                    $orgId,
                    'tariffs',
                    $tariffKey,
                    $symbol,
                    $sum,
                    $startTs ?? 0,
                    $endTs ?? PHP_INT_MAX,
                    false
                );
            }

            $extraRows = $this->filterExtraUserPriceRows($tariff->prices, false)->whereNotNull('organization_id');
            foreach ($extraRows as $priceRow) {
                $orgId = (int)data_get($priceRow, 'organization_id', 0);
                if ($orgId <= 0 || !isset($allowed[$orgId])) {
                    continue;
                }

                $symbol = strtoupper(trim((string)data_get($priceRow, 'currency.symbol_code', '')));
                if ($symbol === '') {
                    continue;
                }

                $startTs = $this->parseDateToTs(data_get($priceRow, 'start_date'));
                $endTs = $this->parseDateToTs(data_get($priceRow, 'date'));
                if ($startTs !== null && $startTs > $asOfTs) {
                    continue;
                }
                if ($endTs !== null && $endTs < $asOfTs) {
                    continue;
                }

                $sum = round((float)data_get($priceRow, 'sum', 0), 4);
                if ($sum <= 0) {
                    continue;
                }

                $this->assignClientPrice(
                    $result,
                    $orgId,
                    'extra_users',
                    $tariffKey,
                    $symbol,
                    $sum,
                    $startTs ?? 0,
                    $endTs ?? PHP_INT_MAX,
                    true
                );
            }
        }

        foreach ($services as $service) {
            $serviceKey = 'service-' . (int)$service->id;
            $serviceRows = $this->filterBasePriceRows($service->prices, false)->whereNotNull('organization_id');

            foreach ($serviceRows as $priceRow) {
                $orgId = (int)data_get($priceRow, 'organization_id', 0);
                if ($orgId <= 0 || !isset($allowed[$orgId])) {
                    continue;
                }

                $symbol = strtoupper(trim((string)data_get($priceRow, 'currency.symbol_code', '')));
                if ($symbol === '') {
                    continue;
                }

                $startTs = $this->parseDateToTs(data_get($priceRow, 'start_date'));
                $endTs = $this->parseDateToTs(data_get($priceRow, 'date'));
                if ($startTs !== null && $startTs > $asOfTs) {
                    continue;
                }
                if ($endTs !== null && $endTs < $asOfTs) {
                    continue;
                }

                $sum = round((float)data_get($priceRow, 'sum', 0), 4);
                if ($sum <= 0) {
                    continue;
                }

                $this->assignClientPrice(
                    $result,
                    $orgId,
                    'services',
                    $serviceKey,
                    $symbol,
                    $sum,
                    $startTs ?? 0,
                    $endTs ?? PHP_INT_MAX,
                    false
                );
            }
        }

        if (Schema::hasTable('extra_user_price_tiers')) {
            $asOfDate = date('Y-m-d', $asOfTs);
            $tierRows = ExtraUserPriceTier::query()
                ->whereIn('organization_id', $allowedOrgIds)
                ->whereIn('tariff_id', $tariffs->pluck('id')->map(static fn($id): int => (int)$id)->all())
                ->where(function ($query) use ($asOfDate) {
                    $query->whereNull('start_date')->orWhereDate('start_date', '<=', $asOfDate);
                })
                ->where(function ($query) use ($asOfDate) {
                    $query->whereNull('end_date')->orWhereDate('end_date', '>=', $asOfDate);
                })
                ->orderBy('min_total_users')
                ->orderByRaw('CASE WHEN max_total_users IS NULL THEN 1 ELSE 0 END')
                ->orderBy('max_total_users')
                ->orderByDesc('start_date')
                ->orderByDesc('id')
                ->get();

            foreach ($tierRows as $tierRow) {
                $orgId = (int)$tierRow->organization_id;
                $tariffKey = 'tariff-' . (int)$tierRow->tariff_id;
                $symbol = strtoupper(trim((string)($currenciesById[(string)$tierRow->currency_id] ?? '')));
                $unitPrice = round((float)$tierRow->unit_price, 4);
                $minTotalUsers = (int)$tierRow->min_total_users;
                $maxTotalUsers = $tierRow->max_total_users !== null ? (int)$tierRow->max_total_users : null;

                if ($orgId <= 0 || !isset($allowed[$orgId]) || $symbol === '' || $unitPrice <= 0 || $minTotalUsers <= 0) {
                    continue;
                }

                $result[$orgId]['extra_user_tiers'][$tariffKey][$symbol][] = [
                    'from' => $minTotalUsers,
                    'to' => $maxTotalUsers,
                    'unitPrice' => $unitPrice,
                ];
            }
        }

        foreach ($result as $orgId => $groups) {
            foreach (['tariffs', 'services', 'extra_users'] as $groupName) {
                if (empty($result[$orgId][$groupName])) {
                    continue;
                }

                foreach ($result[$orgId][$groupName] as $itemKey => $prices) {
                    unset($result[$orgId][$groupName][$itemKey]['__meta']);
                }
            }
        }

        return $result;
    }

    private function applyOrganizationOverridesToConfig(array $config, array $organizationPrices): array
    {
        $tariffOverrides = (array)($organizationPrices['tariffs'] ?? []);
        foreach ($tariffOverrides as $tariffKey => $prices) {
            if (!isset($config['tariffs'][$tariffKey]) || !is_array($prices)) {
                continue;
            }

            foreach ($prices as $currencyCode => $sum) {
                if ($currencyCode === '__meta') {
                    continue;
                }
                $config['tariffs'][$tariffKey]['prices'][(string)$currencyCode] = (float)$sum;
                $config['tariffs'][$tariffKey]['prices12Months'][(string)$currencyCode] = round((float)$sum * 0.85, 4);
            }
        }

        $serviceOverrides = (array)($organizationPrices['services'] ?? []);
        foreach ($serviceOverrides as $serviceKey => $prices) {
            if (!isset($config['services'][$serviceKey]) || !is_array($prices)) {
                continue;
            }

            foreach ($prices as $currencyCode => $sum) {
                if ($currencyCode === '__meta') {
                    continue;
                }
                $config['services'][$serviceKey]['prices'][(string)$currencyCode] = (float)$sum;
            }
        }

        $extraUserOverrides = (array)($organizationPrices['extra_users'] ?? []);
        foreach ($extraUserOverrides as $tariffKey => $prices) {
            if (!isset($config['tariffs'][$tariffKey]) || !is_array($prices)) {
                continue;
            }

            foreach ($prices as $currencyCode => $sum) {
                if ($currencyCode === '__meta') {
                    continue;
                }
                $config['tariffs'][$tariffKey]['extraUserPrices'][(string)$currencyCode] = (float)$sum;
                $config['tariffs'][$tariffKey]['extraUserPrice'][(string)$currencyCode] = (float)$sum;
            }
        }

        $extraUserTierOverrides = (array)($organizationPrices['extra_user_tiers'] ?? []);
        foreach ($extraUserTierOverrides as $tariffKey => $tiersByCurrency) {
            if (!isset($config['tariffs'][$tariffKey]) || !is_array($tiersByCurrency)) {
                continue;
            }

            foreach ($tiersByCurrency as $currencyCode => $tiers) {
                if (!is_array($tiers)) {
                    continue;
                }
                $config['tariffs'][$tariffKey]['extraUserPriceTiers'][(string)$currencyCode] = array_values($tiers);
            }
        }

        return $config;
    }

    private function assignClientPrice(
        array &$result,
        int $organizationId,
        string $groupName,
        string $itemKey,
        string $currencyCode,
        float $sum,
        int $startScore,
        int $endScore,
        bool $skipIfAlreadySet
    ): void {
        if ($skipIfAlreadySet && isset($result[$organizationId][$groupName][$itemKey][$currencyCode])) {
            return;
        }

        $prevStart = $result[$organizationId][$groupName][$itemKey]['__meta'][$currencyCode]['score'] ?? null;
        $prevEnd = $result[$organizationId][$groupName][$itemKey]['__meta'][$currencyCode]['end'] ?? null;

        if (
            $prevStart === null
            || $startScore > $prevStart
            || ($startScore === $prevStart && $endScore >= ((int)$prevEnd))
        ) {
            $result[$organizationId][$groupName][$itemKey][$currencyCode] = $sum;
            $result[$organizationId][$groupName][$itemKey]['__meta'][$currencyCode] = [
                'score' => $startScore,
                'end' => $endScore,
            ];
        }
    }

    private function pickActivePrices(iterable $priceRows, int $asOfTs): array
    {
        $bestByCurrency = [];

        foreach ($priceRows as $priceRow) {
            $currencyCode = strtoupper(trim((string)data_get($priceRow, 'currency.symbol_code', '')));
            if ($currencyCode === '') {
                continue;
            }

            $startTs = $this->parseDateToTs(data_get($priceRow, 'start_date'));
            $endTs = $this->parseDateToTs(data_get($priceRow, 'date'));
            if ($startTs !== null && $startTs > $asOfTs) {
                continue;
            }
            if ($endTs !== null && $endTs < $asOfTs) {
                continue;
            }

            $startScore = $startTs ?? 0;
            $endScore = $endTs ?? PHP_INT_MAX;
            $sum = round((float)data_get($priceRow, 'sum', 0), 4);
            if ($sum <= 0) {
                continue;
            }

            $prev = $bestByCurrency[$currencyCode] ?? null;
            if (
                !$prev
                || $startScore > $prev['start']
                || ($startScore === $prev['start'] && $endScore >= $prev['end'])
            ) {
                $bestByCurrency[$currencyCode] = [
                    'start' => $startScore,
                    'end' => $endScore,
                    'sum' => $sum,
                ];
            }
        }

        $prices = [];
        foreach ($bestByCurrency as $currencyCode => $row) {
            $prices[$currencyCode] = (float)$row['sum'];
        }

        return $prices;
    }

    private function buildUsdRatesFromCurrencyRows(iterable $currencyRows, int $asOfTs): array
    {
        $rows = collect($currencyRows)
            ->map(static function ($currency): ?array {
                $symbol = strtoupper(trim((string)data_get($currency, 'symbol_code', '')));
                $id = (int)data_get($currency, 'id', 0);
                if ($symbol === '' || $id <= 0) {
                    return null;
                }

                return [
                    'id' => $id,
                    'symbol' => $symbol,
                ];
            })
            ->filter()
            ->values();

        if ($rows->isEmpty()) {
            return ['USD' => 1.0];
        }

        $usd = $rows->first(static fn(array $row): bool => $row['symbol'] === 'USD');
        if (!$usd) {
            return ['USD' => 1.0];
        }

        $quotes = $rows->filter(static fn(array $row): bool => $row['symbol'] !== 'USD')->values();
        $rates = ['USD' => 1.0];
        if ($quotes->isEmpty()) {
            return $rates;
        }

        $quoteIdToSymbol = [];
        foreach ($quotes as $row) {
            $quoteIdToSymbol[(int)$row['id']] = (string)$row['symbol'];
        }
        $quoteIds = array_keys($quoteIdToSymbol);
        if (empty($quoteIds)) {
            return $rates;
        }

        $currencyIds = $rows
            ->map(static fn(array $row): int => (int)$row['id'])
            ->filter(static fn(int $id): bool => $id > 0)
            ->values()
            ->all();

        $pairRates = $this->buildCurrencyPairRates($currencyIds, date('Y-m-d', $asOfTs));
        $graph = [];
        foreach ($pairRates as $pair => $rate) {
            [$baseId, $quoteId] = array_map('intval', explode(':', (string)$pair, 2));
            $rate = (float)$rate;
            if ($baseId <= 0 || $quoteId <= 0 || $baseId === $quoteId || $rate <= 0) {
                continue;
            }

            $graph[$baseId][$quoteId] = $rate;
            if (!isset($graph[$quoteId][$baseId])) {
                $graph[$quoteId][$baseId] = 1 / $rate;
            }
        }

        $usdId = (int)$usd['id'];
        $usedQuoteIds = [];
        foreach ($quoteIds as $quoteId) {
            $symbol = $quoteIdToSymbol[$quoteId] ?? null;
            if (!$symbol) {
                continue;
            }

            $derivedRate = $this->findCurrencyRateViaGraph($graph, $usdId, (int)$quoteId);
            if ($derivedRate !== null && $derivedRate > 0) {
                $rates[$symbol] = round($derivedRate, 6);
                $usedQuoteIds[(int)$quoteId] = true;
            }
        }

        $missingQuoteIds = array_values(array_filter($quoteIds, static fn(int $id): bool => !isset($usedQuoteIds[$id])));
        if (!empty($missingQuoteIds)) {
            $fallbackRows = ExchangeRate::query()
                ->whereIn('currency_id', $missingQuoteIds)
                ->orderByDesc('id')
                ->get(['currency_id', 'kurs']);

            foreach ($fallbackRows as $row) {
                $quoteId = (int)$row->currency_id;
                if ($quoteId <= 0 || isset($usedQuoteIds[$quoteId])) {
                    continue;
                }

                $rate = (float)$row->kurs;
                if ($rate <= 0) {
                    continue;
                }

                $symbol = $quoteIdToSymbol[$quoteId] ?? null;
                if (!$symbol) {
                    continue;
                }

                $rates[$symbol] = round($rate, 6);
                $usedQuoteIds[$quoteId] = true;
            }
        }

        return $rates;
    }

    private function buildCurrencyPairRates(array $currencyIds, string $asOfDate): array
    {
        $ids = array_values(array_filter(array_map('intval', $currencyIds), static fn(int $id): bool => $id > 0));
        if (empty($ids)) {
            return [];
        }

        $rows = CurrencyRate::query()
            ->whereIn('base_currency_id', $ids)
            ->whereIn('quote_currency_id', $ids)
            ->orderByDesc('rate_date')
            ->orderByDesc('id')
            ->get(['base_currency_id', 'quote_currency_id', 'rate', 'rate_date']);

        $dated = [];
        $latest = [];
        foreach ($rows as $row) {
            $baseId = (int)$row->base_currency_id;
            $quoteId = (int)$row->quote_currency_id;
            $rate = (float)$row->rate;
            if ($baseId <= 0 || $quoteId <= 0 || $baseId === $quoteId || $rate <= 0) {
                continue;
            }

            $pair = $baseId . ':' . $quoteId;
            if (!isset($latest[$pair])) {
                $latest[$pair] = $rate;
            }

            $rateDate = null;
            if ($row->rate_date instanceof \DateTimeInterface) {
                $rateDate = $row->rate_date->format('Y-m-d');
            } else {
                $rawRateDate = trim((string)$row->rate_date);
                if ($rawRateDate !== '') {
                    $ts = strtotime($rawRateDate);
                    if ($ts !== false) {
                        $rateDate = date('Y-m-d', $ts);
                    }
                }
            }

            if (!isset($dated[$pair]) && ($rateDate === null || $rateDate <= $asOfDate)) {
                $dated[$pair] = $rate;
            }
        }

        return array_replace($latest, $dated);
    }

    private function findCurrencyRateViaGraph(array $graph, int $fromCurrencyId, int $toCurrencyId): ?float
    {
        if ($fromCurrencyId <= 0 || $toCurrencyId <= 0) {
            return null;
        }

        if ($fromCurrencyId === $toCurrencyId) {
            return 1.0;
        }

        if (empty($graph[$fromCurrencyId])) {
            return null;
        }

        $queue = [[$fromCurrencyId, 1.0]];
        $visited = [$fromCurrencyId => true];

        while (!empty($queue)) {
            [$currentId, $currentRate] = array_shift($queue);
            foreach (($graph[$currentId] ?? []) as $nextId => $edgeRate) {
                $nextId = (int)$nextId;
                $edgeRate = (float)$edgeRate;
                if ($nextId <= 0 || $edgeRate <= 0) {
                    continue;
                }

                $nextRate = $currentRate * $edgeRate;
                if ($nextId === $toCurrencyId) {
                    return $nextRate;
                }

                if (!isset($visited[$nextId])) {
                    $visited[$nextId] = true;
                    $queue[] = [$nextId, $nextRate];
                }
            }
        }

        return null;
    }

    private function normalizeUsdRates(array $rates, array $currencyCodes): array
    {
        $normalized = ['USD' => 1.0];

        foreach ($rates as $currencyCode => $value) {
            $code = strtoupper(trim((string)$currencyCode));
            if ($code === '') {
                continue;
            }

            $rate = (float)str_replace(',', '.', (string)$value);
            if ($rate <= 0) {
                continue;
            }

            $normalized[$code] = round($rate, 6);
        }

        foreach ($currencyCodes as $currencyCode) {
            $code = strtoupper(trim((string)$currencyCode));
            if ($code === '') {
                continue;
            }

            if ($code === 'USD') {
                $normalized[$code] = 1.0;
            }
        }

        return $normalized;
    }

    private function normalizeCurrencyPrices(
        array $prices,
        array $currencyCodes,
        array $usdRates,
        ?float $fallbackPrice = null
    ): array {
        return $this->normalizeExplicitCurrencyPrices($prices, $currencyCodes);
    }

    private function normalizeExplicitCurrencyPrices(array $prices, array $currencyCodes): array
    {
        $normalized = [];

        foreach ($prices as $currencyCode => $rawValue) {
            $code = strtoupper(trim((string)$currencyCode));
            if ($code === '' || $code === '__META') {
                continue;
            }

            $value = $this->toDecimal($rawValue);
            if ($value > 0) {
                $normalized[$code] = $value;
            }
        }

        foreach ($currencyCodes as $currencyCode) {
            $code = strtoupper(trim((string)$currencyCode));
            if ($code === '') {
                continue;
            }

            if (!isset($normalized[$code])) {
                $normalized[$code] = 0.0;
            }
        }

        return $normalized;
    }

    private function hasAnyPositivePrice(array $prices): bool
    {
        foreach ($prices as $currencyCode => $rawValue) {
            if ((string)$currencyCode === '__META') {
                continue;
            }

            $value = $this->toDecimal($rawValue);
            if ($value > 0) {
                return true;
            }
        }

        return false;
    }

    private function filterBasePriceRows(iterable $priceRows, bool $globalOnly = true): iterable
    {
        if ($priceRows instanceof \Illuminate\Support\Collection) {
            $rows = $priceRows
                ->filter(static function ($row) {
                    $kind = mb_strtolower(trim((string)data_get($row, 'kind', '')));

                    return $kind === '' || $kind === 'base';
                })
                ->values();

            return $globalOnly ? $rows->whereNull('organization_id')->values() : $rows;
        }

        return $priceRows;
    }

    private function filterExtraUserPriceRows(iterable $priceRows, bool $globalOnly = true): iterable
    {
        if ($priceRows instanceof \Illuminate\Support\Collection) {
            $rows = $priceRows
                ->filter(static function ($row) {
                    $kind = mb_strtolower(trim((string)data_get($row, 'kind', '')));

                    return $kind === 'extra_user';
                })
                ->values();

            return $globalOnly ? $rows->whereNull('organization_id')->values() : $rows;
        }

        return $priceRows;
    }

    private function filterImplementationPriceRows(iterable $priceRows, bool $globalOnly = true): iterable
    {
        if ($priceRows instanceof \Illuminate\Support\Collection) {
            $rows = $priceRows
                ->filter(static function ($row) {
                    $kind = mb_strtolower(trim((string)data_get($row, 'kind', '')));

                    return $kind === 'implementation';
                })
                ->values();

            return $globalOnly ? $rows->whereNull('organization_id')->values() : $rows;
        }

        return $priceRows;
    }
    private function readConfigTemplate(): array
    {
        $path = public_path('kp_generator/data/config.json');
        if (!is_file($path)) {
            return [];
        }

        $decoded = json_decode((string)file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function findTemplateTariffData(array $templateTariffs, string $tariffName): array
    {
        if (empty($templateTariffs)) {
            return [];
        }

        $byKey = [];
        foreach ($templateTariffs as $key => $row) {
            if (is_array($row)) {
                $byKey[(string)$key] = $row;
            }
        }

        $detectedKey = $this->detectTemplateTariffKey($tariffName);
        if ($detectedKey !== null && isset($byKey[$detectedKey])) {
            return $byKey[$detectedKey];
        }

        $target = $this->normalizeLookup((string)$tariffName);
        foreach ($byKey as $row) {
            $name = $this->normalizeLookup((string)data_get($row, 'name', ''));
            if ($name !== '' && $name === $target) {
                return $row;
            }
        }

        return [];
    }

    private function detectTemplateTariffKey(string $name): ?string
    {
        $normalized = $this->normalizeLookup($name);
        if ($normalized === '') {
            return null;
        }

        if (str_contains($normalized, 'base') || str_contains($normalized, 'баз')) {
            return 'basic';
        }
        if (str_contains($normalized, 'stand') || str_contains($normalized, 'standart') || str_contains($normalized, 'станд')) {
            return 'standard';
        }
        if (str_contains($normalized, 'prem') || str_contains($normalized, 'прем')) {
            return 'premium';
        }
        if (str_contains($normalized, 'vip')) {
            return 'vip';
        }

        return null;
    }

    private function normalizeLookup(string $value): string
    {
        $raw = mb_strtolower(trim($value));
        $raw = str_replace(['ё'], ['е'], $raw);

        return preg_replace('/[^a-z0-9а-я]+/u', '', $raw) ?: '';
    }

    private function ownedOffersQuery(): Builder
    {
        $user = Auth::user();
        if ($user && mb_strtolower(trim((string)($user->role ?? ''))) === 'admin') {
            return CommercialOffer::query();
        }

        $userId = (int)($user?->id ?? 0);

        return CommercialOffer::query()
            ->where(function (Builder $query) use ($userId) {
                $query->where('created_by', $userId)
                    ->orWhere('partner_id', $userId);
            });
    }

    private function normalizeRequestType(?string $requestType): string
    {
        $normalized = trim((string)$requestType);

        return in_array($normalized, self::REQUEST_TYPES, true)
            ? $normalized
            : 'connection';
    }

    private function buildOfferPayload(CommercialOffer $offer): array
    {
        $selectedTariffId = $this->resolveSelectedTariffIdFromItems($offer);
        $organization = $this->buildOrganizationSnapshot($offer->organization);
        $snapshot = $this->normalizeOfferSnapshotValue($offer->snapshot);
        // Генератор считает от полной суммы КП: без пересчёта под карту и без скидки клиента.
        $payable = app(ClientDiscountService::class)->fullPayable($offer);

        return [
            'offer_id' => $offer->id,
            'request_type' => (string)($offer->request_type ?: 'connection'),
            'organization_id' => $offer->organization_id,
            'organization' => $organization,
            'partner_id' => $offer->partner_id,
            'selected_tariff_key' => $selectedTariffId ? ('tariff-' . (int)$selectedTariffId) : null,
            'selected_tariff_id' => $selectedTariffId,
            'period_months' => (int)($offer->period_months ?: 6),
            'extra_users' => $this->resolveExtraUsersFromOffer($offer),
            'status_date' => optional($offer->status_date)->format('Y-m-d'),
            'pricing_date' => optional($offer->pricing_date)->format('Y-m-d'),
            'currency' => (string)($offer->currency ?: 'USD'),
            'payable_currency' => $payable['currency'] ?: 'USD',
            'card_payment_type' => (string)($offer->card_payment_type ?: 'octo'),
            'conversion_rate' => $payable['conversion_rate'],
            'manager_name' => (string)($offer->manager_name ?? ''),
            'client_name' => (string)($offer->client_name ?? ''),
            'client_phone' => (string)($offer->client_phone ?? ''),
            'client_email' => (string)($offer->client_email ?? ''),
            'partner_name' => (string)($offer->partner_name ?? ''),
            'partner_phone' => (string)($offer->partner_phone ?? ''),
            'partner_email' => (string)($offer->partner_email ?? ''),
            'implementation' => $this->normalizeImplementationPayload(
                is_array($snapshot) ? data_get($snapshot, 'implementation') : null
            ) ?? [
                'enabled' => false,
                'price' => 0,
                'discount_percent' => 0,
                'discount_percent_base' => 0,
                'discount_percent_12_extra' => 0,
                'extra_services' => [],
            ],
            'payer' => [
                'type' => (string)($offer->payer_type ?: 'client'),
                'id' => $offer->partner_id,
            ],
            'monthly_total' => (float)$offer->monthly_total,
            'period_total' => (float)$offer->period_total,
            'grand_total' => (float)$offer->grand_total,
            'original_total' => (float)$offer->original_total,
            'payable_total' => $payable['total'],
            'selected_services' => $this->buildSelectedServicesFromOffer($offer, $selectedTariffId),
            'items' => $offer->items
                ->map(fn($item) => [
                    'tariff_id' => (int)$item->tariff_id,
                    'service_key' => $item->tariff_id ? ('service-' . (int)$item->tariff_id) : null,
                    'quantity' => (float)$item->quantity,
                    'unit_price' => (float)$item->unit_price,
                    'months' => (int)$item->months,
                    'discount_percent' => (float)$item->discount_percent,
                    'partner_percent' => (float)$item->partner_percent,
                    'total_price' => (float)$item->total_price,
                ])
                ->values()
                ->all(),
            'ai_items' => $aiPayloadRows = app(\App\Services\Ai\CommercialOfferAiItemsSync::class)->toPayloadRows($offer),
            'ai_item' => $aiPayloadRows[0] ?? null,
        ];
    }

    private function mergeSnapshotImplementation(?array $snapshot, $implementation): ?array
    {
        $normalized = $this->normalizeImplementationPayload($implementation);
        if ($normalized === null) {
            return $snapshot;
        }

        $base = is_array($snapshot) ? $snapshot : [];
        $base['implementation'] = $normalized;
        return $base;
    }

    private function normalizeOfferSnapshotValue($snapshot): ?array
    {
        if (is_array($snapshot)) {
            return $snapshot;
        }

        if (is_string($snapshot)) {
            $decoded = json_decode($snapshot, true);
            return is_array($decoded) ? $decoded : null;
        }

        return null;
    }

    private function normalizeImplementationPayload($implementation): ?array
    {
        if (!is_array($implementation)) {
            return null;
        }

        $enabled = (bool)data_get($implementation, 'enabled', false);
        $price = (float)max(0, $this->toDecimal(data_get($implementation, 'price', 0)));
        $discountTotalRaw = data_get($implementation, 'discount_percent');
        $hasTotal = $discountTotalRaw !== null && $discountTotalRaw !== '';
        $discountTotal = max(0, min(100, $this->toDecimal($discountTotalRaw ?? 0)));

        $discountBaseRaw = data_get($implementation, 'discount_percent_base');
        $discountBase = $discountBaseRaw !== null && $discountBaseRaw !== ''
            ? max(0, min(100, $this->toDecimal($discountBaseRaw)))
            : ($hasTotal ? $discountTotal : 0);

        $discount12ExtraRaw = data_get($implementation, 'discount_percent_12_extra');
        $discount12Extra = $discount12ExtraRaw !== null && $discount12ExtraRaw !== ''
            ? max(0, min(100, $this->toDecimal($discount12ExtraRaw)))
            : 0;

        if (!$hasTotal) {
            $discountTotal = max(0, min(100, $discountBase + $discount12Extra));
        }

        $extrasRaw = data_get($implementation, 'extra_services', []);
        $extrasRaw = is_array($extrasRaw) ? $extrasRaw : [];
        $extras = [];
        foreach ($extrasRaw as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = trim((string)data_get($row, 'name', ''));
            $priceRow = (float)max(0, $this->toDecimal(data_get($row, 'price', 0)));
            if ($name === '' && $priceRow <= 0) {
                continue;
            }
            $extras[] = [
                'name' => $name,
                'price' => $priceRow,
            ];
        }

        return [
            'enabled' => $enabled,
            'price' => $price,
            'discount_percent' => $discountTotal,
            'discount_percent_base' => $discountBase,
            'discount_percent_12_extra' => $discount12Extra,
            'extra_services' => array_values($extras),
        ];
    }

    private function buildOrganizationSnapshot(?Organization $organization): ?array
    {
        if (!$organization) {
            return null;
        }

        return [
            'id' => (int)$organization->id,
            'name' => (string)($organization->name ?? ''),
            'order_number' => (string)($organization->order_number ?? ''),
            'phone' => (string)($organization->phone ?? ''),
            'email' => (string)($organization->email ?? ''),
        ];
    }

    private function resolveSelectedTariffIdFromItems(CommercialOffer $offer): ?int
    {
        foreach ($offer->items as $item) {
            $tariff = $item->tariff;
            if (!$tariff) {
                continue;
            }

            if ((bool)$tariff->is_tariff && !(bool)$tariff->is_extra_user) {
                return (int)$tariff->id;
            }
        }

        return $offer->tariff_id ? (int)$offer->tariff_id : null;
    }

    private function buildSelectedServicesFromOffer(CommercialOffer $offer, ?int $selectedTariffId): array
    {
        $selectedServices = [];
        $includedDefaults = $this->getIncludedServiceDefaultsForTariff($selectedTariffId);

        foreach ($offer->items as $item) {
            $tariff = $item->tariff;
            if (!$tariff) {
                continue;
            }

            if ((bool)$tariff->is_tariff || (bool)$tariff->is_extra_user) {
                continue;
            }

            $serviceKey = 'service-' . (int)$tariff->id;
            $quantity = max(1, (int)round((float)$item->quantity));

            if ((bool)$tariff->can_increase) {
                $includedChannels = (int)data_get($includedDefaults, $serviceKey . '.included_channels', 0);
                $current = (int)data_get($selectedServices, $serviceKey . '.channels', 0);
                if ($current <= 0 && $includedChannels > 0) {
                    $current = $includedChannels;
                }
                $selectedServices[$serviceKey] = [
                    'enabled' => true,
                    'channels' => $current + $quantity,
                ];
            } else {
                $selectedServices[$serviceKey] = [
                    'enabled' => true,
                    'channels' => 1,
                ];
            }
        }

        foreach ($includedDefaults as $serviceKey => $meta) {
            $canIncrease = (bool)data_get($meta, 'can_increase', false);
            if ($canIncrease) {
                $includedChannels = max(0, (int)data_get($meta, 'included_channels', 0));
                if ($includedChannels <= 0) {
                    continue;
                }

                $currentChannels = (int)data_get($selectedServices, $serviceKey . '.channels', 0);
                if ($currentChannels < $includedChannels) {
                    $selectedServices[$serviceKey] = [
                        'enabled' => true,
                        'channels' => $includedChannels,
                    ];
                }
                continue;
            }

            $selectedServices[$serviceKey] = [
                'enabled' => true,
                'channels' => 1,
            ];
        }

        return $this->normalizeSelectedServices($selectedServices);
    }

    private function getIncludedServiceDefaultsForTariff(?int $selectedTariffId): array
    {
        if (!$selectedTariffId) {
            return [];
        }

        $tariff = Tariff::query()
            ->whereKey($selectedTariffId)
            ->with(['includedServices:id,name,can_increase'])
            ->first();

        if (!$tariff) {
            return [];
        }

        $result = [];
        foreach ($tariff->includedServices as $service) {
            if (Tariff::isDedicatedTelegramChannelLine($service->name)) {
                continue;
            }
            $serviceKey = 'service-' . (int)$service->id;
            $result[$serviceKey] = [
                'can_increase' => (bool)$service->can_increase,
                'included_channels' => max(0, (int)($service->pivot?->quantity ?? 1)),
                'included_paid' => (bool)($service->pivot?->is_paid ?? false),
            ];
        }

        return $result;
    }

    private function normalizeSelectedServices($services): array
    {
        if (!is_array($services)) {
            return [];
        }

        $normalized = [];
        foreach ($services as $serviceKey => $serviceState) {
            if (!is_array($serviceState)) {
                continue;
            }

            $enabled = (bool)data_get($serviceState, 'enabled', false);
            $channels = $this->toNullableInt(data_get($serviceState, 'channels'));
            $normalized[(string)$serviceKey] = [
                'enabled' => $enabled,
                'channels' => max(0, (int)($channels ?? 0)),
            ];
        }

        return $normalized;
    }

    private function resolveExtraUsersFromOffer(CommercialOffer $offer): int
    {
        $sum = 0;

        foreach ($offer->items as $item) {
            $tariff = $item->tariff;
            if (!$tariff || !(bool)$tariff->is_extra_user) {
                continue;
            }

            $sum += max(0, (int)round((float)$item->quantity));
        }

        if ($sum <= 0) {
            $sum = max(0, (int)$offer->extra_users);
        }

        return $sum;
    }

    private function toNullableInt($value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value)) {
            return null;
        }

        return (int)$value;
    }

    private function toDecimal($value): float
    {
        $normalized = str_replace(',', '.', (string)$value);
        if (!is_numeric($normalized)) {
            return 0.0;
        }

        return round((float)$normalized, 4);
    }

    private function toNullableDecimal($value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        $normalized = str_replace(',', '.', (string)$value);
        if (!is_numeric($normalized)) {
            return null;
        }

        return round((float)$normalized, 12);
    }

    private function toCurrencyCode($value): string
    {
        $code = strtoupper(trim((string)$value));

        return $code !== '' ? $code : 'USD';
    }

    private function toNullableDate($value): ?string
    {
        $raw = trim((string)$value);
        if ($raw === '') {
            return null;
        }

        $ts = strtotime($raw);
        if ($ts === false) {
            return null;
        }

        return date('Y-m-d', $ts);
    }

    private function extractTariffIdFromKey(?string $key): ?int
    {
        $raw = trim((string)$key);
        if ($raw === '') {
            return null;
        }

        if (preg_match('/^tariff-(\d+)$/', $raw, $m)) {
            return (int)$m[1];
        }

        return null;
    }

    private function extractTariffIdFromAnyKey($key): ?int
    {
        $raw = trim((string)$key);
        if ($raw === '') {
            return null;
        }

        if (preg_match('/(?:tariff|service)-(\d+)/', $raw, $matches) === 1) {
            return (int)$matches[1];
        }

        return null;
    }

    private function isImplementationItemKey($key): bool
    {
        $raw = trim((string)$key);

        return $raw === 'implementation'
            || str_starts_with($raw, 'implementation-extra-')
            || str_starts_with($raw, 'service-implementation-');
    }

    private function isAiItemKey($key): bool
    {
        $raw = trim((string)$key);

        return str_starts_with($raw, 'ai-plan-')
            || str_starts_with($raw, 'ai-current-month-')
            || str_starts_with($raw, 'ai-balance-topup-');
    }
}
