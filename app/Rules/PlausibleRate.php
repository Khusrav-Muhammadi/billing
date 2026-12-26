<?php

namespace App\Rules;

use App\Models\CurrencyRate;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Опечатка в курсе сразу меняет суммы, которые списывают с карт: курс, далёкий от соседнего, не принимаем. */
class PlausibleRate implements ValidationRule
{
    private const MAX_CHANGE = 0.3;

    public function __construct(
        private readonly int $baseCurrencyId,
        private readonly int $quoteCurrencyId,
        private readonly ?int $exceptId = null,
    ) {
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $known = (float) CurrencyRate::query()
            ->where('base_currency_id', $this->baseCurrencyId)
            ->where('quote_currency_id', $this->quoteCurrencyId)
            ->when($this->exceptId, fn ($query) => $query->whereKeyNot($this->exceptId))
            ->orderByDesc('rate_date')
            ->orderByDesc('id')
            ->value('rate');

        if ($known > 0 && is_numeric($value) && abs((float) $value / $known - 1) > self::MAX_CHANGE) {
            $fail(sprintf('Курс %s сильно отличается от последнего известного %s. Проверьте число.', $value, rtrim(rtrim(number_format($known, 6, '.', ''), '0'), '.')));
        }
    }
}
