<?php

namespace App\Services\Discounts;

use App\Exceptions\CheckoutUnavailableException;
use App\Exceptions\CurrencyRateMissingException;
use App\Models\ClientDiscount;
use App\Models\ClientDiscountUsage;
use App\Models\CommercialOffer;
use App\Services\Currency\CurrencyConverter;
use App\Services\Payment\CardPaymentCurrencyService;
use App\Support\CurrencyResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Скидка клиенту (раздел «Скидки клиентам»): резерв при создании оплаты, списание после неё, возврат при отмене.
 *
 * Цена КП не меняется (grand_total, позиции): от неё считаются баланс клиента и ежемесячные списания.
 * Меняется сумма к оплате — payable_total, платёж и его позиции — до пересчёта под карту
 * (CardPaymentCurrencyService). Скидка КП лежит в CommercialOffer::clientDiscount(), остатки — в client_discount_usages.
 *
 * Порядок блокировок везде один: сначала строка КП, потом документы скидок организации, потом списания.
 */
class ClientDiscountService
{
    /** Сколько ждём оплату по ссылке, которую клиент уже открыл у провайдера (Octo живёт 15 минут). */
    public const HOLD_MINUTES = 15;

    public const TAKEN_MESSAGE = 'Скидка из этого КП уже использована в другой оплате, отменена или закончилась. Создайте оплату по КП заново: сумма пересчитается.';

    public function __construct(
        private readonly CurrencyConverter $converter,
        private readonly CardPaymentCurrencyService $cardCurrency,
    ) {
    }

    /**
     * Сумма к оплате из сохранённого КП: до скидки и до пересчёта под карту.
     *
     * @return array{currency: string, total: float, conversion_rate: ?float}
     */
    public function fullPayable(CommercialOffer $offer): array
    {
        return $offer->clientDiscount()['payable_before'] ?? $this->cardCurrency->basePayable($offer);
    }

    /**
     * Считает скидку, резервирует её за КП и уменьшает сумму к оплате. Повторный вызов считает от полной суммы,
     * поэтому новая ссылка на то же КП скидку второй раз не применяет.
     *
     * @param  bool  $replaceable  оплату создаёт сам клиент в CRM: его следующая оплата заберёт эту скидку себе
     * @param  array{currency: string, total: float, conversion_rate: ?float}|null  $full  полная сумма, если в КП уже лежит пересчитанная
     * @return array{amount: float, currency: string, payable: float}|null  null — скидки нет, к оплате полная сумма
     *
     * @throws CheckoutUnavailableException  скидка занята ссылкой, которую клиент уже открыл
     * @throws CurrencyRateMissingException  валюта скидки и КП разные, а курса нет
     */
    public function apply(CommercialOffer $offer, bool $replaceable = false, ?array $full = null): ?array
    {
        if ((string) $offer->request_type === 'ai_topup') {
            return null; // пополнение ИИ-счёта: сколько заплатил, столько и зачислено
        }
        if (!ClientDiscount::query()->where('organization_id', $offer->organization_id)->exists()) {
            return null;
        }

        return DB::transaction(function () use ($offer, $replaceable, $full): ?array {
            $this->lockUnpaid($offer);
            $full ??= $this->fullPayable($offer);
            [$documents, $usages] = $this->lockDiscounts((int) $offer->organization_id);
            $others = $usages->where('commercial_offer_id', '!=', $offer->id);

            $plan = $this->calculate($offer, $full, $documents, $others);
            $this->assertNotHeld($offer, $full, $documents, $others, $plan);

            // Прошлый резерв этого КП и брошенные оплаты клиента по тем же документам освобождаем.
            $documentIds = array_column($plan['lines'] ?? [], 'discount_id');
            $this->markReleased($usages->filter(fn (ClientDiscountUsage $u): bool => (int) $u->commercial_offer_id === (int) $offer->id
                ? $u->status === ClientDiscountUsage::RESERVED
                : $u->canBeReplaced() && !$u->isHeld() && in_array((int) $u->client_discount_id, $documentIds, true)));

            if ($plan === null) {
                $this->restoreFullPayable($offer, $full);

                return null;
            }

            $offerCurrencyId = CurrencyResolver::idFromCode($plan['currency']);
            foreach ($plan['lines'] as $line) {
                ClientDiscountUsage::query()->updateOrCreate(
                    ['client_discount_id' => $line['discount_id'], 'commercial_offer_id' => $offer->id],
                    [
                        'organization_id' => $offer->organization_id,
                        'status' => ClientDiscountUsage::RESERVED,
                        'amount' => $line['amount'],
                        'currency_id' => $line['currency_id'] ?? $offerCurrencyId,
                        'offer_amount' => $line['offer_amount'],
                        'offer_currency_id' => $offerCurrencyId,
                        'is_replaceable' => $replaceable,
                        'held_until' => null,
                        'used_at' => null,
                        'released_at' => null,
                    ]
                );
            }

            $snapshot = $this->snapshotWithoutPayable($offer);
            $snapshot[CommercialOffer::CLIENT_DISCOUNT_KEY] = [
                'amount' => $this->money($plan['amount']),
                'currency' => $plan['currency'],
                'base' => $this->money($plan['base']),
                'payable' => $this->money($plan['payable']),
                'payable_before' => $full,
            ];
            $offer->forceFill([
                'payable_currency' => $full['currency'],
                'payable_total' => $plan['payable'],
                'conversion_rate' => $full['conversion_rate'],
                'snapshot' => $snapshot,
            ])->save();

            return ['amount' => $plan['amount'], 'currency' => $plan['currency'], 'payable' => $plan['payable']];
        });
    }

