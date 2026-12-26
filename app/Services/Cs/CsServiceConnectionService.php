<?php

namespace App\Services\Cs;

use App\Models\Client;
use App\Models\CommercialOffer;
use App\Models\Currency;
use App\Models\Tariff;
use App\Services\CommercialOffers\CrmExtraUserPricing;
use App\Services\Site\SiteOfferCheckoutService;
use App\Services\Site\SiteOrganizationContextService;
use App\Services\Site\SitePaymentLinkService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Подключение доп. услуг по запросу Customer Success.
 *
 * Своей логики цен и оплаты здесь нет: подключение создаёт тот же SiteOfferCheckoutService::extraServices,
 * что и подключение доп. услуг из CRM (crm/site/payment-link): КП connection_extra_services (pending, locked),
 * Payment с позициями, статус КП pending и ссылка оплаты. После оплаты КП (вебхук Alif/Octo или подтверждение
 * вручную) обычные слушатели создают connected_client_services, баланс и реестры — как у любого подключения.
 * Отличие одно: услуги без is_public тоже можно подключать (менеджер CS, а не сайт).
 *
 * Доп. пользователи (extra_users) идут тем же путём, что extra_users в КП доп. услуг: позиция «Доп. пользователи (×N)»
 * по услуге доп. пользователя тарифа (is_extra_user, parent_tariff_id), иначе по самому тарифу. N — сколько добавить.
 * Цена — как в конструкторе КП CRM (extra_user_pricing=crm → CrmExtraUserPricing: цены организации и ступени).
 */
class CsServiceConnectionService
{
    public const NO_ORGANIZATION = 'no_organization';
    public const NO_ACTIVE_TARIFF = 'no_active_tariff';
    public const SERVICE_UNAVAILABLE = 'service_unavailable';
    public const PRICE_NOT_FOUND = 'price_not_found';
    public const EXTRA_USER_PRICE_NOT_FOUND = 'extra_user_price_not_found';
    public const MAX_EXTRA_USERS = 10000;
    public const PAYER_INCOMPLETE = 'payer_incomplete';
    public const PAYMENT_TYPE = 'payment_type_not_allowed';
    public const KEY_CONFLICT = 'idempotency_conflict';
    public const IN_PROGRESS = 'request_in_progress';

    public function __construct(
        private readonly CsSubscriptionService $subscriptions,
        private readonly SiteOfferCheckoutService $checkout,
        private readonly SiteOrganizationContextService $organizationContext,
        private readonly CsServiceConnectionStore $store,
    ) {
    }

