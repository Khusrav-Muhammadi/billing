<?php

namespace App\Http\Controllers\Cs;

use App\Http\Controllers\Controller;
use App\Http\Resources\Cs\ClientResource;
use App\Http\Resources\Cs\HealthSnapshotResource;
use App\Http\Resources\Cs\InvoiceResource;
use App\Http\Resources\Cs\PartnerResource;
use App\Http\Resources\Cs\SubscriptionResource;
use App\Models\Client;
use App\Models\ClientHealthSnapshot;
use App\Models\Invoice;
use App\Models\User;
use App\Services\ClientHealth\ClientHealthReadService;
use App\Services\CommercialOffers\CrmExtraUserPricing;
use App\Services\Cs\CsConnectionStatus;
use App\Services\Cs\CsRenewalException;
use App\Services\Cs\CsRenewalRequestStore;
use App\Services\Cs\CsRenewalInvoiceService;
use App\Services\Cs\CsServiceConnectionService;
use App\Services\Cs\CsSubscriptionService;
use App\Services\Payment\InvoiceProvider;
use App\Services\Site\SitePaymentLinkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/** Служебный API для Customer Success (/api/cs/v1). Ошибки: {error, message}. */
class CsController extends Controller
{
    public function clients(Request $request): JsonResponse
    {
        $v = Validator::make($request->query(), [
            'updated_since' => ['nullable', 'date'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        if ($v->fails()) {
            return $this->error('validation_failed', $v->errors()->first(), 422);
        }

        // NFR (внутренние и партнёрские аккаунты) тоже отдаём: CS привязывает к ним обращения, а из своей клиентской базы
        // исключает сам по полю nfr (как демо по is_demo).
        $query = Client::query()
            ->whereNotNull('sub_domain')
            ->where('sub_domain', '!=', '')
            ->with(['partner:id,name', 'manager:id,name,email'])
            ->orderBy('id');

        if ($request->query('updated_since')) {
            $since = Carbon::parse($request->query('updated_since'));
            // Смена подключения не трогает clients.updated_at — такие клиенты тоже попадают в инкрементальный синк.
            $query->where(fn ($q) => $q->where('updated_at', '>=', $since)
                ->orWhereHas('organizations.connections', fn ($c) => $c->where('updated_at', '>=', $since)));
        }

        $page = $query->paginate((int) $request->query('per_page', 100));
        $statuses = CsConnectionStatus::forClients($page->getCollection()->pluck('id')->map(fn ($id) => (int) $id)->all());
        foreach ($page->getCollection() as $client) {
            $client->setAttribute('organization_connection_status', $statuses[(int) $client->id] ?? null);
        }

        return response()->json([
            'data' => ClientResource::collection($page->getCollection())->resolve(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function subscription(int $id, CsSubscriptionService $subscriptions): JsonResponse
    {
        $client = Client::query()->find($id);
        if (!$client) {
            return $this->notFound('Клиент не найден.');
        }

        return response()->json(['data' => (new SubscriptionResource($subscriptions->forClient($client)))->resolve()]);
    }

    public function health(Request $request, int $id): JsonResponse
    {
        $v = Validator::make($request->query(), ['days' => ['nullable', 'integer', 'min:1', 'max:365']]);
        if ($v->fails()) {
            return $this->error('validation_failed', $v->errors()->first(), 422);
        }
        if (!Client::query()->whereKey($id)->exists()) {
            return $this->notFound('Клиент не найден.');
        }

        $days = (int) $request->query('days', 60);
        $rows = ClientHealthSnapshot::query()
            ->where('client_id', $id)
            ->whereDate('date', '>=', now()->subDays($days)->toDateString())
            ->orderByDesc('date')
            ->get();

        return response()->json(['data' => HealthSnapshotResource::collection($rows)->resolve()]);
    }

    public function healthLatest(Request $request): JsonResponse
    {
        $v = Validator::make($request->query(), [
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer', 'min:1'],
        ]);
        if ($v->fails()) {
            return $this->error('validation_failed', $v->errors()->first(), 422);
        }

        $ids = array_values(array_unique(array_map('intval', (array) $request->query('ids'))));

        // Последний снимок каждого клиента (у разных клиентов последний день может различаться).
        $latestDates = ClientHealthSnapshot::query()
            ->whereIn('client_id', $ids)
            ->groupBy('client_id')
            ->selectRaw('client_id, MAX(date) AS max_date')
            ->pluck('max_date', 'client_id');

        $rows = $latestDates->isEmpty() ? collect() : ClientHealthSnapshot::query()
            ->whereIn('client_id', $latestDates->keys()->all())
            ->whereIn('date', $latestDates->values()->unique()->all())
            ->get()
            ->filter(fn (ClientHealthSnapshot $s) => substr((string) $latestDates->get($s->client_id), 0, 10) === $s->date->toDateString())
            ->values();

        return response()->json(['data' => HealthSnapshotResource::collection($rows)->resolve()]);
    }

    /**
     * Список страницы «Здоровье клиентов»: все клиенты дня (по умолчанию последнего), фильтры и порядок как на странице.
     * partner: id партнёра или any (только клиенты партнёров); type: paid|demo; color; search; date.
     */
    public function healthClients(Request $request, ClientHealthReadService $health): JsonResponse
    {
        $v = Validator::make($request->query(), [
            'type' => ['nullable', 'in:paid,demo'],
            'color' => ['nullable', 'in:' . implode(',', ClientHealthSnapshot::COLOR_ORDER)],
            'partner' => ['nullable', 'regex:/^(any|[1-9][0-9]*)$/'],
            'search' => ['nullable', 'string', 'max:100'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        if ($v->fails()) {
            return $this->error('validation_failed', $v->errors()->first(), 422);
        }

        $partner = (string) $request->query('partner', '');
        $type = $request->query('type') ?: null;
        $search = trim((string) $request->query('search', ''));
        $partnerId = $partner !== '' && $partner !== 'any' ? (int) $partner : null;
        $date = $request->query('date') ?: $health->latestDate();

        $rows = $health->all([
            'color' => $request->query('color') ?: null,
            'type' => $type,
            'search' => $search,
            'partner_id' => $partnerId,
            'with_partner' => $partner === 'any',
        ], $date);

        return response()->json([
            'data' => $rows->map(fn (ClientHealthSnapshot $s) => $health->present($s))->values()->all(),
            'meta' => [
                'date' => $date,
                'latest_date' => $health->latestDate(),
                'total' => $rows->count(),
                // Счётчики цветов последнего дня — как кнопки над таблицей (без фильтра по цвету).
                'counts' => $health->counts($partnerId, $type, ['search' => $search, 'with_partner' => $partner === 'any']),
            ],
        ]);
    }

    /**
     * Снимки всех клиентов за последние days дней (или с from) в форме строки страницы «Здоровье клиентов». Для синка CS.
     */
    public function healthSnapshots(Request $request, ClientHealthReadService $health): JsonResponse
    {
        $v = Validator::make($request->query(), [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'days' => ['nullable', 'integer', 'min:1', 'max:120'],
            'type' => ['nullable', 'in:paid,demo'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);
        if ($v->fails()) {
            return $this->error('validation_failed', $v->errors()->first(), 422);
        }

        $from = $request->query('from')
            ?: now()->startOfDay()->subDays((int) $request->query('days', 60) - 1)->toDateString();
        $page = $health->since($from, $request->query('type') ?: null, (int) $request->query('per_page', 500), (int) $request->query('page', 1));

        return response()->json([
            'data' => collect($page->items())->map(fn (ClientHealthSnapshot $s) => $health->present($s))->values()->all(),
            'meta' => [
                'from' => $from,
                'latest_date' => $health->latestDate(),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /** История клиента по дням, как на странице клиента /client-health/{id}: свежие сверху, с метриками и правилами. */
    public function healthHistory(Request $request, int $id, ClientHealthReadService $health): JsonResponse
    {
        $v = Validator::make($request->query(), ['days' => ['nullable', 'integer', 'min:1', 'max:365']]);
        if ($v->fails()) {
            return $this->error('validation_failed', $v->errors()->first(), 422);
        }
        $client = Client::query()->find($id);
        if (!$client) {
            return $this->notFound('Клиент не найден.');
        }

        $rows = $health->history($client, (int) $request->query('days', 60));

        return response()->json(['data' => $rows->map(fn (ClientHealthSnapshot $s) => $health->present($s, true))->values()->all()]);
    }

    /**
     * Страница «Активность клиентов»: доля работающих (зелёные + жёлтые) по дням за days (14|30|60, как на странице — до 120),
     * type: paid|demo. latest — последний день ряда с разбивкой по цветам.
     */
    public function activity(Request $request, ClientHealthReadService $health): JsonResponse
    {
        $v = Validator::make($request->query(), [
            'type' => ['nullable', 'in:paid,demo'],
            'days' => ['nullable', 'integer', 'min:1', 'max:120'],
        ]);
        if ($v->fails()) {
            return $this->error('validation_failed', $v->errors()->first(), 422);
        }

        $type = $request->query('type') ?: null;
        $days = (int) $request->query('days', 30);
        $series = $health->activitySeries($type, $days);

        return response()->json(['data' => [
            'type' => $type,
            'days' => $days,
            'date' => $series === [] ? null : $series[array_key_last($series)]['date'],
            'latest' => $series === [] ? null : $series[array_key_last($series)],
            'series' => $series,
        ]]);
    }

    /**
     * Счёт на продление по текущим активным услугам клиента. Тело: {months?: 1..12, extra_users?: 0..10000}, заголовок Idempotency-Key.
     *
     * extra_users — как в КП продления CRM: ИТОГО доп. пользователей после продления (CRM подставляет текущее число,
     * менеджер увеличивает). Не передан или равен текущему — продление без изменений (renewal_no_changes), как раньше.
     * Больше текущего — разница добавляется строкой «Доп. пользователи × N» по цене прайслиста, КП становится
     * «Продление (изменение)» (renewal): после оплаты услуги пересоздаются и в CRM уходит только прирост пользователей.
     * Меньше текущего — 422 extra_users_below_current (уменьшение — через CRM).
     */
    public function createRenewalInvoice(Request $request, int $id, CsRenewalInvoiceService $renewals): JsonResponse
    {
        $key = trim((string) $request->header('Idempotency-Key', ''));
        if ($key === '' || mb_strlen($key) > 191) {
            return $this->error('idempotency_key_required', 'Нужен заголовок Idempotency-Key (до 191 символа).', 400);
        }

        $v = Validator::make($request->all(), [
            'months' => ['nullable', 'integer', 'min:1', 'max:12'],
            'extra_users' => ['nullable', 'integer', 'min:0', 'max:' . CsServiceConnectionService::MAX_EXTRA_USERS],
        ]);
        if ($v->fails()) {
            return $this->error('validation_failed', $v->errors()->first(), 422);
        }

        $client = Client::query()->find($id);
        if (!$client) {
            return $this->notFound('Клиент не найден.');
        }

        try {
            $result = $renewals->issue(
                $client,
                (int) $request->input('months', 1),
                $key,
                (string) $request->attributes->get('cs_actor', 'system'),
                $request->filled('extra_users') ? (int) $request->input('extra_users') : null,
            );
        } catch (CsRenewalException $e) {
            return $this->error($e->errorCode, $e->getMessage(), $e->httpStatus);
        }

        return response()->json(
            ['invoice' => InvoiceResource::withRequest($result['invoice'], $result['request'])],
            $result['created'] ? 201 : 200
        );
    }

    /** Каталог доп. услуг (всё, кроме тарифов) с ценами прайслиста во всех валютах. */
    public function services(SitePaymentLinkService $prices): JsonResponse
    {
        return response()->json(['data' => CsServiceConnectionService::catalog($prices)]);
    }

    /**
     * Доп. пользователи клиента. Query: add? — сколько добавить (0..10000, по умолчанию 1; от него зависит ступень).
     * Ответ {data: {client_id, available, reason, message, tariff: {id, name, users}|null, service_id, current, add,
     * currency, price, prices: {валюта: цена}, renewal_price, renewal_prices, base_prices, tiers: {валюта: [{from, to,
     * unit_price}]}, min, max}}. Цены — за пользователя в месяц, ровно как в конструкторе КП CRM (CrmExtraUserPricing:
     * цена организации важнее общей, ступени extra_user_price_tiers по числу пользователей всего):
     * price/prices — подключение add пользователей (ступень по «пользователи тарифа + add», как КП доп. услуг CRM),
     * renewal_price/renewal_prices — продление с add новыми (ступень по «пользователи тарифа + current + add»,
     * как КП продления CRM). currency — валюта страны клиента (Visa спишет её в USD по курсу из currency_rates).
     * Ровно эти цены уйдут в подключение и в счёт на продление. reason при available=false:
     * no_organization | no_active_tariff | extra_user_price_not_found.
     */
    public function extraUsers(Request $request, int $id, CsServiceConnectionService $connections, CrmExtraUserPricing $pricing): JsonResponse
    {
        $v = Validator::make($request->query(), ['add' => ['nullable', 'integer', 'min:0', 'max:' . CsServiceConnectionService::MAX_EXTRA_USERS]]);
        if ($v->fails()) {
            return $this->error('validation_failed', $v->errors()->first(), 422);
        }
        $client = Client::query()->find($id);
        if (!$client) {
            return $this->notFound('Клиент не найден.');
        }

        return response()->json(['data' => $connections->extraUsers($client, $pricing, (int) $request->query('add', 1))]);
    }

    /** Активные подключённые услуги клиента (connected_client_services): сумма в месяц, валюта, количество, дата. */
    public function clientServices(int $id, CsSubscriptionService $subscriptions): JsonResponse
    {
        $client = Client::query()->find($id);
        if (!$client) {
            return $this->notFound('Клиент не найден.');
        }

        return response()->json(['data' => $subscriptions->servicesFor($client)]);
    }

    /**
     * Подключение доп. услуг клиенту. Тело: {items?: [{service_id, quantity}], extra_users?: 0..10000, comment?, period_months?,
     * payment_type?}, заголовок Idempotency-Key. Нужны услуги или extra_users > 0. extra_users — сколько доп. пользователей
     * добавить к тарифу клиента (позиция «Доп. пользователи (×N)», как в КП доп. услуг CRM). Создаёт то же, что подключение
     * доп. услуг из CRM: КП, платёж, ссылку оплаты. В ответе connection.extra_users и items[].is_extra_user.
     */
    public function createServiceConnection(Request $request, int $id, CsServiceConnectionService $connections): JsonResponse
    {
        $key = trim((string) $request->header('Idempotency-Key', ''));
        if ($key === '' || mb_strlen($key) > 191) {
            return $this->error('idempotency_key_required', 'Нужен заголовок Idempotency-Key (до 191 символа).', 400);
        }

        $v = Validator::make($request->all(), [
            'items' => ['nullable', 'array', 'max:50'],
            'items.*.service_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'extra_users' => ['nullable', 'integer', 'min:0', 'max:' . CsServiceConnectionService::MAX_EXTRA_USERS],
            'comment' => ['nullable', 'string', 'max:2000'],
            'period_months' => ['nullable', 'integer', 'min:1', 'max:12'],
            'payment_type' => ['nullable', 'string', 'in:invoice,alif,visa,octo'],
        ]);
        if ($v->fails()) {
            return $this->error('validation_failed', $v->errors()->first(), 422);
        }
        $extraUsers = (int) $request->input('extra_users', 0);
        if ((array) $request->input('items', []) === [] && $extraUsers < 1) {
            return $this->error('validation_failed', 'Укажите услуги (items) или доп. пользователей (extra_users).', 422);
        }

        $client = Client::query()->find($id);
        if (!$client) {
            return $this->notFound('Клиент не найден.');
        }

        try {
            $result = $connections->connect(
                $client,
                (array) $request->input('items', []),
                $request->input('comment'),
                $request->filled('period_months') ? (int) $request->input('period_months') : null,
                $request->input('payment_type'),
                $key,
                (string) $request->attributes->get('cs_actor', 'system'),
                $extraUsers,
            );
        } catch (CsRenewalException $e) {
            return $this->error($e->errorCode, $e->getMessage(), $e->httpStatus);
        }

        return response()->json(['connection' => $result['connection']], $result['created'] ? 201 : 200);
    }

    /** Подключение, созданное через CS (сверка статуса оплаты). */
    public function serviceConnection(int $id, CsServiceConnectionService $connections): JsonResponse
    {
        $connection = $connections->present($id);

        return $connection ? response()->json(['connection' => $connection]) : $this->notFound('Подключение не найдено.');
    }

    public function invoice(int $id, CsRenewalRequestStore $store): JsonResponse
    {
        $invoice = Invoice::query()->with('organization:id,client_id')->find($id);
        if (!$invoice) {
            return $this->notFound('Счёт не найден.');
        }

        $row = $store->byInvoice((int) $invoice->id);

        return response()->json(['invoice' => InvoiceResource::withRequest($invoice, $row)]);
    }

    public function invoicePdf(int $id, InvoiceProvider $provider): Response
    {
        $invoice = Invoice::query()->find($id);
        if (!$invoice) {
            return $this->notFound('Счёт не найден.');
        }

        if ($problem = $this->pdfProblem($invoice)) {
            return $problem;
        }

        return $provider->generatePDF($invoice);
    }

    /** Старые счета без additional_data (нет номера и дат): PDF не собрать, отвечаем 404 вместо 500. */
    public function pdfProblem(Invoice $invoice): ?JsonResponse
    {
        $data = json_decode((string) $invoice->additional_data, true);

        return !is_array($data) || empty($data['invoice_number'])
            ? $this->error('pdf_unavailable', 'Для этого счёта PDF недоступен.', 404)
            : null;
    }

    public function partners(): JsonResponse
    {
        $partners = User::query()
            ->whereRaw('LOWER(role) = ?', ['partner'])
            ->orderBy('id')
            ->get(['id', 'name', 'phone', 'email']);

        return response()->json(['data' => PartnerResource::collection($partners)->resolve()]);
    }

    private function notFound(string $message): JsonResponse
    {
        return $this->error('not_found', $message, 404);
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['error' => $code, 'message' => $message], $status);
    }
}
