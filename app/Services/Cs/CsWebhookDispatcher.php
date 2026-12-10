<?php

namespace App\Services\Cs;

use App\Jobs\SendCsWebhookJob;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Единая точка отправки вебхуков billing -> CS. Вызывается из слушателей моделей (CsWebhookListeners),
 * в том числе из платёжных транзакций, поэтому здесь ничего не считается:
 *  - дедупликация по (событие, client_id, extra) в течение 30 секунд (Cache::add), ключ снимает сам job при старте;
 *  - постановка в очередь через DB::afterCommit с собственным try/catch: сбой очереди не доходит до Payme, Click и закрытия дня;
 *  - payload собирает job (CsWebhookPayloadBuilder).
 * CS_WEBHOOK_URL или CS_WEBHOOK_SECRET пусты: ничего не делает.
 */
class CsWebhookDispatcher
{
    public const INVOICE_PAID = 'invoice.paid';
    public const SUBSCRIPTION_UPDATED = 'subscription.updated';
    public const CLIENT_CREATED = 'client.created';
    public const CLIENT_UPDATED = 'client.updated';
    public const CLIENT_DEACTIVATED = 'client.deactivated';
    public const SERVICE_CONNECTION_PAID = 'service_connection.paid';

    public const QUEUE = 'cs-webhooks';
    public const DEDUP_SECONDS = 30;

    public static function enabled(): bool
    {
        return trim((string) config('cs.webhook.url', '')) !== '' && trim((string) config('cs.webhook.secret', '')) !== '';
    }

    /** X-Signature: t=<unix>,v1=<hmac_sha256("<t>.<body>", secret)> */
    public static function signature(string $body, int $timestamp, string $secret): string
    {
        return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    public static function dedupKey(string $event, ?int $clientId, array $extra): string
    {
        return 'cs-webhook:' . $event . ':' . (int) $clientId . ':' . md5(json_encode($extra));
    }

    /** @param array<string, scalar|null> $extra */
    public function dispatch(string $event, ?int $clientId, array $extra = []): void
    {
        if (!self::enabled()) {
            return;
        }

        try {
            $key = self::dedupKey($event, $clientId, $extra);
            try {
                if (!Cache::add($key, 1, self::DEDUP_SECONDS)) {
                    return;
                }
            } catch (\Throwable $e) {
                // кэш недоступен: лучше лишний вебхук, чем потерянный
            }

            $job = new SendCsWebhookJob((string) Str::uuid(), $event, $clientId, $extra);

            DB::afterCommit(function () use ($job, $event) {
                try {
                    app(BusDispatcher::class)->dispatch($job);
                } catch (\Throwable $e) {
                    Log::error('CsWebhookDispatcher: не удалось поставить вебхук в очередь', ['event' => $event, 'error' => $e->getMessage()]);
                }
            });
        } catch (\Throwable $e) {
            Log::error('CsWebhookDispatcher: ' . $e->getMessage(), ['event' => $event]);
        }
    }
}