    /**
     * Что будет при создании оплаты этого КП, без записи: для окна оплаты в генераторе. null — скидки нет.
     *
     * @return array{amount: float, currency: string, payable: float, payable_before: float, payable_currency: string}|null
     */
    public function preview(CommercialOffer $offer): ?array
    {
        if ((string) $offer->request_type === 'ai_topup') {
            return null;
        }
        $documents = ClientDiscount::query()->effective()->where('organization_id', $offer->organization_id)->orderBy('id')->get();
        if ($documents->isEmpty()) {
            return null;
        }
        $full = $this->fullPayable($offer);
        $others = ClientDiscountUsage::query()
            ->whereIn('client_discount_id', $documents->modelKeys())
            ->where('commercial_offer_id', '!=', $offer->id)
            ->get();
        $plan = $this->calculate($offer, $full, $documents, $others);

        return $plan === null ? null : [
            'amount' => $plan['amount'],
            'currency' => $plan['currency'],
            'payable' => $plan['payable'],
            'payable_before' => round($full['total'], 2),
            'payable_currency' => $full['currency'],
        ];
    }

    /**
     * Скидка, которую клиент получит при следующей оплате из CRM. null — скидок нет.
     *
     * @return array{percent: array{value: float, once: bool, expires_on: ?string}|null, balance: array{amount: float, currency: string, expires_on: ?string}|null}|null
     */
    public function availableFor(int $organizationId, string $currency): ?array
    {
        $documents = ClientDiscount::query()->effective()->with(['currency:id,symbol_code', 'usages'])->where('organization_id', $organizationId)->orderBy('id')->get();
        // Открытую, но не оплаченную ссылку не считаем: пока денег нет, скидка остаётся у клиента.
        $free = $documents->filter(fn (ClientDiscount $d): bool => $d->hasRemainder($this->occupying($d->usages, ignoreHeld: true)));
        $percent = $this->bestPercent($free);

        $amount = 0.0;
        $expires = [];
        foreach ($free->reject(fn (ClientDiscount $d): bool => $d->isPercent()) as $document) {
            $rate = $this->converter->rate((string) $document->currency?->symbol_code, $currency);
            if ($rate === null) {
                continue;
            }
            $amount += round($document->remainingAmount($this->occupying($document->usages, ignoreHeld: true)) * $rate, 2);
            $expires[] = $document->expires_on?->toDateString();
        }
        if (!$percent && $amount <= 0) {
            return null;
        }

        return [
            'percent' => $percent ? [
                'value' => (float) $percent->percent,
                'once' => !$percent->is_reusable,
                'expires_on' => $percent->expires_on?->toDateString(),
            ] : null,
            // expires_on — ближайший срок: если документов несколько, раньше сгорит этот.
            'balance' => $amount > 0 ? [
                'amount' => round($amount, 2),
                'currency' => $currency,
                'expires_on' => min(array_filter($expires) ?: [null]),
            ] : null,
        ];
    }

