<?php

namespace App\Services\Cs;

use App\Exceptions\CheckoutUnavailableException;
use App\Exceptions\CurrencyRateMissingException;
use App\Jobs\SendCsRenewalInvoiceEmailJob;
use App\Models\Client;
use App\Models\CommercialOffer;
use App\Models\CommercialOfferStatus;
use App\Models\ConnectedClientServices;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Tariff;
use App\Services\Discounts\ClientDiscountService;
use App\Services\Payment\ClickAdvancedShopService;
use App\Services\Payment\Enums\TransactionPurpose;
use App\Services\Payment\InvoiceProvider;
use App\Services\Payment\PaymeMerchantService;
use App\Services\CommercialOffers\CrmExtraUserPricing;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Счёт на продление по текущим активным услугам клиента (те же connected_client_services,
 * из которых CsSubscriptionService считает месячную сумму). Сумма = месячная сумма × месяцы.
 * Скидок за период не добавляем: service_total_amount уже содержит те, что применены к услуге.
 * Скидка из раздела «Скидки клиентам» уменьшает счёт и сумму к оплате, цена КП остаётся полной.
 *
 * Что создаётся:
 *  - Invoice + InvoiceItem через общий InvoiceProvider (номер и PDF, как у остальных счетов);
 *  - КП renewal_no_changes на ту же сумму: именно КП закрывают Payme, Click и подтверждение вручную
 *    (client_balances 'income' => paid_until). Оплата КП переводит Invoice в success (CsWebhookListeners).
 *  - способ оплаты по последней оплате организации: Payme или Click (только сумы), иначе обычный счёт.
 *
 * Доп. пользователи (extra_users) — как в КП продления CRM: итоговое число после продления. Прирост к текущему
 * (сумма quantity активных услуг is_extra_user) добавляется строкой счёта и позицией КП по цене как в КП продления CRM
 * (CrmExtraUserPricing: цена организации, ступень по «пользователи тарифа + итог доп.»), а КП тогда «Продление (изменение)» (renewal): его оплата,
 * как в CRM, пересоздаёт connected_client_services по позициям КП и шлёт в CRM только прирост пакетов (AddPackJob).
 */
class CsRenewalInvoiceService
{
    public const NO_SERVICES = 'no_active_services';
    public const KEY_CONFLICT = 'idempotency_conflict';
    public const EXTRA_USERS_BELOW_CURRENT = 'extra_users_below_current';
    public const FULL_DISCOUNT = 'full_discount';
    public const DISCOUNT_UNAVAILABLE = 'discount_unavailable';

    public function __construct(
        private readonly CsSubscriptionService $subscriptions,
        private readonly InvoiceProvider $provider,
        private readonly PaymeMerchantService $payme,
        private readonly ClickAdvancedShopService $click,
        private readonly CsRenewalRequestStore $store,
        private readonly CrmExtraUserPricing $pricing,
    ) {
    }

