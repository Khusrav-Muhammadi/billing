<?php

/*
 * Интеграция с Customer Success (cs.shamcrm.com).
 * Служебный API /api/cs/v1 (CS -> billing) и вебхуки (billing -> CS).
 * Значения только из .env; пустой токен выключает API, пустой URL выключает вебхуки.
 */
return [
    // Bearer-токен, которым CS ходит в billing. Пусто: API выключен (401).
    'token' => env('CS_BILLING_TOKEN'),

    // Необязательный белый список IP через запятую. Пусто: ограничения по IP нет.
    'allowed_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('CS_ALLOWED_IPS', ''))))),

    // Запросов в минуту на IP к /api/cs/v1.
    'rate_limit' => (int) env('CS_API_RATE_LIMIT', 120),

    'webhook' => [
        // Пусто: вебхуки не отправляются, billing работает как раньше.
        'url' => env('CS_WEBHOOK_URL'),
        'secret' => env('CS_WEBHOOK_SECRET'),
        'timeout' => (int) env('CS_WEBHOOK_TIMEOUT', 10),
        // Паузы между повторами, секунды: 1, 5, 30 минут, 2 и 6 часов.
        'backoff' => [60, 300, 1800, 7200, 21600],
    ],
];
