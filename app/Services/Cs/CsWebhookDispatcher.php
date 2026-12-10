<?php

namespace App\Services\Cs;

use App\Jobs\SendCsWebhookJob;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Единая точка отправки вебхуков billing -> CS. Вызывается из слушателей моделей (CsWebhookListeners).
 * CS_WEBHOOK_URL или CS_WEBHOOK_SECRET пусты: ничего не делает. Любая ошибка здесь не должна ломать оплату.
 */
class CsWebhookDispatcher
{
    public const INVOICE_PAID = 'invoice.paid';
    public const SUBSCRIPTION_UPDATED = 'subscription.updated';
    public const CLIENT_CREATED = 'client.created';
    public const CLIENT_UPDATED = 'client.updated';
    public const CLIENT_DEACTIVATED = 'client.deactivated';

    /** @var array<string, true> уже отправленные в этом процессе события (тип + тело), чтобы не слать дубли подряд */
    private static array $sent = [];

    public static function enabled(): bool
    {
        return trim((string) config('cs.webhook.url', '')) !== '' && trim((string) config('cs.webhook.secret', '')) !== '';
    }

    /** X-Signature: t=<unix>,v1=<hmac_sha256("<t>.<body>", secret)> */
    public static function signature(string $body, int $timestamp, string $secret): string
    {
        return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    public function dispatch(string $event, array $data, ?int $clientId = null): void
    {
        if (!self::enabled()) {
            return;
        }

        try {
            $key = $event . '|' . md5(json_encode($data));
            if (isset(self::$sent[$key])) {
                return;
            }
            if (count(self::$sent) > 1000) {
                self::$sent = [];
            }
            self::$sent[$key] = true;

            $eventId = (string) Str::uuid();
            $body = json_encode([
                'event_id' => $eventId,
                'event' => $event,
                'occurred_at' => now()->toIso8601String(),
                'data' => $data,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            SendCsWebhookJob::dispatch($eventId, $event, $body, $clientId);
        } catch (\Throwable $e) {
            Log::error('CsWebhookDispatcher: не удалось поставить вебхук в очередь', ['event' => $event, 'error' => $e->getMessage()]);
        }
    }
}