    /**
     * @param  list<array{service_id: int, quantity?: int}>  $items  может быть пустым, если $extraUsers > 0
     * @param  int  $extraUsers  сколько доп. пользователей добавить к тарифу клиента
     * @return array{connection: array<string, mixed>, created: bool}
     *
     * @throws CsRenewalException
     */
    public function connect(Client $client, array $items, ?string $comment, ?int $periodMonths, ?string $paymentType, string $key, string $actor, int $extraUsers = 0): array
    {
        $services = self::normalizeItems($items);
        $periodMonths = max(1, min(12, (int) ($periodMonths ?: 1)));
        $extraUsers = max(0, min(self::MAX_EXTRA_USERS, $extraUsers));
        $hash = self::requestHash((int) $client->id, $services, $periodMonths, (string) $paymentType, $extraUsers);

        if ($existing = $this->findByKey($key, $hash)) {
            return ['connection' => $existing, 'created' => false];
        }

        $lock = Cache::lock('cs-service-connection:' . sha1($key), 30);
        if (!$lock->get()) {
            throw new CsRenewalException(self::IN_PROGRESS, 'Запрос с этим Idempotency-Key уже выполняется.', 409);
        }

        try {
            if ($existing = $this->findByKey($key, $hash)) {
                return ['connection' => $existing, 'created' => false];
            }

            ['organization' => $organization] = $this->subscriptions->resolveServices($client);
            if (!$organization) {
                throw new CsRenewalException(self::NO_ORGANIZATION, 'У клиента нет организации в billing.', 422);
            }

            try {
                $context = $this->organizationContext->resolve((int) $organization->id);
                $type = $paymentType ? $this->organizationContext->normalizePaymentType($paymentType) : self::defaultPaymentType($context['payment_method_codes'] ?? []);

                $payload = [
                    'organization_id' => (int) $organization->id,
                    'payment_type' => $type,
                    'period_months' => $periodMonths,
                    'services' => array_map(fn (array $s) => ['id' => $s['service_id'], 'quantity' => $s['quantity']], $services),
                ];
                if ($extraUsers > 0) {
                    $payload['extra_users'] = $extraUsers;
                    $payload['extra_user_pricing'] = 'crm'; // цена как в КП доп. услуг CRM (цены организации, ступени)
                }

                $result = $this->checkout->extraServices($payload, false);
            } catch (ValidationException $e) {
                throw self::fromValidation($e);
            }

            try {
                $this->store->insert([
                    'idempotency_key' => $key,
                    'client_id' => (int) $client->id,
                    'request_hash' => $hash,
                    'commercial_offer_id' => (int) $result['offer_id'],
                    'payment_id' => (int) $result['payment_id'],
                    'payment_type' => (string) $result['payment_type'],
                    'payment_url' => $result['payment_url'] ?? null,
                    'comment' => $comment !== null && trim($comment) !== '' ? mb_substr(trim($comment), 0, 2000) : null,
                    'actor' => mb_substr($actor, 0, 191),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } catch (QueryException $e) {
                if ($existing = $this->findByKey($key, $hash)) {
                    return ['connection' => $existing, 'created' => false];
                }
                throw $e;
            }

            return ['connection' => $this->present((int) $result['offer_id']) ?? [], 'created' => true];
        } finally {
            $lock->release();
        }
    }

    /** Подключение, созданное через CS, по id КП (для сверки статуса). */
    public function present(int $offerId): ?array
    {
        $row = $this->store->byOffer($offerId);
        $offer = $row ? CommercialOffer::query()->with(['items.tariff:id,name,is_extra_user', 'latestOfferStatus', 'organization:id,client_id'])->find($offerId) : null;
        if (!$row || !$offer) {
            return null;
        }

        return self::shape($offer, $row);
    }

    /** @return array<string, mixed> */
    public static function shape(CommercialOffer $offer, object $row): array
    {
        $status = (string) ($offer->latestOfferStatus?->status ?: $offer->status ?: 'pending');
        $paid = $status === 'paid' || (string) $offer->status === 'paid';
        // Позиции КП — в валюте клиента, а amount/currency — сколько спишет карта. Отдаём позиции в той же валюте.
        $rate = strtoupper((string) $offer->payable_currency) !== strtoupper((string) $offer->currency) && (float) $offer->conversion_rate > 0
            ? (float) $offer->conversion_rate
            : 1.0;
        $discount = $offer->clientDiscount();

        return [
            'id' => (int) $offer->id,
            'number' => 'КП-' . $offer->id,
            'client_id' => (int) $row->client_id,
            'payment_id' => $row->payment_id ? (int) $row->payment_id : null,
            'amount' => number_format((float) $offer->payable_total, 2, '.', ''),
            'currency' => strtoupper((string) ($offer->payable_currency ?: $offer->currency)),
            'period_months' => (int) $offer->period_months,
            'status' => $paid ? 'paid' : $status,
            'paid' => $paid,
            'paid_at' => $paid ? ($offer->latestOfferStatus?->updated_at ?? $offer->updated_at)?->toIso8601String() : null,
            'payment_type' => (string) $row->payment_type,
            'payment_url' => $row->payment_url,
            'comment' => $row->comment,
            'extra_users' => (int) $offer->extra_users,
            'items' => $offer->items->map(fn ($i) => [
                'service_id' => (int) $i->tariff_id,
                'name' => (string) ($i->tariff?->name ?? ''),
                'is_extra_user' => (bool) $i->tariff?->is_extra_user,
                'quantity' => (int) $i->quantity,
                'months' => (int) $i->months,
                'amount' => number_format((float) $i->total_price * $rate, 2, '.', ''),
            ])->values()->all(),
            'created_at' => $offer->created_at?->toIso8601String(),
            // Позиции — по полной цене, amount — со скидкой клиента. Без скидки ключа нет.
        ] + ($discount !== null ? ['discount' => [
            'amount' => number_format($discount['amount'] * $rate, 2, '.', ''),
            'currency' => strtoupper((string) ($offer->payable_currency ?: $offer->currency)),
        ]] : []);
    }

    /**
     * Каталог для CS: все услуги, кроме тарифов и доп. пользователей тарифа (их подключают полем extra_users, цена — GET clients/{id}/extra-users).
     * Цены — из прайслиста (тот же SitePaymentLinkService, что считает подключение), во всех валютах, где цена есть.
     *
     * @return list<array<string, mixed>>
     */
    public static function catalog(SitePaymentLinkService $prices): array
    {
        $codes = self::currencyCodes();
        $today = strtotime(date('Y-m-d'));

        return Tariff::query()
            ->where(fn ($q) => $q->where('is_tariff', false)->orWhereNull('is_tariff'))
            ->where(fn ($q) => $q->whereNull('is_extra_user')->orWhere('is_extra_user', false))
            ->whereNull('partner_id')
            ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', date('Y-m-d')))
            ->with(['prices.currency:id,symbol_code'])
            ->orderBy('id')
            ->get()
            ->reject(fn (Tariff $t) => Tariff::isDedicatedTelegramChannelLine((string) $t->name))
            ->map(function (Tariff $t) use ($codes, $prices, $today) {
                $byCurrency = [];
                foreach ($codes as $code) {
                    $p = $prices->priceOrZero($t, $code, $today);
                    if ($p > 0) {
                        $byCurrency[$code] = number_format($p, 2, '.', '');
                    }
                }

                return [
                    'id' => (int) $t->id,
                    'name' => (string) $t->name,
                    'category' => $t->category ? (string) $t->category : null,
                    'type' => $t->type ? (string) $t->type : null,
                    'unit' => $t->is_one_time ? ((string) ($t->one_time_label ?: 'разово')) : 'мес.',
                    'is_one_time' => (bool) $t->is_one_time,
                    'quantity_allowed' => (bool) $t->can_increase,
                    'is_public' => (bool) $t->is_public,
                    'prices' => $byCurrency,
                ];
            })
            ->filter(fn (array $s) => $s['prices'] !== [])
            ->values()
            ->all();
    }

    /**
     * Доп. пользователи для клиента — цены как в конструкторе КП CRM (CrmExtraUserPricing: цены организации, ступени).
     * add — сколько добавить (для ступени), по умолчанию 1. prices — цена за пользователя в месяц при подключении
     * (КП доп. услуг CRM: ступень по «пользователи тарифа + add»), renewal_prices — при продлении (КП продления CRM:
     * «пользователи тарифа + current + add»). base_prices — без ступеней (цена организации или общая), tiers — ступени.
     * Нулевые цены (есть ступени, но ни одна не подошла) не отдаём. available=false и reason:
     * no_organization | no_active_tariff | extra_user_price_not_found.
     *
     * @return array<string, mixed>
     */
    public function extraUsers(Client $client, CrmExtraUserPricing $pricing, int $add = 1): array
    {
        $add = max(0, min(self::MAX_EXTRA_USERS, $add));
        ['organization' => $organization, 'services' => $services] = $this->subscriptions->resolveServices($client);
        $current = self::currentExtraUsers($services);
        $out = [
            'client_id' => (int) $client->id,
            'available' => false,
            'reason' => null,
            'message' => null,
            'tariff' => null,
            'service_id' => null,
            'current' => $current,
            'add' => $add,
            'currency' => null,
            'price' => null,
            'prices' => [],
            'renewal_price' => null,
            'renewal_prices' => [],
            'base_prices' => [],
            'tiers' => [],
            'min' => 0,
            'max' => self::MAX_EXTRA_USERS,
        ];
        if (!$organization) {
            return ['reason' => self::NO_ORGANIZATION, 'message' => 'У клиента нет организации в billing.'] + $out;
        }

        $tariffId = $this->checkout->activeTariffId((int) $organization->id);
        $tariff = $tariffId ? Tariff::query()->find($tariffId) : null;
        if (!$tariff) {
            return ['reason' => self::NO_ACTIVE_TARIFF, 'message' => 'У клиента нет активного тарифа в billing.'] + $out;
        }

        try {
            $currency = (string) $this->organizationContext->resolve((int) $organization->id)['currency'];
        } catch (ValidationException) {
            $currency = null; // нет страны или валюты: цены всё равно отдаём по валютам
        }

        $orgId = (int) $organization->id;
        $users = (int) ($tariff->user_count ?? 0);
        $base = $pricing->prices($tariff, $orgId);
        $tiers = $pricing->tiers($tariff, $orgId);
        $money = fn (float $v) => number_format($v, 2, '.', '');
        $at = function (int $totalUsers) use ($base, $tiers, $money): array {
            $outPrices = [];
            foreach (self::currencyCodes() as $code) {
                $p = CrmExtraUserPricing::pick($base, $tiers, $code, $totalUsers);
                if ($p > 0) {
                    $outPrices[$code] = $money($p);
                }
            }

            return $outPrices;
        };
        $byCurrency = $at($users + max(1, $add));
        $renewal = $at($users + $current + max(1, $add));

        $out = [
            'tariff' => ['id' => (int) $tariff->id, 'name' => (string) $tariff->name, 'users' => $users],
            'service_id' => $pricing->serviceId($tariff),
            'currency' => $currency,
            'price' => $currency !== null ? ($byCurrency[$currency] ?? null) : null,
            'prices' => $byCurrency,
            'renewal_price' => $currency !== null ? ($renewal[$currency] ?? null) : null,
            'renewal_prices' => $renewal,
            'base_prices' => array_map($money, array_filter($base, fn ($v) => $v > 0)),
            'tiers' => array_map(fn ($list) => array_map(fn ($t) => ['from' => $t['from'], 'to' => $t['to'], 'unit_price' => $money($t['unit_price'])], $list), array_filter($tiers)),
        ] + $out;

        if ($byCurrency === [] && $renewal === []) {
            return ['reason' => self::EXTRA_USER_PRICE_NOT_FOUND, 'message' => sprintf('В прайслисте нет цены доп. пользователя для тарифа «%s».', $tariff->name)] + $out;
        }

        return ['available' => true] + $out;
    }

    /** Сколько доп. пользователей подключено: сумма количества активных услуг is_extra_user. */
    public static function currentExtraUsers(iterable $services): int
    {
        $n = 0;
        foreach ($services as $s) {
            if ($s->tariff && (bool) $s->tariff->is_extra_user) {
                $n += max(1, (int) ($s->quantity ?: 1));
            }
        }

        return $n;
    }

    /** @return \Illuminate\Support\Collection<int, string> коды валют прайслиста */
    private static function currencyCodes(): \Illuminate\Support\Collection
    {
        return Currency::query()->orderBy('id')->pluck('symbol_code')
            ->map(fn ($c) => strtoupper(trim((string) $c)))->filter()->unique()->values();
    }

    /** Счёт там, где он есть (Узбекистан), иначе первый доступный способ (Visa). */
    public static function defaultPaymentType(array $allowed): string
    {
        return in_array('invoice', $allowed, true) ? 'invoice' : (string) ($allowed[0] ?? 'invoice');
    }

    /**
     * @return list<array{service_id: int, quantity: int}>  одинаковые услуги складываются
     */
    public static function normalizeItems(array $items): array
    {
        $out = [];
        foreach ($items as $i) {
            $id = (int) ($i['service_id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $out[$id] = ($out[$id] ?? 0) + max(1, (int) ($i['quantity'] ?? 1));
        }
        ksort($out);

        return array_map(fn ($id, $q) => ['service_id' => (int) $id, 'quantity' => (int) $q], array_keys($out), array_values($out));
    }

    /** Без доп. пользователей ключ прежний: повтор старых запросов не даёт idempotency_conflict. */
    public static function requestHash(int $clientId, array $services, int $months, string $paymentType, int $extraUsers = 0): string
    {
        return hash('sha256', $clientId . '|' . json_encode($services) . '|' . $months . '|' . strtolower($paymentType)
            . ($extraUsers > 0 ? '|extra_users:' . $extraUsers : ''));
    }

    /** ValidationException общего сервиса → понятный код ошибки CS API. */
    public static function fromValidation(ValidationException $e): CsRenewalException
    {
        $errors = $e->errors();
        $field = (string) (array_key_first($errors) ?? '');
        $message = (string) ($errors[$field][0] ?? $e->getMessage());

        $code = match (true) {
            $field === 'organization_id' && str_contains($message, 'тариф') => self::NO_ACTIVE_TARIFF,
            $field === 'currency' => self::PRICE_NOT_FOUND,
            $field === 'extra_users' => self::EXTRA_USER_PRICE_NOT_FOUND,
            $field === 'services' => self::SERVICE_UNAVAILABLE,
            $field === 'payment_type' => self::PAYMENT_TYPE,
            in_array($field, ['name', 'phone', 'email'], true) => self::PAYER_INCOMPLETE,
            default => 'validation_failed',
        };

        return new CsRenewalException($code, $message, 422);
    }

    private function findByKey(string $key, string $hash): ?array
    {
        $row = $this->store->find($key);
        if (!$row) {
            return null;
        }
        if (!hash_equals((string) $row->request_hash, $hash)) {
            throw new CsRenewalException(self::KEY_CONFLICT, 'Idempotency-Key уже использован с другими параметрами.', 409);
        }

        return $this->present((int) $row->commercial_offer_id);
    }
}
