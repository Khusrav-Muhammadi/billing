<?php

namespace App\Services\Currency;

use App\Models\Currency;
use App\Models\CurrencyRate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Официальный курс доллара Нацбанка Таджикистана (nbt.tj) → currency_rates, пара USD → TJS.
 *
 * Каждый день — новая строка, старые не трогаем. Если курс на эту дату уже есть (в том числе введён вручную),
 * ничего не меняем. Если сайт Нацбанка не ответил, работает последний сохранённый курс.
 */
class NbtRateService
{
    /** Скачок больше этого — скорее ошибка в ленте, чем курс: не записываем, пока человек не проверит. */
    private const MAX_CHANGE = 0.15;

    /** @return array{date: string, rate: float, created: bool} */
    public function syncUsd(?string $date = null): array
    {
        $date ??= now()->toDateString();
        $rate = $this->parse($this->download($date), 'USD');

        $usdId = $this->currencyId('USD');
        $tjsId = $this->currencyId('TJS');
        $pair = fn () => CurrencyRate::query()->where('base_currency_id', $usdId)->where('quote_currency_id', $tjsId);

        $existing = $pair()->whereDate('rate_date', $date)->orderByDesc('id')->first();
        if ($existing) {
            return ['date' => $date, 'rate' => (float) $existing->rate, 'created' => false];
        }

        $previous = (float) $pair()->whereDate('rate_date', '<', $date)->orderByDesc('rate_date')->orderByDesc('id')->value('rate');
        if ($previous > 0 && abs($rate / $previous - 1) > self::MAX_CHANGE) {
            throw new RuntimeException(sprintf('Курс Нацбанка %s слишком отличается от прошлого %s. Проверьте и введите вручную.', $rate, $previous));
        }

        CurrencyRate::query()->create([
            'base_currency_id' => $usdId,
            'quote_currency_id' => $tjsId,
            'rate' => $rate,
            'rate_date' => $date,
        ]);
        Log::info('NBT rate saved', ['date' => $date, 'usd_tjs' => $rate, 'previous' => $previous]);

        return ['date' => $date, 'rate' => $rate, 'created' => true];
    }

    private function download(string $date): string
    {
        $response = Http::connectTimeout(5)->timeout(20)->retry(2, 1000, throw: false)
            ->get((string) config('payments.nbt.rates_url'), ['date' => $date, 'export' => 'xmlout']);
        if (!$response->successful()) {
            throw new RuntimeException('Нацбанк не отдал курс: HTTP ' . $response->status());
        }

        return $response->body();
    }

    /** Сомони за одну единицу валюты (Value / Nominal). */
    public function parse(string $xml, string $code): float
    {
        $previous = libxml_use_internal_errors(true);
        $document = simplexml_load_string(trim($xml), \SimpleXMLElement::class, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($document === false) {
            throw new RuntimeException('Нацбанк вернул не XML.');
        }

        foreach ($document->Valute as $row) {
            if (strtoupper(trim((string) $row->CharCode)) !== $code) {
                continue;
            }
            $value = (float) str_replace(',', '.', trim((string) $row->Value));
            $nominal = (float) (trim((string) $row->Nominal) ?: 1);
            if ($value > 0 && $nominal > 0) {
                return round($value / $nominal, 6);
            }
        }

        throw new RuntimeException("В ленте Нацбанка нет курса {$code}.");
    }

    private function currencyId(string $code): int
    {
        $id = (int) Currency::query()->whereRaw('UPPER(symbol_code) = ?', [$code])->value('id');
        if ($id <= 0) {
            throw new RuntimeException("В справочнике нет валюты {$code}.");
        }

        return $id;
    }
}
