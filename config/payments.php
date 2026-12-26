<?php

/*
 * Ключи провайдеров оплаты — только в .env. Раньше лежали в этом файле, то есть в git:
 * после переноса их нужно сменить в кабинетах Alif и Octo и обновить .env.
 */
return [
    'alif' => [
        'token' => env('ALIF_TOKEN'),
        'token_test' => env('ALIF_TOKEN_TEST'),
        'url_test' => env('ALIF_URL_TEST', 'https://api-dev.alifpay.uz/v2/invoice'),
        'url' => env('ALIF_URL', 'https://api.alifpay.uz/v2/invoice'),
        'payment_page' => env('ALIF_PAYMENT_PAGE', 'https://checkout.alifpay.uz?invoice='),
        'payment_page_dev' => env('ALIF_PAYMENT_PAGE_DEV', 'https://checkout-dev.alifpay.uz?invoice='),
        // Проверка счёта после вебхука (POST /getInvoice, docs.alifpay.uz/checkout).
        'get_invoice_url' => env('ALIF_GET_INVOICE_URL', 'https://api.alifpay.uz/v2/getInvoice'),
        // Секретный ключ подписи вебхуков: заголовок Signature = base64(HMAC-SHA256(тело, ключ)).
        // Без ключа все вебхуки Alif получают 401.
        'webhook_secret' => env('ALIF_WEBHOOK_SECRET'),
    ],

    'octobank' => [
        'shop_id' => env('OCTO_SHOP_ID'),
        'shop_secret' => env('OCTO_SHOP_SECRET'),
        'url' => env('OCTO_URL', 'https://secure.octo.uz/prepare_payment'),
        // Статус платежа: тот же prepare_payment с octo_shop_id, octo_secret и shop_transaction_id.
        'status_url' => env('OCTO_STATUS_URL', env('OCTO_URL', 'https://secure.octo.uz/prepare_payment')),
        // unique_key от техподдержки Octo для подписи уведомлений: signature = sha1(unique_key . uuid . status).
        // Пусто — подпись не проверяется, статус всё равно перепроверяется запросом в Octo.
        'unique_key' => env('OCTO_UNIQUE_KEY'),
    ],

    // Официальный курс Нацбанка Таджикистана (XML), команда app:sync-nbt-rate.
    'nbt' => [
        'rates_url' => env('NBT_RATES_URL', 'https://nbt.tj/ru/kurs/export_xml.php'),
    ],
];
