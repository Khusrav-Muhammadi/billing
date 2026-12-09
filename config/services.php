<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'google' => [
        'client_id' => env('GOOGLE_DRIVE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_DRIVE_SECRET_ID'),
        'refresh_token' => env('GOOGLE_REFRESH_TOKEN'),
        'folder_id' => env('GOOGLE_FOLDER_ID'),
    ],

    'brevo' => [
        'api_key' => env('BREVO_API_KEY'),
        'mail_from' => env('BREVO_MAIL_FROM_ADDRESS', env('MAIL_FROM_ADDRESS')),
        'mail_from_name' => env('BREVO_MAIL_FROM_NAME', env('MAIL_FROM_NAME', 'shamCRM')),
    ],

    'sham' => [
        'domain' => 'shamcrm.com',
        // Общий секрет биллинг <-> CRM. Один и тот же BILLING_CRM_TOKEN в .env обоих проектов.
        // Биллинг шлёт его в CRM (App\Support\CrmHttp), CRM шлёт его сюда (middleware crm.token).
        'crm_token' => env('BILLING_CRM_TOKEN'),
    ],

    // emailvalidation.io для проверки почты партнёров (SiteApplicationController::verifyPartnerEmail).
    // Без ключа проверка пропускается с записью в лог. Дефолтов нет: ключи раньше были зашиты в код.
    'emailvalidation' => [
        'key' => env('EMAILVALIDATION_API_KEY'),
        'backup_key' => env('EMAILVALIDATION_API_KEY_BACKUP'),
    ],

    'click_advanced' => [
        'service_id' => env('CLICK_ADVANCED_SERVICE_ID'),
        'secret_key' => env('CLICK_ADVANCED_SECRET_KEY'),
        'merchant_id' => env('CLICK_ADVANCED_MERCHANT_ID', 41042),
        'merchant_user_id' => env('CLICK_ADVANCED_MERCHANT_USER_ID', 57129),
        'return_url' => env('CLICK_ADVANCED_RETURN_URL'),
        // Пароль Basic Auth, с которым CLICK вызывает /api/click/advanced-shop. Отдельный секрет:
        // пока он не задан, middleware click.token принимает BILLING_CRM_TOKEN (как раньше).
        'callback_password' => env('CLICK_ADVANCED_CALLBACK_PASSWORD'),
    ],

    'payme_merchant' => [
        'login' => env('PAYME_MERCHANT_LOGIN'),
        'key' => env('PAYME_MERCHANT_KEY'),
        'test_login' => env('PAYME_MERCHANT_TEST_LOGIN'),
        'test_key' => env('PAYME_MERCHANT_TEST_KEY'),
        'merchant_id' => env('PAYME_MERCHANT_ID'),
        'checkout_url' => env('PAYME_CHECKOUT_URL', 'https://checkout.paycom.uz/'),
    ],

];
