<?php

namespace App\Services\Currency;

use App\Exceptions\CurrencyRateMissingException;
use App\Models\Currency;
use App\Models\CurrencyRate;

/**
 * Единый пересчёт валют для денег: курс берём только из currency_rates (раздел «Курсы валют»), последний на дату.
 * Старая таблица exchange_rates не используется, курса по умолчанию нет: без курса — CurrencyRateMissingException.
 */
class CurrencyConverter
{
    /** Сколько единиц $to в одной единице $from; null — курса нет. */
    public function rate(string $from, string $to, ?string $asOfDate = null): ?float
    {
        $from = self::code($from);
        $to = self::code($to);
        if ($from === '' || $to === '') {
            return null;
        }
        if ($from === $to) {
            return 1.0;
        }

        $ids = [];
        foreach (Currency::query()->get(['id', 'symbol_code']) as $currency) {
            $ids[self::code($currency->symbol_code)] ??= (int) $currency->id;
        }
        if (!isset($ids[$from], $ids[$to])) {
            return null;
        }

        return $this->findPath($this->graph($asOfDate ?: now()->toDateString()), $ids[$from], $ids[$to]);
    }

    /** @throws CurrencyRateMissingException */
    public function requireRate(string $from, string $to, ?string $asOfDate = null): float
    {
        $rate = $this->rate($from, $to, $asOfDate);
        if ($rate === null || $rate <= 0) {
            throw CurrencyRateMissingException::pair(self::code($from), self::code($to));
        }

        return $rate;
    }

    public static function code(mixed $value): string
    {
        $code = strtoupper(trim((string) $value));

        return in_array($code, ['SUM', 'UZB'], true) ? 'UZS' : $code;
    }

    /** @return array<int, array<int, float>> курсы на дату: прямые из таблицы и обратные к ним */
    private function graph(string $asOfDate): array
    {
        $rows = CurrencyRate::query()
            ->where('rate', '>', 0)
            ->where(fn ($q) => $q->whereNull('rate_date')->orWhereDate('rate_date', '<=', $asOfDate))
            ->orderByDesc('rate_date')
            ->orderByDesc('id')
            ->get(['id', 'base_currency_id', 'quote_currency_id', 'rate']);

        $direct = [];
        foreach ($rows as $row) {
            $direct[(int) $row->base_currency_id][(int) $row->quote_currency_id] ??= (float) $row->rate;
        }

        $graph = $direct;
        foreach ($direct as $base => $quotes) {
            foreach ($quotes as $quote => $rate) {
                $graph[$quote][$base] ??= 1 / $rate;
            }
        }

        return $graph;
    }

    /** Прямой курс, а если его нет — кратчайшая цепочка (например UZS → TJS → USD). */
    private function findPath(array $graph, int $from, int $to): ?float
    {
        $queue = [[$from, 1.0]];
        $visited = [$from => true];
        while ($queue !== []) {
            [$id, $rate] = array_shift($queue);
            foreach ($graph[$id] ?? [] as $next => $edge) {
                if (isset($visited[$next])) {
                    continue;
                }
                if ($next === $to) {
                    return $rate * $edge;
                }
                $visited[$next] = true;
                $queue[] = [$next, $rate * $edge];
            }
        }

        return null;
    }
}