    /**
     * Можно ли принять по КП сумму со скидкой: резерв на месте или его удалось вернуть.
     * false — скидку уже забрала другая оплата, документ отменили или он истёк.
     */
    public function reclaim(CommercialOffer $offer): bool
    {
        if ($offer->clientDiscount() === null) {
            return true;
        }

        return DB::transaction(function () use ($offer): bool {
            [$documents, $usages] = $this->lockDiscounts((int) $offer->organization_id);
            $own = $usages->where('commercial_offer_id', $offer->id);
            if ($own->isEmpty()) {
                return false;
            }

            $released = $own->where('status', ClientDiscountUsage::RELEASED);
            foreach ($released as $usage) {
                $document = $documents->find($usage->client_discount_id);
                $others = $usages->where('client_discount_id', $usage->client_discount_id)->where('id', '!=', $usage->id);
                if (!$document?->isEffective() || !$document->hasRemainder($others)
                    || (!$document->isPercent() && $document->remainingAmount($others) < (float) $usage->amount)) {
                    return false;
                }
            }
            foreach ($released as $usage) {
                $usage->update(['status' => ClientDiscountUsage::RESERVED, 'released_at' => null]);
            }

            return true;
        });
    }

    /**
     * Клиент переходит к провайдеру по ссылке со скидкой.
     *
     * @param  bool  $linkStaysAlive  провайдер примет старую ссылку, даже если появится новое КП (Octo, Alif)
     *
     * @throws CheckoutUnavailableException
     */
    public function holdForCheckout(CommercialOffer $offer, bool $linkStaysAlive): void
    {
        if ($offer->clientDiscount() === null) {
            return;
        }

        DB::transaction(function () use ($offer, $linkStaysAlive): void {
            if (!$this->reclaim($offer)) {
                throw new CheckoutUnavailableException('Этот счёт уже не действует: скидка из него использована в другой оплате или закончилась. Откройте последнюю ссылку на оплату или создайте новую.');
            }
            if ($linkStaysAlive) {
                $this->usagesOf($offer)->where('status', ClientDiscountUsage::RESERVED)->update(['held_until' => now()->addMinutes(self::HOLD_MINUTES)]);
            }
        });
    }

    /** КП оплачено: резерв становится списанием. Повторный вызов ничего не меняет. */
    public function settle(CommercialOffer $offer): void
    {
        if ($offer->clientDiscount() === null) {
            return;
        }

        DB::transaction(function () use ($offer): void {
            if (!$this->reclaim($offer)) {
                // Деньги уже пришли со скидкой, отказать нельзя: записываем факт и зовём разобраться.
                Log::critical('Client discount: paid offer used a discount that is no longer available', [
                    'commercial_offer_id' => $offer->id,
                    'organization_id' => $offer->organization_id,
                ]);
            }
            $this->usagesOf($offer)->where('status', '!=', ClientDiscountUsage::USED)->update([
                'status' => ClientDiscountUsage::USED,
                'used_at' => now(),
                'held_until' => null,
                'released_at' => null,
            ]);
        });
    }

    /** Оплату КП отменили задним числом: списание снова становится резервом. */
    public function revert(CommercialOffer $offer): void
    {
        if ($offer->clientDiscount() !== null) {
            $this->usagesOf($offer)->where('status', ClientDiscountUsage::USED)->update(['status' => ClientDiscountUsage::RESERVED, 'used_at' => null]);
        }
    }

    /** КП отменено: резерв возвращается клиенту. Списанное по оплаченному КП не трогаем. */
    public function release(CommercialOffer $offer): void
    {
        if ($offer->clientDiscount() !== null) {
            $this->usagesOf($offer)->where('status', ClientDiscountUsage::RESERVED)->update([
                'status' => ClientDiscountUsage::RELEASED,
                'released_at' => now(),
                'held_until' => null,
            ]);
        }
    }

    /** КП пересохраняют: сумма к оплате считается заново, прежняя скидка больше не действует. Модель сохраняет вызывающий. */
    public function forget(CommercialOffer $offer): void
    {
        if ($offer->clientDiscount() === null) {
            return;
        }
        $this->release($offer);
        $snapshot = $offer->snapshot;
        unset($snapshot[CommercialOffer::CLIENT_DISCOUNT_KEY]);
        $offer->snapshot = $snapshot !== [] ? $snapshot : null;
    }

    /**
     * Позиции оплаты, уменьшенные до суммы со скидкой: до цента и без нулевых строк, иначе провайдер не примет корзину.
     *
     * @param  list<array<string, mixed>>  $items  у каждой позиции price
     * @return list<array<string, mixed>>
     */
    public static function scaleItems(array $items, float $total): array
    {
        $target = (int) round($total * 100);
        $sum = array_sum(array_map(static fn (array $i): float => (float) $i['price'], $items));
        if ($sum <= 0 || $target <= 0) {
            return $items;
        }

        $cents = array_map(static fn (array $i): int => (float) $i['price'] > 0 ? max(1, (int) round((float) $i['price'] / $sum * $target)) : 0, $items);
        $largest = array_search(max($cents), $cents, true);
        $cents[$largest] += $target - array_sum($cents);
        if ($cents[$largest] < 1) {
            return [['name' => 'Оплата подключения', 'price' => $target / 100] + $items[$largest]];
        }
        foreach ($items as $key => $item) {
            $items[$key]['price'] = $cents[$key] / 100;
        }

        return $items;
    }

