<?php

namespace App\Http\Controllers;

use App\Events\CommercialOfferAiTopUpPaidStatusEvent;
use App\Events\CommercialOfferPaidStatusEvent;
use App\Events\CommercialOfferExtraServicesPaidStatusEvent;
use App\Events\CommercialOfferRenewalNoChangePaidStatusEvent;
use App\Events\CommercialOfferRenewalPaidStatusEvent;
use App\Exceptions\CurrencyRateMissingException;
use App\Models\Account;
use App\Models\Client;
use App\Models\CommercialOffer;
use App\Models\CommercialOfferItem;
use App\Models\CommercialOfferStatus;
use App\Models\ConnectedClientServices;
use App\Models\Organization;
use App\Models\PartnerProcent;
use App\Models\Tariff;
use App\Models\User;
use App\Services\CommercialOffers\CommercialOfferListFilter;
use App\Services\CommercialOffers\PaidOffersExcelExportService;
use App\Services\CommercialOffers\UnpaidCommercialOfferDeletionService;
use App\Support\RegistryDateTimeResolver;
use App\Services\Discounts\ClientDiscountService;
use App\Services\Payment\CardPaymentCurrencyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ApplicationController extends Controller
{
    private const OFFER_STATUS_DRAFT = 'draft';
    private const REQUEST_TYPES = [
        'connection' => 'Подключение',
        'connection_extra_services' => 'Подключение доп услуг',
        'renewal' => 'Продление (изменение)',
        'renewal_no_changes' => 'Продление',
        'ai_topup' => 'Пополнение ИИ-счёта',
    ];

    public function index(Request $request)
    {
        $filters = $this->resolveListFilters($request);
        $filterService = app(CommercialOfferListFilter::class);

        $offers = CommercialOffer::query()
            ->with([
                'tariff:id,name',
                'organization:id,name',
                'partner:id,name,account_id,payment_methods',
                'payment:id,payment_type,paid_at',
                'items:id,commercial_offer_id,total_price,partner_percent',
                'latestOfferStatus' => function ($query) {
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
                'offerStatuses:id,commercial_offer_id,status,status_date,payment_method,account_id,payment_order_number,author_id,created_at',
                'offerStatuses.author:id,name',
                'offerStatuses.account:id,name,currency_id',
                'offerStatuses.account.currency:id,symbol_code,name',
            ]);

        $filterService->apply($offers, $filters);

        // Сортируем по колонке «Дата операции», а не по id: КП, у которого
        // статус сменили сегодня, должно быть сверху, даже если создано давно.
        // У черновиков status_date пустая — берём дату создания.
        $offers = $offers
            ->orderByRaw('COALESCE(commercial_offers.status_date, commercial_offers.created_at) DESC')
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();

        $accounts = Account::query()
            ->with('currency:id,symbol_code,name')
            ->orderBy('name')
            ->get(['id', 'name', 'currency_id']);

        $partners = User::query()
            ->where('role', 'partner')
            ->orderBy('name')
            ->get(['id', 'name']);

        $tariffs = Tariff::query()
            ->orderBy('name')
            ->get(['id', 'name']);

        $requestTypes = self::REQUEST_TYPES;
        $filterQuery = $filterService->activeQueryParams($filters);

        return view('admin.applications.index', compact(
            'offers',
            'accounts',
            'filters',
            'filterQuery',
            'partners',
            'tariffs',
            'requestTypes'
        ));
    }

    public function exportPaidExcel(
        Request $request,
        PaidOffersExcelExportService $exportService
    ): StreamedResponse {
        return $exportService->download($this->resolveListFilters($request));
    }

    private function resolveListFilters(Request $request): array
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

    public function create(Request $request)
    {
        $requestType = $this->normalizeRequestType((string)$request->query('request_type', 'connection'));

        return $this->renderCreatePage($requestType);
    }

    public function createConnection()
    {
        return $this->renderCreatePage('connection');
    }

    public function createConnectionExtraServices()
    {
        return $this->renderCreatePage('connection_extra_services');
    }

    public function createRenewal()
    {
        return $this->renderCreatePage('renewal');
    }

    public function createRenewalNoChanges()
    {
        return $this->renderCreatePage('renewal_no_changes');
    }

    public function store(Request $request)
    {
        return redirect()->route('application.create');
    }

    public function storeCommercialOffer(Request $request): RedirectResponse
    {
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

        $organization = Organization::query()
            ->with('client:id,phone,email,partner_id')
            ->findOrFail((int)$validated['organization_id']);

        $offer = DB::transaction(function () use ($validated, $payload, $organization) {
            $offerId = isset($validated['offer_id']) ? (int)$validated['offer_id'] : null;

            if ($offerId) {
                $offer = CommercialOffer::query()
                    ->lockForUpdate()
                    ->findOrFail($offerId);

                if ($offer->locked_at) {
                    throw ValidationException::withMessages([
                        'offer_id' => 'КП уже заблокировано после генерации ссылки оплаты и не может быть изменено.',
                    ]);
                }
            } else {
                $offer = new CommercialOffer();
                $offer->created_by = Auth::id();
            }

            $requestType = $this->normalizeRequestType((string)data_get($payload, 'request_type', 'connection'));

            $partnerId = $this->toNullableInt(data_get($payload, 'partner_id'));
            if (!$partnerId) {
                $partnerId = $this->toNullableInt($organization->client?->partner_id);
            }
            $partner = null;
            if ($partnerId) {
                $partner = User::query()
                    ->where('id', $partnerId)
                    ->whereRaw('LOWER(role) = ?', ['partner'])
                    ->with('currency:id,symbol_code')
                    ->select('id', 'name', 'phone', 'email', 'currency_id')
                    ->first();
            }
            $partnerCurrencyCode = $this->resolvePartnerBillingCurrency($partner);

            $selectedTariffKey = (string)(data_get($payload, 'selected_tariff_key') ?? '');
            $selectedTariffId = $this->toNullableInt(data_get($payload, 'selected_tariff_id'));
            if (!$selectedTariffId) {
                $selectedTariffId = $this->extractTariffIdFromKey($selectedTariffKey);
            }

            $tariff = null;
            if ($selectedTariffId) {
                $tariff = Tariff::query()->select('id', 'name')->find($selectedTariffId);
            }

            $payerType = (string)(data_get($payload, 'payer.type') ?? ($partner ? 'partner' : 'client'));
            if (!in_array($payerType, ['client', 'partner'], true)) {
                $payerType = $partner ? 'partner' : 'client';
            }

            $clientName = (string)($organization->name ?? data_get($payload, 'client_name', ''));
            $clientPhone = (string)($organization->phone ?: ($organization->client?->phone ?: data_get($payload, 'client_phone', '')));
            $clientEmail = (string)($organization->email ?: ($organization->client?->email ?: data_get($payload, 'client_email', '')));

            $partnerName = (string)(($partner?->name) ?: data_get($payload, 'partner_name', ''));
            $partnerPhone = (string)(($partner?->phone) ?: data_get($payload, 'partner_phone', ''));
            $partnerEmail = (string)(($partner?->email) ?: data_get($payload, 'partner_email', ''));
            $statusDate = $this->toNullableDate(data_get($payload, 'status_date'));
            $pricingDate = $this->toNullableDate(data_get($payload, 'pricing_date'));
            $periodMonths = max(1, (int)data_get($payload, 'period_months', 6));
            $periodDiscountPercent = $this->resolvePeriodDiscountPercent($periodMonths);
            $offerCurrencyCode = $this->toCurrencyCode(data_get($payload, 'currency', 'USD'));
            $payableCurrencyCode = $partnerCurrencyCode
                ?: $this->toCurrencyCode(data_get($payload, 'payable_currency', $offerCurrencyCode));
            $cardPaymentType = (string)data_get($payload, 'card_payment_type', '');
            if ($cardPaymentType === '') {
                $cardPaymentType = $payableCurrencyCode === 'UZS' ? 'alif' : 'octo';
            }
            $payableTotal = $this->toDecimal(data_get($payload, 'payable_total', data_get($payload, 'grand_total', 0)));
            try {
                $payable = app(CardPaymentCurrencyService::class)->normalizeSaved(
                    offerCurrency: $offerCurrencyCode,
                    payableCurrency: $payableCurrencyCode,
                    sentCurrency: $this->toCurrencyCode(data_get($payload, 'payable_currency', $offerCurrencyCode)),
                    sentTotal: $payableTotal,
                    sentRate: $this->toNullableDecimal(data_get($payload, 'conversion_rate')),
                    pricingDate: $pricingDate,
                );
            } catch (CurrencyRateMissingException $e) {
                throw ValidationException::withMessages(['payload' => $e->getMessage()]);
            }

            $partnerPercents = [
                'tariff' => 0.0,
                'pack' => 0.0,
            ];
            if ($partner) {
                $asOf = $statusDate ?: now()->toDateString();
                $row = PartnerProcent::query()
                    ->where('partner_id', (int)$partner->id)
                    ->whereDate('date', '<=', $asOf)
                    ->orderByDesc('date')
                    ->orderByDesc('id')
                    ->first(['procent_from_tariff', 'procent_from_pack']);

                if ($row) {
                    $partnerPercents = [
                        'tariff' => (float)max(0, min(100, (float)($row->procent_from_tariff ?? 0))),
                        'pack' => (float)max(0, min(100, (float)($row->procent_from_pack ?? 0))),
                    ];
                }
            }

            app(ClientDiscountService::class)->forget($offer);
            $offer->fill([
                'organization_id' => $organization->id,
                'partner_id' => $partner?->id,
                'tariff_id' => $tariff?->id,
                'status' => self::OFFER_STATUS_DRAFT,
                'request_type' => $requestType,
                'saved_at' => now(),
                'status_date' => $statusDate,
                'pricing_date' => $pricingDate,
                'currency' => $offerCurrencyCode,
                'payable_currency' => $payableCurrencyCode,
                'card_payment_type' => $cardPaymentType,
                'period_months' => $periodMonths,
                'extra_users' => max(0, (int)data_get($payload, 'extra_users', 0)),
                'client_name' => $clientName,
                'client_phone' => $clientPhone,
                'client_email' => $clientEmail,
                'partner_name' => $partnerName !== '' ? $partnerName : null,
                'partner_phone' => $partnerPhone !== '' ? $partnerPhone : null,
                'partner_email' => $partnerEmail !== '' ? $partnerEmail : null,
                'payer_type' => $payerType,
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
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }

                $serviceKey = (string)data_get($row, 'service_key', '');
                $isImplementationLine = $this->isImplementationItemKey($serviceKey);
                $tariffId = $this->toNullableInt(data_get($row, 'tariff_id'));
                if (!$tariffId) {
                    $tariffId = $this->extractTariffIdFromAnyKey($serviceKey);
                }
                if (!$tariffId) {
                    continue;
                }

                $itemTariff = Tariff::query()->select('id', 'is_tariff', 'is_extra_user', 'is_one_time', 'is_external')->find($tariffId);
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
                $unitPrice = $this->toDecimal(data_get($row, 'unit_price'));
                if ($isOneTimeLine && $unitPrice > 0) {
                    $totalPrice = $this->toDecimal($unitPrice * $quantity);
                }
                if ($totalPrice <= 0) {
                    continue;
                }

                $isTariffLine = (bool)($itemTariff->is_tariff) && !(bool)($itemTariff->is_extra_user);
                // Скидку за период присылает генератор КП: на BASE её нет, хотя период 12 мес.
                // Таблица по месяцам — только запасной вариант для старых payload без discount_percent.
                $rowDiscount = data_get($row, 'discount_percent');
                $discountPercent = !$isTariffLine
                    ? 0.0
                    : (is_numeric($rowDiscount)
                        ? max(0.0, min(100.0, $this->toDecimal($rowDiscount)))
                        : (($tariff && Tariff::isBaseTariffName($tariff->name)) ? 0.0 : $periodDiscountPercent));
                $partnerPercent = $partner
                    ? (($isExternalLine || $isImplementationLine) ? 0.0 : ($isTariffLine ? (float)($partnerPercents['tariff'] ?? 0) : (float)($partnerPercents['pack'] ?? 0)))
                    : 0.0;

                $unitPrice = $this->normalizeMonthlyUnitPrice($unitPrice, $totalPrice, $quantity, $months, $discountPercent);

                $offer->items()->create([
                    'tariff_id' => (int)$itemTariff->id,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'months' => $months,
                    'discount_percent' => $discountPercent,
                    'partner_percent' => $partnerPercent,
                    'total_price' => $totalPrice,
                ]);
            }

            if ($offer->items()->count() === 0 && (float)$offer->grand_total <= 0) {
                throw ValidationException::withMessages([
                    'payload' => 'В КП нет позиций для сохранения.',
                ]);
            }

            // История статусов должна формироваться только через поток оплаты.
            if ($offer->payment_id === null && $offer->offerStatuses()->exists()) {
                $offer->offerStatuses()->delete();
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

        return redirect()
            ->route(self::getRouteNameForOfferType($offer->request_type), $offer)
            ->with('success', 'КП успешно сохранено.');
    }


    private function normalizeMonthlyUnitPrice(
        float $unitPrice,
        float $totalPrice,
        float $quantity,
        int   $months,
        float $discountPercent = 0.0
    ): float
    {
        $qty = max(1.0, (float)$quantity);
        $m = max(1, (int)$months);

        $periodPerUnitNet = $qty > 0 ? ($totalPrice / $qty) : $totalPrice;
        $monthlyPerUnitNetFromTotal = $m > 0 ? ($periodPerUnitNet / $m) : $periodPerUnitNet;

        $discount = round(max(0.0, min(100.0, (float)$discountPercent)), 4);
        $discountFactor = 1 - ($discount / 100);
        if ($discountFactor <= 0 || $discountFactor > 1) {
            $discountFactor = 1;
        }

        $monthlyPerUnitGrossFromTotal = $discountFactor > 0
            ? ($monthlyPerUnitNetFromTotal / $discountFactor)
            : $monthlyPerUnitNetFromTotal;

        $provided = (float)$unitPrice;
        if ($provided <= 0) {
            return $this->toDecimal($monthlyPerUnitGrossFromTotal);
        }

        $tolerance = 0.05;

        // Case 1: unit_price is period net per unit.
        $expectedPeriodNet = $provided * $qty;
        if ($expectedPeriodNet > 0 && abs($totalPrice - $expectedPeriodNet) / $expectedPeriodNet <= $tolerance) {
            $monthlyNet = $provided / $m;
            $monthlyGross = $discountFactor > 0 ? ($monthlyNet / $discountFactor) : $monthlyNet;
            return $this->toDecimal($monthlyGross);
        }

        // Case 2: unit_price is period gross per unit (net total = gross * discountFactor).
        $expectedPeriodNetFromGross = $provided * $qty * $discountFactor;
        if ($expectedPeriodNetFromGross > 0 && abs($totalPrice - $expectedPeriodNetFromGross) / $expectedPeriodNetFromGross <= $tolerance) {
            return $this->toDecimal($provided / $m);
        }

        // Case 3: unit_price is monthly net per unit.
        $expectedPeriodNetFromMonthlyNet = $provided * $qty * $m;
        if ($expectedPeriodNetFromMonthlyNet > 0 && abs($totalPrice - $expectedPeriodNetFromMonthlyNet) / $expectedPeriodNetFromMonthlyNet <= $tolerance) {
            $monthlyGross = $discountFactor > 0 ? ($provided / $discountFactor) : $provided;
            return $this->toDecimal($monthlyGross);
        }

        // Case 4: unit_price is monthly gross per unit (net total = gross * months * discountFactor).
        $expectedPeriodNetFromMonthlyGross = $provided * $qty * $m * $discountFactor;
        if ($expectedPeriodNetFromMonthlyGross > 0 && abs($totalPrice - $expectedPeriodNetFromMonthlyGross) / $expectedPeriodNetFromMonthlyGross <= $tolerance) {
            return $this->toDecimal($provided);
        }

        return $this->toDecimal($monthlyPerUnitGrossFromTotal);
    }

    private function resolvePeriodDiscountPercent(int $periodMonths): float
    {
        $months = max(1, (int)$periodMonths);
        if ($months === 12) {
            return 15.0;
        }
        if ($months === 8) {
            return 50.0;
        }
        return 0.0;
    }

    public function storeCommercialOfferClient(Request $request): RedirectResponse
    {
        return $this->storeCommercialOffer($request);
    }

    public static function getRouteNameForOfferType(?string $requestType): string
    {
        return match ((string)$requestType) {
            'connection_extra_services' => 'application.connection_extra_services.show',
            'renewal' => 'application.renewal.show',
            'renewal_no_changes' => 'application.renewal_no_changes.show',
            default => 'application.connection.show',
        };
    }

    private function loadOfferViewData(CommercialOffer $offer): array
    {
        $offer->load([
            'items:id,commercial_offer_id,tariff_id,quantity,unit_price,months,total_price',
            'items.tariff:id,name,is_tariff,is_extra_user',
            'tariff:id,name',
            'organization:id,name,phone,email',
            'partner:id,name,phone,email,payment_methods',
            'payment:id,payment_type',
            'aiItems.plan',
            'latestOfferStatus' => function ($query) {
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
        ]);

        $allowedMethods = $this->normalizeAllowedPaymentMethods($offer->partner?->payment_methods);
        $cardPaymentType = $offer->card_payment_type ?: ($offer->payable_currency === 'UZS' ? 'alif' : 'octo');

        return compact('offer', 'allowedMethods', 'cardPaymentType');
    }

    public function showConnection(CommercialOffer $offer)
    {
        return view('admin.applications.show-connection', $this->loadOfferViewData($offer));
    }

    public function showConnectionExtraServices(CommercialOffer $offer)
    {
        return view('admin.applications.show-extra-services', $this->loadOfferViewData($offer));
    }

    public function showRenewal(CommercialOffer $offer)
    {
        return view('admin.applications.show-renewal', $this->loadOfferViewData($offer));
    }

    public function showRenewalNoChanges(CommercialOffer $offer)
    {
        return view('admin.applications.show-renewal-no-changes', $this->loadOfferViewData($offer));
    }

    public function storeOfferStatus(Request $request, CommercialOffer $offer): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:pending,paid,canceled'],
            'status_date' => ['required', 'date'],
            'payment_method' => ['required', 'in:card,invoice,cash'],
            'account_id' => ['nullable', 'integer', 'exists:accounts,id', 'required_if:payment_method,invoice'],
            'payment_order_number' => ['nullable', 'string', 'max:100', 'required_if:payment_method,invoice'],
        ]);

        $accountId = isset($validated['account_id']) ? (int)$validated['account_id'] : null;
        if ($validated['payment_method'] !== 'invoice') {
            $accountId = null;
        }

        $paymentOrderNumber = isset($validated['payment_order_number'])
            ? trim((string)$validated['payment_order_number'])
            : null;

        if ($validated['payment_method'] !== 'invoice' || $paymentOrderNumber === '') {
            $paymentOrderNumber = null;
        }

        $discounts = app(ClientDiscountService::class);
        if ((string)$validated['status'] === 'paid' && !$discounts->reclaim($offer)) {
            throw ValidationException::withMessages(['status' => ClientDiscountService::TAKEN_MESSAGE]);
        }

        $statusRecord = $offer->offerStatuses()->create([
            'status' => $validated['status'],
            'status_date' => $validated['status_date'],
            'payment_method' => $validated['payment_method'],
            'account_id' => $accountId,
            'payment_order_number' => $paymentOrderNumber,
            'author_id' => Auth::id(),
        ]);

        $offer->update([
            'status' => $validated['status']
        ]);
        if ((string)$validated['status'] === 'canceled') {
            $discounts->release($offer);
        }

        $organization = Organization::query()->find($offer->organization_id);

        $client = Client::find($organization->client_id);
        $client->update([
            'is_active' => 1,
            'is_demo' => 0,
        ]);

        if ((string)$validated['status'] === 'paid') {
            $freshOffer = $offer->fresh();
            $this->syncClientPartnerFromPaidOffer($freshOffer);
            $freshStatus = $statusRecord->fresh();
            $requestType = $this->normalizeRequestType((string)($freshOffer?->request_type ?: 'connection'));

            if ($requestType === 'connection_extra_services') {
                CommercialOfferExtraServicesPaidStatusEvent::dispatch($freshOffer, $freshStatus);
            } elseif ($requestType == 'renewal') {
                CommercialOfferRenewalPaidStatusEvent::dispatch($freshOffer, $freshStatus);
            } elseif ($requestType == 'renewal_no_changes') {
                CommercialOfferRenewalNoChangePaidStatusEvent::dispatch($freshOffer, $freshStatus);
            } elseif ($requestType === 'ai_topup') {
                CommercialOfferAiTopUpPaidStatusEvent::dispatch($freshOffer, $freshStatus);
            } else {
                CommercialOfferPaidStatusEvent::dispatch($freshOffer, $freshStatus);
            }
        }

        return redirect()
            ->route('application.index')
            ->with('success', 'Статус подключения сохранен.');
    }

    public function editOfferStatus(Request $request, CommercialOfferStatus $status): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:pending,paid,canceled'],
            'status_date' => ['required', 'date'],
            'payment_method' => ['required', 'in:card,invoice,cash'],
            'account_id' => ['nullable', 'integer', 'exists:accounts,id', 'required_if:payment_method,invoice'],
            'payment_order_number' => ['nullable', 'string', 'max:100', 'required_if:payment_method,invoice'],
        ]);

        $accountId = isset($validated['account_id']) ? (int)$validated['account_id'] : null;
        if ($validated['payment_method'] !== 'invoice') {
            $accountId = null;
        }

        $paymentOrderNumber = isset($validated['payment_order_number'])
            ? trim((string)$validated['payment_order_number'])
            : null;

        if ($validated['payment_method'] !== 'invoice' || $paymentOrderNumber === '') {
            $paymentOrderNumber = null;
        }

        $offer = $status->offer;
        $discounts = app(ClientDiscountService::class);
        if ((string)$validated['status'] === 'paid' && !$discounts->reclaim($offer)) {
            throw ValidationException::withMessages(['status' => ClientDiscountService::TAKEN_MESSAGE]);
        }

        if ((string)$status->status === 'paid') {
            $oldDate = \App\Support\RegistryDateTimeResolver::resolve($offer, $status);

            \App\Models\ClientPaymentRegistry::query()->where('commercial_offer_id', $offer->id)->delete();
            \App\Models\ConnectedClientServices::query()->where('commercial_offer_id', $offer->id)->delete();
            \App\Models\OrganizationConnectionStatus::query()->where('commercial_offer_id', $offer->id)->delete();

            \App\Models\ClientBalance::query()
                ->where('organization_id', $offer->organization_id)
                ->where('type', 'income')
                ->where('date', $oldDate)
                ->delete();

            \App\Models\PartnerExpense::query()
                ->where('client_id', $offer->organization_id)
                ->where('date', $oldDate)
                ->delete();

            \App\Models\DiscountExpense::query()
                ->where('client_id', $offer->organization_id)
                ->where('date', $oldDate)
                ->delete();

            // Откат AI-кошелька / подписки — иначе повторный paid задвоит начисление.
            app(\App\Services\Ai\AiSubscriptionRegistryService::class)->reverse($offer);
            // Скидка снова ждёт оплаты. При повторном paid её спишет слушатель оплаты.
            $discounts->revert($offer);
        }

        $status->update([
            'status' => $validated['status'],
            'status_date' => $validated['status_date'],
            'payment_method' => $validated['payment_method'],
            'account_id' => $accountId,
            'payment_order_number' => $paymentOrderNumber,
            'author_id' => \Illuminate\Support\Facades\Auth::id(),
        ]);

        $offerUpdate = ['status' => $validated['status']];
        $shouldSyncRegistryDates = (string)$validated['status'] !== 'canceled';
        if ((string)$validated['status'] !== 'canceled') {
            $offerUpdate['status_date'] = $validated['status_date'];
        }

        $offer->update($offerUpdate);
        if ((string)$validated['status'] === 'canceled') {
            $discounts->release($offer);
        }

        if ($shouldSyncRegistryDates) {
            $this->syncOfferRegistryDates($offer->fresh(), $status->fresh());
        }

        if ((string)$validated['status'] === 'paid') {
            $freshOffer = $offer->fresh();
            $this->syncClientPartnerFromPaidOffer($freshOffer);
            $freshStatus = $status->fresh();
            $requestType = $this->normalizeRequestType((string)($freshOffer?->request_type ?: 'connection'));

            if ($requestType === 'connection_extra_services') {
                \App\Events\CommercialOfferExtraServicesPaidStatusEvent::dispatch($freshOffer, $freshStatus);
            } elseif ($requestType == 'renewal') {
                \App\Events\CommercialOfferRenewalPaidStatusEvent::dispatch($freshOffer, $freshStatus);
            } elseif ($requestType == 'renewal_no_changes') {
                \App\Events\CommercialOfferRenewalNoChangePaidStatusEvent::dispatch($freshOffer, $freshStatus);
            } elseif ($requestType === 'ai_topup') {
                CommercialOfferAiTopUpPaidStatusEvent::dispatch($freshOffer, $freshStatus);
            } else {
                \App\Events\CommercialOfferPaidStatusEvent::dispatch($freshOffer, $freshStatus);
            }
        }

        return redirect()
            ->route('application.index')
            ->with('success', 'Статус подключения сохранен.');
    }

    private function syncOfferRegistryDates(?CommercialOffer $offer, ?CommercialOfferStatus $status): void
    {
        if (!$offer || !$status) {
            return;
        }

        $registryDateTime = RegistryDateTimeResolver::resolve($offer, $status);

        $this->updateRegistryDateByOfferId('client_payment_registries', ['date', 'offer_date'], $offer->id, $registryDateTime);
        $this->updateRegistryDateByOfferId('connected_client_services', ['date', 'offer_date'], $offer->id, $registryDateTime);
        $this->updateRegistryDateByOfferId('discount_expenses', ['date', 'offer_date'], $offer->id, $registryDateTime);
        $this->updateRegistryDateByOfferId('partner_expenses', ['date', 'offer_date'], $offer->id, $registryDateTime);
        $this->updateRegistryDateByOfferId('client_balances', ['date'], $offer->id, $registryDateTime);
        $this->updateRegistryDateByOfferId('implementation_currency_registries', ['date'], $offer->id, $registryDateTime);
        $this->updateRegistryDateByOfferId('organization_connection_statuses', ['status_date'], $offer->id, $registryDateTime);
    }

    private function updateRegistryDateByOfferId(string $table, array $dateColumns, int $offerId, $dateTime): void
    {
        if (!Schema::hasTable($table)) {
            return;
        }

        $offerIdColumn = collect(['commercial_offer_id', 'offer_id'])
            ->first(fn(string $column): bool => Schema::hasColumn($table, $column));

        if (!$offerIdColumn) {
            return;
        }

        $payload = [];
        foreach ($dateColumns as $dateColumn) {
            if (Schema::hasColumn($table, $dateColumn)) {
                $payload[$dateColumn] = $dateTime;
            }
        }

        if (empty($payload)) {
            return;
        }

        if (Schema::hasColumn($table, 'updated_at')) {
            $payload['updated_at'] = now();
        }

        DB::table($table)
            ->where($offerIdColumn, $offerId)
            ->update($payload);
    }


    private function syncClientPartnerFromPaidOffer(?CommercialOffer $offer): void
    {
        if (!$offer || !$offer->organization_id || !$offer->partner_id) {
            return;
        }

        $organization = Organization::query()
            ->with('client:id,partner_id')
            ->find((int)$offer->organization_id);

        $client = $organization?->client;
        if (!$client) {
            return;
        }

        $partnerId = (int)$offer->partner_id;
        if ((int)$client->partner_id === $partnerId) {
            return;
        }

        $client->partner_id = $partnerId;
        $client->save();
    }

    public function edit(int $id)
    {
        $offer = CommercialOffer::query()->findOrFail($id);

        if ($offer->locked_at) {
            return redirect()
                ->route(self::getRouteNameForOfferType($offer->request_type), $offer)
                ->withErrors(['error' => 'Это КП уже заблокировано после генерации ссылки оплаты.']);
        }

        return $this->renderCreatePage($this->resolveRequestTypeFromOffer($offer), $offer);
    }

    public function update(int $id, Request $request)
    {
        return redirect()->route('application.edit', $id);
    }

    public function destroy(int $id, UnpaidCommercialOfferDeletionService $deletionService): RedirectResponse
    {
        $offer = CommercialOffer::query()->findOrFail($id);

        // Оплаченные не удаляем. Неоплаченные можно убрать даже после ссылки на оплату:
        // ссылка сама по себе ещё не означает, что деньги пришли.
        if ($offer->isPaid()) {
            return redirect()
                ->route('application.index', $this->listQueryFromRequest())
                ->withErrors(['error' => 'Нельзя удалить оплаченное подключение.']);
        }

        $deletionService->delete($offer);

        return redirect()
            ->route('application.index', $this->listQueryFromRequest())
            ->with('success', 'Подключение и связанные данные удалены.');
    }

    /**
     * Фильтры списка, чтобы после удаления остаться на той же таблице.
     */
    private function listQueryFromRequest(): array
    {
        return request()->except(['id', '_token', '_method']);
    }

    public function getCommercialOfferState(CommercialOffer $offer): JsonResponse
    {
        $offer->loadMissing([
            'items:id,commercial_offer_id,tariff_id,quantity,unit_price,months,discount_percent,partner_percent,total_price',
            'items.tariff:id,name,is_tariff,is_extra_user,can_increase',
            'tariff:id,name',
            'tariff.includedServices:id,can_increase',
            'aiItems.plan',
        ]);

        return response()->json([
            'offer' => [
                'id' => $offer->id,
                'locked' => $offer->locked_at !== null,
                'payload' => $this->buildOfferPayload($offer),
            ],
        ]);
    }

    private function renderCreatePage(string $requestType, ?CommercialOffer $offer = null)
    {
        $normalizedRequestType = $this->normalizeRequestType($requestType);
        $view = match ($normalizedRequestType) {
            'connection_extra_services' => 'admin.applications.create-connection-extra-services',
            'renewal' => 'admin.applications.create-renewal',
            'renewal_no_changes' => 'admin.applications.create-renewal-no-changes',
            default => 'admin.applications.create',
        };

        return view($view, [
            'offer' => $offer,
            'requestType' => $normalizedRequestType,
            'requestTypeLabel' => self::REQUEST_TYPES[$normalizedRequestType],
        ]);
    }

    private function normalizeRequestType(?string $requestType): string
    {
        $normalized = trim((string)$requestType);
        if (!array_key_exists($normalized, self::REQUEST_TYPES)) {
            return 'connection';
        }

        return $normalized;
    }

    private function resolveRequestTypeFromOffer(CommercialOffer $offer): string
    {
        return $this->normalizeRequestType((string)($offer->request_type ?: 'connection'));
    }

    public function getConnectionContext(Organization $organization): JsonResponse
    {
        $columns = [
            'id',
            'partner_id',
            'tariff_id',
            'commercial_offer_id',
            'date',
            'quantity'
        ];


        $rows = ConnectedClientServices::query()
            ->where('client_id', $organization->id)
            ->where('status', true)
            ->whereNotNull('date')
            ->orderByDesc('date')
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
                'connection_create_url' => route('application.create.connection', [
                    'organization_id' => $organization->id,
                ]),
            ]);
        }

        $tariffIds = $rows->pluck('tariff_id')
            ->filter()
            ->map(fn($value) => (int)$value)
            ->unique()
            ->values()
            ->all();

        $tariffsById = Tariff::query()
            ->whereIn('id', $tariffIds)
            ->get(['id', 'name', 'is_tariff', 'is_extra_user', 'can_increase'])
            ->keyBy('id');

        $connectionRow = $rows->first(function ($row) use ($tariffsById) {
            $tariff = $tariffsById->get((int)$row->tariff_id);
            if (!$tariff) {
                return false;
            }

            return (bool)$tariff->is_tariff && !(bool)$tariff->is_extra_user;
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
                'connection_create_url' => route('application.create.connection', [
                    'organization_id' => $organization->id,
                ]),
            ]);
        }

        $selectedTariffId = (int)$connectionRow->tariff_id;
        $selectedServices = $this->buildSelectedServicesFromConnectedRows(
            $selectedTariffId,
            $rows,
            $tariffsById->all()
        );
        $extraUsers = $this->resolveExtraUsersFromConnectedRows(
            $rows,
            $tariffsById->all()
        );

        $partnerId = (int)($organization->client?->partner_id ?? 0);
        if ($partnerId <= 0) {
            $partnerId = null;
        }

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
                'id' => $connectionRow->commercial_offer_id ? (int)$connectionRow->commercial_offer_id : null,
                'selected_tariff_key' => $selectedTariffId ? ('tariff-' . (int)$selectedTariffId) : null,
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
        ?int  $selectedTariffId,
              $rows,
        array $tariffsById
    ): array
    {
        $selectedServices = [];
        $processedCountableKeys = [];

        if ($selectedTariffId) {
            $selectedTariff = Tariff::query()
                ->with('includedServices:id,can_increase')
                ->find($selectedTariffId);

            if ($selectedTariff) {
                foreach ($selectedTariff->includedServices as $includedService) {
                    $serviceKey = 'service-' . (int)$includedService->id;
                    $includedChannels = max(0, (int)($includedService->pivot?->quantity ?? 1));
                    $selectedServices[$serviceKey] = [
                        'enabled' => true,
                        'channels' => $includedChannels,
                    ];
                }
            }
        }

        foreach ($rows as $row) {
            $tariff = $tariffsById[(int)$row->tariff_id] ?? null;
            if (!$tariff) {
                continue;
            }

            if ((bool)$tariff->is_tariff || (bool)$tariff->is_extra_user) {
                continue;
            }

            $serviceKey = 'service-' . (int)$tariff->id;
            $quantity = $this->resolveConnectedRowQuantity($row);
            if ($quantity <= 0) {
                $quantity = 1;
            }

            $hasChannels = (bool)$tariff->can_increase;
            if ($hasChannels) {
                $countableKey = $this->buildConnectedCountableKey($row);
                if (isset($processedCountableKeys[$countableKey])) {
                    continue;
                }
                $processedCountableKeys[$countableKey] = true;

                $currentChannels = (int)data_get($selectedServices, $serviceKey . '.channels', 0);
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
            $tariff = $tariffsById[(int)$row->tariff_id] ?? null;
            if (!$tariff || !(bool)$tariff->is_extra_user) {
                continue;
            }

            $countableKey = $this->buildConnectedCountableKey($row);
            if (isset($processedCountableKeys[$countableKey])) {
                continue;
            }
            $processedCountableKeys[$countableKey] = true;

            $extraUsers += $this->resolveConnectedRowQuantity($row);
        }

        return max(0, (int)$extraUsers);
    }

    private function buildConnectedCountableKey($row): string
    {
        $offerId = (int)($row->commercial_offer_id ?? 0);
        $tariffId = (int)($row->tariff_id ?? 0);
        if ($offerId > 0 && $tariffId > 0) {
            return $offerId . ':' . $tariffId;
        }

        return 'row:' . (int)($row->id ?? 0);
    }

    private function buildOfferPayload(CommercialOffer $offer): array
    {
        $requestType = $this->normalizeRequestType((string)($offer->request_type ?: 'connection'));
        $selectedTariffId = $offer->tariff_id ?: $this->resolveSelectedTariffIdFromItems($offer);
        $snapshot = $this->normalizeOfferSnapshotValue($offer->snapshot);
        // Генератор считает от полной суммы КП: без пересчёта под карту и без скидки клиента.
        $payable = app(ClientDiscountService::class)->fullPayable($offer);

        return [
            'offer_id' => $offer->id,
            'request_type' => $requestType,
            'organization_id' => $offer->organization_id,
            'partner_id' => $offer->partner_id,
            'selected_tariff_id' => $selectedTariffId,
            'selected_tariff_key' => $selectedTariffId ? ('tariff-' . (int)$selectedTariffId) : null,
            'period_months' => max(1, (int)($offer->period_months ?: 1)),
            'extra_users' => max(0, (int)$offer->extra_users),
            'status_date' => $offer->status_date ? $offer->status_date->toDateString() : null,
            'pricing_date' => $offer->pricing_date ? $offer->pricing_date->toDateString() : null,
            'currency' => $this->toCurrencyCode($offer->currency),
            'payable_currency' => $this->toCurrencyCode($payable['currency']),
            'card_payment_type' => (string)($offer->card_payment_type ?: ($offer->payable_currency === 'UZS' ? 'alif' : 'octo')),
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
            'monthly_total' => (float)$offer->monthly_total,
            'period_total' => (float)$offer->period_total,
            'grand_total' => (float)$offer->grand_total,
            'original_total' => (float)$offer->original_total,
            'payable_total' => $payable['total'],
            'selected_services' => $this->buildSelectedServicesFromOffer($offer, $selectedTariffId),
            'items' => $offer->items
                ->map(fn($item) => [
                    'tariff_id' => (int)$item->tariff_id,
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
        $hasTotal = is_numeric($discountTotalRaw);
        $discountTotal = (int)max(0, min(100, floor((float)($discountTotalRaw ?? 0))));

        $discountBaseRaw = data_get($implementation, 'discount_percent_base');
        $discountBase = is_numeric($discountBaseRaw)
            ? (int)max(0, min(100, floor((float)$discountBaseRaw)))
            : ($hasTotal ? $discountTotal : 0);

        $discount12ExtraRaw = data_get($implementation, 'discount_percent_12_extra');
        $discount12Extra = is_numeric($discount12ExtraRaw)
            ? (int)max(0, min(100, floor((float)$discount12ExtraRaw)))
            : 0;

        if (!$hasTotal) {
            $discountTotal = (int)max(0, min(100, $discountBase + $discount12Extra));
        }

        $extrasRaw = data_get($implementation, 'extra_services', []);
        $extrasRaw = is_array($extrasRaw) ? $extrasRaw : [];
        $extras = [];
        foreach ($extrasRaw as $row) {
            if (!is_array($row)) {
                continue;
            }

            $name = trim((string)data_get($row, 'name', ''));
            $extraPrice = (float)max(0, $this->toDecimal(data_get($row, 'price', 0)));
            if ($name === '' && $extraPrice <= 0) {
                continue;
            }

            $extras[] = [
                'name' => $name,
                'price' => $extraPrice,
            ];

            if (count($extras) >= 20) {
                break;
            }
        }

        return [
            'enabled' => $enabled,
            'price' => $price,
            'discount_percent' => $discountTotal,
            'discount_percent_base' => $discountBase,
            'discount_percent_12_extra' => $discount12Extra,
            'extra_services' => $extras,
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

        return null;
    }

    private function buildSelectedServicesFromOffer(CommercialOffer $offer, ?int $selectedTariffId): array
    {
        $selectedServices = [];

        if ($selectedTariffId && $offer->request_type !== 'connection_extra_services') {
            $selectedTariff = Tariff::query()
                ->with('includedServices:id,can_increase')
                ->find($selectedTariffId);

            if ($selectedTariff) {
                foreach ($selectedTariff->includedServices as $includedService) {
                    $serviceKey = 'service-' . (int)$includedService->id;
                    $includedChannels = max(0, (int)($includedService->pivot?->quantity ?? 1));
                    $selectedServices[$serviceKey] = [
                        'enabled' => true,
                        'channels' => $includedChannels,
                        'included_paid' => (bool)($includedService->pivot?->is_paid ?? false),
                    ];
                }
            }
        }

        foreach ($offer->items as $item) {
            $tariff = $item->tariff;
            if (!$tariff) {
                continue;
            }
            if ((bool)$tariff->is_tariff || (bool)$tariff->is_extra_user) {
                continue;
            }

            $serviceKey = 'service-' . (int)$tariff->id;
            $quantity = max(0, (int)round((float)$item->quantity));
            if ($quantity === 0) {
                $quantity = 1;
            }

            $hasChannels = (bool)$tariff->can_increase;
            if ($hasChannels) {
                $currentChannels = (int)data_get($selectedServices, $serviceKey . '.channels', 0);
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

    private function normalizeAllowedPaymentMethods($methods): array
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
            $code = strtolower(trim((string)$method));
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
        return round((float)$normalized, 6);
    }

    private function toCurrencyCode($value): string
    {
        $code = strtoupper(trim((string)$value));
        if ($code === 'SUM' || $code === 'UZB') {
            $code = 'UZS';
        }
        return $code !== '' ? $code : 'USD';
    }

    private function resolvePartnerBillingCurrency(?User $partner): ?string
    {
        if (!$partner) {
            return null;
        }

        $code = $this->toCurrencyCode($partner->currency?->symbol_code);
        if (!in_array($code, ['USD', 'UZS'], true)) {
            return null;
        }

        return $code;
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
}