    /**
     * @param  ?int  $extraUsers  итого доп. пользователей после продления; null — без изменений
     * @return array{invoice: Invoice, request: object, created: bool}
     *
     * @throws CsRenewalException
     */
    public function issue(Client $client, int $months, string $key, string $actor, ?int $extraUsers = null): array
    {
        $hash = self::requestHash((int) $client->id, $months, $extraUsers);

        if ($existing = $this->findByKey($key, $hash)) {
            return $existing + ['created' => false];
        }

        ['ctx' => $ctx, 'organization' => $organization, 'services' => $services] = $this->subscriptions->resolveServices($client);
        if (!$organization || $services->isEmpty()) {
            throw new CsRenewalException(self::NO_SERVICES, 'У клиента нет активных услуг для продления.', 422);
        }

        $lines = self::buildLines($services, $months);
        if ($lines === []) {
            throw new CsRenewalException(self::NO_SERVICES, 'У активных услуг клиента нет суммы для продления.', 422);
        }
        $period = self::period($ctx['paid_until'] ?? null, $months);
        $currencyId = (int) ($services->first()->offer_currency_id
            ?: $services->first()->payable_currency_id
            ?: ($client->country?->currency_id ?? 0)) ?: null;
        $currencyCode = $currencyId ? strtoupper((string) Currency::query()->whereKey($currencyId)->value('symbol_code')) : '';
        $mainService = $services->first(fn (ConnectedClientServices $s) => (bool) $s->tariff?->is_tariff && !(bool) $s->tariff?->is_extra_user);

        $extra = $this->extraUsersLine($services, $mainService, $extraUsers, $months, $currencyCode, (int) $organization->id);
        if ($extra) {
            $lines[] = $extra['line'];
        }
        $total = round(array_sum(array_column($lines, 'price')), 2);

        [$method, $paymentUrl] = $this->resolvePayment($organization, $currencyCode, $total);

        $email = trim((string) $client->email);

        try {
            $result = DB::transaction(function () use ($organization, $currencyId, $currencyCode, $client, $lines, $total, $months, $mainService, $services, $period, $key, $hash, $actor, $method, $paymentUrl, $email, $extra) {
                $offer = $this->createOffer($organization, $client, $services, $mainService, $months, $total, $currencyCode, $method, $extra);
                $discount = $this->applyDiscount($offer);
                if ($discount !== null) {
                    $lines = ClientDiscountService::scaleItems($lines, $discount['payable']);
                    [$method, $paymentUrl] = $this->resolvePayment($organization, $currencyCode, $discount['payable']);
                }

                $invoice = $this->provider->createFromLines(
                    $organization,
                    $currencyId,
                    $email !== '' ? $email : (string) $organization->email,
                    $lines,
                    $months,
                    $mainService ? (int) $mainService->tariff->id : null,
                    ['period_from' => $period['from'], 'period_to' => $period['to'], 'source' => 'customer_success'],
                );

                $row = [
                    'idempotency_key' => $key,
                    'client_id' => $client->id,
                    'request_hash' => $hash,
                    'invoice_id' => $invoice->id,
                    'commercial_offer_id' => $offer->id,
                    'payment_method' => $method,
                    'payment_url' => $paymentUrl,
                    'emailed_to' => $email !== '' ? self::maskEmail($email) : null,
                    'email_status' => $email !== '' ? 'queued' : 'no_email',
                    'actor' => $actor,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
                $this->store->insert($row);

                $this->queueEmail($invoice, $client, $email, $currencyCode, $paymentUrl);

                return ['invoice' => $invoice, 'request' => (object) $row];
            });
        } catch (QueryException $e) {
            // Параллельный запрос с тем же ключом успел раньше: отдаём его счёт.
            if ($existing = $this->findByKey($key, $hash)) {
                return $existing + ['created' => false];
            }
            throw $e;
        }

        return $result + ['created' => true];
    }

    /**
     * Скидка клиента (раздел «Скидки клиентам»): счёт и ссылка — на сумму со скидкой, КП остаётся по полной цене.
     *
     * @return array{amount: float, currency: string, payable: float}|null
     *
     * @throws CsRenewalException
     */
    private function applyDiscount(CommercialOffer $offer): ?array
    {
        try {
            $discount = app(ClientDiscountService::class)->apply($offer);
        } catch (CheckoutUnavailableException|CurrencyRateMissingException $e) {
            throw new CsRenewalException(self::DISCOUNT_UNAVAILABLE, $e->getMessage(), 409);
        }
        if ($discount !== null && $discount['payable'] <= 0) {
            throw new CsRenewalException(self::FULL_DISCOUNT, 'Скидка клиента полностью покрывает продление, счёт не нужен. Оформите продление в админке биллинга и подтвердите его без оплаты.', 422);
        }

        return $discount;
    }

    /** Письмо клиенту ставим в очередь; без email письма нет. Возвращает email_status. */
    public function queueEmail(Invoice $invoice, Client $client, string $email, string $currencyCode, ?string $paymentUrl): string
    {
        if ($email === '') {
            return 'no_email';
        }

        SendCsRenewalInvoiceEmailJob::dispatch(
            (int) $invoice->id,
            $email,
            (string) ($client->contact_person ?: $client->name),
            $currencyCode,
            $paymentUrl,
        );

        return 'queued';
    }

    /** payme или click только при последней оплате этим способом и в сумах, иначе обычный счёт. */
    public static function chooseMethod(string $lastPaymentType, string $currencyCode): string
    {
        $type = strtolower(trim($lastPaymentType));

        return in_array($type, ['payme', 'click'], true) && strtoupper($currencyCode) === 'UZS' ? $type : 'invoice';
    }

    /** Способ оплаты по последней оплате организации: payme, click или invoice. */
    public static function lastPaymentType(int $organizationId): string
    {
        $status = CommercialOfferStatus::query()
            ->where('status', 'paid')
            ->whereHas('offer', fn ($q) => $q->where('organization_id', $organizationId))
            ->with('offer.payment:id,payment_type')
            ->orderByDesc('id')
            ->first();

        return strtolower(trim((string) $status?->offer?->payment?->payment_type));
    }

    /**
     * @return array{0: string, 1: ?string} [способ, ссылка]
     */
    private function resolvePayment(Organization $organization, string $currencyCode, float $total): array
    {
        $type = self::chooseMethod(self::lastPaymentType((int) $organization->id), $currencyCode);
        if ($type === 'invoice') {
            return ['invoice', null]; // Payme и Click работают только в сумах
        }

        try {
            $tiyin = PaymeMerchantService::toTiyin((string) $total);
            $url = $type === 'payme'
                ? $this->payme->checkoutUrl((string) $organization->order_number, $tiyin)
                : $this->click->checkoutUrl((string) $organization->order_number, $tiyin);

            return [$type, $url];
        } catch (\RuntimeException) {
            return ['invoice', null]; // провайдер не настроен: обычный счёт
        }
    }

    /**
     * Прирост доп. пользователей к продлению: null — без изменений. Цена за пользователя в месяц — как в КП продления CRM
     * (getExtraUserPriceByKey): ступень по «пользователи тарифа + итог доп. пользователей», иначе цена организации или общая.
     * Существующие доп. пользователи остаются по своей сумме (счёт CS не переоценивает текущие услуги).
     * Услуга — доп. пользователь тарифа, иначе сам тариф (как в КП).
     *
     * @param  Collection<int, ConnectedClientServices>  $services
     * @return array{total: int, add: int, service_id: int, unit_price: float, line: array{name: string, price: float, amount: int, purpose: TransactionPurpose}}|null
     *
     * @throws CsRenewalException
     */
    public function extraUsersLine(Collection $services, ?ConnectedClientServices $main, ?int $extraUsers, int $months, string $currencyCode, ?int $organizationId = null): ?array
    {
        if ($extraUsers === null) {
            return null;
        }
        $current = CsServiceConnectionService::currentExtraUsers($services);
        if ($extraUsers < $current) {
            throw new CsRenewalException(
                self::EXTRA_USERS_BELOW_CURRENT,
                sprintf('Сейчас у клиента %d доп. пользователей: при продлении их можно только добавить (уменьшение — через CRM).', $current),
                422
            );
        }
        $add = $extraUsers - $current;
        if ($add === 0) {
            return null;
        }
        $tariff = $main?->tariff;
        if (!$tariff instanceof Tariff) {
            throw new CsRenewalException(CsServiceConnectionService::NO_ACTIVE_TARIFF, 'У клиента нет активного тарифа: доп. пользователи подключаются к тарифу.', 422);
        }
        $totalUsers = (int) ($tariff->user_count ?? 0) + $extraUsers;
        $unit = $currencyCode !== '' ? $this->pricing->unitPrice($tariff, $organizationId, $currencyCode, $totalUsers) : 0.0;
        if ($unit <= 0) {
            throw new CsRenewalException(
                CsServiceConnectionService::EXTRA_USER_PRICE_NOT_FOUND,
                sprintf('Нет цены доп. пользователя в %s для тарифа «%s».', $currencyCode ?: 'валюте клиента', $tariff->name),
                422
            );
        }

        return [
            'total' => $extraUsers,
            'add' => $add,
            'service_id' => $this->pricing->serviceId($tariff) ?: (int) $tariff->id,
            'unit_price' => $unit,
            'line' => [
                'name' => "Доп. пользователи × {$add} ({$months} мес.)",
                'price' => round($unit * $add * $months, 2),
                'amount' => $months,
                'purpose' => TransactionPurpose::ADDON_PACKAGE,
            ],
        ];
    }

    /** @param  array{total: int, add: int, service_id: int, unit_price: float, line: array<string, mixed>}|null  $extra */
    private function createOffer(Organization $organization, Client $client, Collection $services, ?ConnectedClientServices $main, int $months, float $total, string $currencyCode, string $method, ?array $extra = null): CommercialOffer
    {
        $offer = new CommercialOffer();
        $offer->fill([
            'organization_id' => $organization->id,
            'partner_id' => null,
            'tariff_id' => $main?->tariff?->id,
            'created_by' => null,
            'status' => 'pending',
            // С новыми доп. пользователями — «Продление (изменение)», как в CRM: иначе оплата не выдаст их в CRM.
            'request_type' => $extra ? 'renewal' : 'renewal_no_changes',
            'saved_at' => now(),
            'locked_at' => now(),
            'status_date' => now()->toDateString(), // «Дата операции» в списке подключений
            'pricing_date' => now()->toDateString(),
            'currency' => $currencyCode,
            'payable_currency' => $currencyCode,
            'card_payment_type' => 'octo',
            'period_months' => $months,
            'extra_users' => $extra ? $extra['total'] : 0,
            'client_name' => (string) ($organization->name ?: $client->name),
            'client_phone' => (string) ($organization->phone ?: $client->phone),
            'client_email' => (string) ($client->email ?: $organization->email),
            'payer_type' => 'client',
            'original_total' => $total,
            'monthly_total' => round($total / max(1, $months), 4),
            'period_total' => $total,
            'grand_total' => $total,
            'payable_total' => $total,
        ]);
        $offer->save();

        foreach ($services as $service) {
            $monthly = round((float) $service->service_total_amount, 2);
            if ($monthly <= 0 || !$service->tariff) {
                continue;
            }
            $quantity = max(1, (int) ($service->quantity ?: 1));
            $lineTotal = round($monthly * $months, 2);
            $offer->items()->create([
                'tariff_id' => (int) $service->tariff->id,
                'quantity' => $quantity,
                'unit_price' => round($lineTotal / $quantity, 4),
                'months' => $months,
                'discount_percent' => 0,
                'partner_percent' => 0,
                'total_price' => $lineTotal,
            ]);
        }

        if ($extra) {
            $lineTotal = (float) $extra['line']['price'];
            $offer->items()->create([
                'tariff_id' => $extra['service_id'],
                'quantity' => $extra['add'],
                'unit_price' => round($lineTotal / $extra['add'], 4),
                'months' => $months,
                'discount_percent' => 0,
                'partner_percent' => 0,
                'total_price' => $lineTotal,
            ]);
        }

        $offer->offerStatuses()->create([
            'status' => 'pending',
            'status_date' => now()->toDateString(),
            'payment_method' => $method === 'invoice' ? 'invoice' : 'card',
            'author_id' => null,
        ]);

        return $offer;
    }

    /** Без extra_users ключ прежний: повтор старых запросов не даёт idempotency_conflict. */
    public static function requestHash(int $clientId, int $months, ?int $extraUsers = null): string
    {
        return hash('sha256', $clientId . '|' . $months . ($extraUsers !== null ? '|extra_users:' . $extraUsers : ''));
    }

    /** a***@domain */
    public static function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 1) . '***@' . $domain;
    }

    /**
     * Позиции счёта: по строке на каждую активную услугу, цена за месяц × месяцы.
     *
     * @param  Collection<int, ConnectedClientServices>  $services
     * @return array<int, array{name: string, price: float, amount: int, purpose: TransactionPurpose}>
     */
    public static function buildLines(Collection $services, int $months): array
    {
        $lines = [];
        foreach ($services as $service) {
            $monthly = round((float) $service->service_total_amount, 2);
            if ($monthly <= 0) {
                continue;
            }
            $name = (string) ($service->tariff?->name ?? 'Услуга');
            $quantity = (int) ($service->quantity ?: 1);
            $lines[] = [
                'name' => ($quantity > 1 ? $name . ' × ' . $quantity : $name) . " ({$months} мес.)",
                'price' => round($monthly * $months, 2),
                'amount' => $months,
                'purpose' => $service->tariff?->is_tariff ? TransactionPurpose::EXTEND_TARIFF : TransactionPurpose::ADDON_PACKAGE,
            ];
        }

        return $lines;
    }

    /** period_from: текущий paid_until (если он в будущем), иначе сегодня; period_to: плюс месяцы. */
    public static function period(?string $paidUntil, int $months, ?Carbon $today = null): array
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $from = $paidUntil ? Carbon::parse($paidUntil)->startOfDay() : $today;
        if ($from->lt($today)) {
            $from = $today;
        }

        return ['from' => $from->toDateString(), 'to' => $from->copy()->addMonthsNoOverflow($months)->toDateString()];
    }

    /** @return array{invoice: Invoice, request: object}|null */
    private function findByKey(string $key, string $hash): ?array
    {
        $row = $this->store->find($key);
        if (!$row) {
            return null;
        }
        if (!hash_equals((string) $row->request_hash, $hash)) {
            throw new CsRenewalException(self::KEY_CONFLICT, 'Idempotency-Key уже использован с другими параметрами.', 409);
        }
        $invoice = $this->findInvoice((int) $row->invoice_id);

        return $invoice ? ['invoice' => $invoice, 'request' => $row] : null;
    }

    protected function findInvoice(int $id): ?Invoice
    {
        return Invoice::query()->with('organization:id,client_id')->find($id);
    }
}