    /**
     * Скидка для КП: сначала один процент (самый большой), затем виртуальные деньги — раньше те, что раньше сгорят.
     *
     * @param  Collection<int, ClientDiscount>  $documents
     * @param  Collection<int, ClientDiscountUsage>  $others  списания в других КП
     * @return array{amount: float, currency: string, base: float, payable: float, lines: list<array{discount_id: int, amount: float, currency_id: ?int, offer_amount: float}>}|null
     */
    private function calculate(CommercialOffer $offer, array $full, Collection $documents, Collection $others, bool $ignoreHeld = false): ?array
    {
        $currency = CurrencyConverter::code($offer->currency);
        [$base, $excluded] = $this->discountBase($offer);
        if ($base <= 0 || $full['total'] <= 0) {
            return null;
        }

        $usages = fn (ClientDiscount $d): Collection => $this->occupying($others->where('client_discount_id', $d->id), $ignoreHeld);
        $documents = $documents->filter(fn (ClientDiscount $d): bool => $d->isEffective() && $d->hasRemainder($usages($d)));
        $left = $base;
        $lines = [];

        if ($percent = $this->bestPercent($documents)) {
            $take = min($left, round($base * (float) $percent->percent / 100, 2));
            if ($take > 0) {
                $lines[] = ['discount_id' => (int) $percent->id, 'amount' => $take, 'currency_id' => null, 'offer_amount' => $take];
                $left = round($left - $take, 4);
            }
        }

        $money = $documents->reject(fn (ClientDiscount $d): bool => $d->isPercent())
            ->sortBy(fn (ClientDiscount $d): array => [$d->expires_on?->toDateString() ?? '9999-12-31', (int) $d->id]);
        foreach ($money as $document) {
            if ($left <= 0) {
                break;
            }
            $available = $document->remainingAmount($usages($document));
            $documentCurrency = CurrencyConverter::code($document->currency?->symbol_code);
            $rate = $documentCurrency === $currency ? 1.0 : $this->converter->requireRate($documentCurrency, $currency);
            $availableInOffer = round($available * $rate, 2);
            $take = min($left, $availableInOffer);
            if ($take <= 0) {
                continue;
            }
            $lines[] = [
                'discount_id' => (int) $document->id,
                'amount' => $take >= $availableInOffer ? $available : min($available, round($take / $rate, 4)),
                'currency_id' => (int) $document->currency_id,
                'offer_amount' => $take,
            ];
            $left = round($left - $take, 4);
        }
        if ($lines === []) {
            return null;
        }

        $amount = round(array_sum(array_column($lines, 'offer_amount')), 4);
        // Партнёр платит за клиента меньше цены КП (без своей комиссии), поэтому уменьшаем его сумму в той же доле.
        // Внешние услуги и пополнение ИИ-счёта внутри КП остаются в сумме к оплате целиком.
        $payableBase = max(0.0, $full['total'] - $excluded * ($full['conversion_rate'] ?? 1.0));

        return [
            'amount' => $amount,
            'currency' => $currency,
            'base' => $base,
            'payable' => max(0.0, round($full['total'] - $payableBase * $amount / $base, 2)),
            'lines' => $lines,
        ];
    }

    /**
     * С какой части цены даём скидку: без внешних услуг (деньги чужого поставщика) и пополнения ИИ-счёта.
     *
     * @return array{0: float, 1: float} [сумма для скидки, исключённая сумма] в валюте КП
     */
    private function discountBase(CommercialOffer $offer): array
    {
        $external = $offer->items()->with('tariff:id,is_external')->get()
            ->filter(fn ($item): bool => (bool) $item->tariff?->is_external)
            ->sum(fn ($item): float => (float) $item->total_price);
        $topUp = (float) $offer->aiItems()->sum('balance_topup');
        $excluded = round($external + $topUp, 4);

        return [max(0.0, round((float) $offer->grand_total - $excluded, 4)), $excluded];
    }

