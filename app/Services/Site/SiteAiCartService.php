<?php

namespace App\Services\Site;

use App\Models\Ai\AiTariffPlan;
use App\Services\Ai\AiTariffPlanCatalogService;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Тарифы ИИ в оплате из CRM. Приходят строками services вида
 * {type: "ai_plan", plan_id, period_months, balance_topup}. Цену и скидку считаем здесь по каталогу,
 * из запроса берём только выбор клиента. Формула та же, что в генераторе КП: остаток текущего месяца
 * + выбранные месяцы со скидкой + запас на ИИ-баланс.
 */
class SiteAiCartService
{
    public const ROW_TYPE = 'ai_plan';

    public function __construct(private readonly AiTariffPlanCatalogService $catalog)
    {
    }

    public static function isAiRow(mixed $row): bool
    {
        return is_array($row) && ($row['type'] ?? null) === self::ROW_TYPE;
    }

    /** @return list<array<string, mixed>> позиции оплаты; ai — данные для commercial_offer_ai_items */
    public function items(mixed $services, string $currency, string $date): array
    {
        $rows = array_values(array_filter(is_array($services) ? $services : [], self::isAiRow(...)));
        if ($rows === []) {
            return [];
        }

        $plans = $this->catalog->forCommercialOffer($date)->keyBy('id');
        $items = [];
        $categories = [];
        foreach ($rows as $row) {
            $plan = $plans->get((int) ($row['plan_id'] ?? 0));
            $price = (float) ($plan['prices_by_currency'][$currency] ?? 0);
            if (!$plan || $price <= 0) {
                throw ValidationException::withMessages(['services' => 'Выбранный тариф ИИ недоступен. Обновите страницу и выберите его снова.']);
            }
            if (in_array($plan['category'], $categories, true)) {
                throw ValidationException::withMessages(['services' => 'Можно выбрать только один тариф ИИ каждого вида.']);
            }
            $categories[] = $plan['category'];
            $items[] = $this->item($plan, $price, max(0, (int) ($row['period_months'] ?? 0)), max(0.0, (float) ($row['balance_topup'] ?? 0)), $date);
        }

        return $items;
    }

    private function item(array $plan, float $price, int $months, float $topUp, string $date): array
    {
        $isCalls = $plan['category'] === AiTariffPlan::CATEGORY_CALL_ANALYSE;
        $period = $months > 0 ? collect($plan['periods'])->firstWhere('months', $months) : null;
        if ($months > 0 && !$period) {
            throw ValidationException::withMessages(['services' => sprintf('Для «%s» нет периода %d мес.', $plan['name'], $months)]);
        }

        $discount = $isCalls ? 0.0 : (float) ($period['discount_percent'] ?? 0);
        $original = round($price * $months, 4);
        $total = round($original * (1 - $discount / 100), 4);
        $currentMonth = $this->restOfMonth($price, $date);
        $topUp = $isCalls ? 0.0 : round($topUp, 2);

        $name = 'ИИ-Агент «' . $plan['name'] . '»' . ($months > 0 ? sprintf(' (текущий месяц +%d мес)', $months) : ' (текущий месяц)');

        return [
            'id' => 0,
            'type' => self::ROW_TYPE,
            'name' => $topUp > 0 ? $name . ', запас на ИИ-баланс' : $name,
            'quantity' => 1,
            'unit_price' => $price,
            'price' => round($currentMonth + $total + $topUp, 4),
            'discount_percent' => $discount,
            'months' => max(1, $months),
            'ai' => [
                'plan_id' => (int) $plan['id'],
                'category' => $plan['category'],
                'period_months' => $months,
                'unit_price' => $price,
                'discount_percent' => $discount,
                'original_price' => $original,
                'total_price' => $total,
                'current_month_amount' => $currentMonth,
                'balance_topup' => $topUp,
            ],
        ];
    }

    /** Цена дней до конца месяца, включая сегодня (как suggestAiBalanceTopup в генераторе). */
    private function restOfMonth(float $price, string $date): float
    {
        $day = Carbon::parse($date);

        return round($price * max(1, $day->daysInMonth - $day->day + 1) / $day->daysInMonth, 2);
    }
}
