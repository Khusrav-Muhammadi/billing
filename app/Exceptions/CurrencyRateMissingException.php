<?php

namespace App\Exceptions;

use RuntimeException;

/** Нет курса валюты: сумму к оплате посчитать нельзя, ссылку на оплату не создаём. */
class CurrencyRateMissingException extends RuntimeException
{
    public static function pair(string $from, string $to): self
    {
        return new self(sprintf('Нет курса %s → %s. Добавьте курс в разделе «Курсы валют» и повторите.', $from, $to));
    }
}