    /** @param  Collection<int, ClientDiscount>  $documents */
    private function bestPercent(Collection $documents): ?ClientDiscount
    {
        return $documents->filter(fn (ClientDiscount $d): bool => $d->isPercent())
            ->sortBy(fn (ClientDiscount $d): array => [-(float) $d->percent, (int) $d->is_reusable, (int) $d->id])
            ->first();
    }

    /**
     * Списания, которые занимают скидку для новой оплаты: брошенные оплаты клиента не занимают, она их заменит.
     *
     * @param  Collection<int, ClientDiscountUsage>  $usages
     * @return Collection<int, ClientDiscountUsage>
     */
    private function occupying(Collection $usages, bool $ignoreHeld = false): Collection
    {
        return $usages->filter(fn (ClientDiscountUsage $u): bool => $u->isActive()
            && !($u->canBeReplaced() && ($ignoreHeld || !$u->isHeld())));
    }

    /** Клиент прямо сейчас платит по другой ссылке с этой скидкой: вторую ссылку с ней выдать нельзя, без неё — нечестно. */
    private function assertNotHeld(CommercialOffer $offer, array $full, Collection $documents, Collection $others, ?array $plan): void
    {
        $held = $others->filter(fn (ClientDiscountUsage $u): bool => $u->canBeReplaced() && $u->isHeld());
        if ($held->isEmpty()) {
            return;
        }
        $withoutHold = $this->calculate($offer, $full, $documents, $others, ignoreHeld: true);
        if (($withoutHold['amount'] ?? 0.0) > ($plan['amount'] ?? 0.0)) {
            throw new CheckoutUnavailableException(sprintf(
                'Скидка клиента занята: уже открыта оплата по КП №%d. Завершите её или создайте новую после %s.',
                $held->first()->commercial_offer_id,
                $held->max('held_until')->format('H:i')
            ));
        }
    }

    /** Блокирует КП и берёт свежие данные: параллельный запрос мог его оплатить или пересчитать. */
    private function lockUnpaid(CommercialOffer $offer): void
    {
        $locked = CommercialOffer::query()->whereKey($offer->id)->lockForUpdate()->firstOrFail();
        if ((string) $locked->status === 'paid') {
            throw new CheckoutUnavailableException('Это подключение уже оплачено.');
        }
        $offer->setRawAttributes($locked->getAttributes(), true);
    }

    /**
     * Документы и списания организации под блокировкой. Списания тоже читаем с блокировкой: обычный SELECT
     * в MySQL после ожидания вернул бы старый снимок, и две параллельные оплаты взяли бы одну скидку.
     *
     * @return array{0: \Illuminate\Database\Eloquent\Collection<int, ClientDiscount>, 1: \Illuminate\Database\Eloquent\Collection<int, ClientDiscountUsage>}
     */
    private function lockDiscounts(int $organizationId): array
    {
        $documents = ClientDiscount::query()->where('organization_id', $organizationId)->orderBy('id')->lockForUpdate()->get();
        $documents->load('currency:id,symbol_code');

        return [
            $documents,
            ClientDiscountUsage::query()->whereIn('client_discount_id', $documents->modelKeys())->orderBy('id')->lockForUpdate()->get(),
        ];
    }

    /** @param  Collection<int, ClientDiscountUsage>  $usages */
    private function markReleased(Collection $usages): void
    {
        foreach ($usages as $usage) {
            $usage->update(['status' => ClientDiscountUsage::RELEASED, 'released_at' => now(), 'held_until' => null]);
        }
    }

    /** Скидки больше нет: если КП было посчитано с ней, возвращаем полную сумму. */
    private function restoreFullPayable(CommercialOffer $offer, array $full): void
    {
        if ($offer->clientDiscount() === null) {
            return;
        }
        $snapshot = $this->snapshotWithoutPayable($offer);
        $offer->forceFill([
            'payable_currency' => $full['currency'],
            'payable_total' => $full['total'],
            'conversion_rate' => $full['conversion_rate'],
            'snapshot' => $snapshot !== [] ? $snapshot : null,
        ])->save();
    }

    /** @return array<string, mixed> */
    private function snapshotWithoutPayable(CommercialOffer $offer): array
    {
        $snapshot = is_array($offer->snapshot) ? $offer->snapshot : [];
        unset($snapshot[CardPaymentCurrencyService::SNAPSHOT_KEY], $snapshot[CommercialOffer::CLIENT_DISCOUNT_KEY]);

        return $snapshot;
    }

    private function usagesOf(CommercialOffer $offer)
    {
        return ClientDiscountUsage::query()->where('commercial_offer_id', $offer->id);
    }

    private function money(float $value): string
    {
        return number_format($value, 4, '.', '');
    }
}
