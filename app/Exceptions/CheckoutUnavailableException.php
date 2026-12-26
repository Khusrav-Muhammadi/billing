<?php

namespace App\Exceptions;

use RuntimeException;

/** Ссылку на оплату сейчас выдать нельзя (уже оплачено, платёж в обработке, неверная валюта). Текст показываем клиенту. */
class CheckoutUnavailableException extends RuntimeException
{
}
