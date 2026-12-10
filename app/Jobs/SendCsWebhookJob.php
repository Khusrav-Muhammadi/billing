<?php

namespace App\Jobs;

use App\Services\Cs\CsWebhookDispatcher;
use App\Services\Cs\CsWebhookPayloadBuilder;
use App\Services\IntegrationActionLogService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Отправка одного вебхука в CS. Очередь cs-webhooks (отдельно от default, чтобы недоступный CS не держал
 * платёжные задачи). В job лежит только тип события и client_id: payload собирается здесь, при отправке.
 * event_id фиксируется при постановке, подпись считается на каждой попытке заново (окно приёма 5 минут).
 * Не 2xx или сбой сети: повтор через 1, 5, 30 минут, 2 и 6 часов.
 */
class SendCsWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 6;

    /** @param array<string, scalar|null> $extra */
    public function __construct(
        public string $eventId,
        public string $event,
        public ?int $clientId = null,
        public array $extra = [],
    ) {
        $this->onQueue(CsWebhookDispatcher::QUEUE);
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return (array) config('cs.webhook.backoff', [60, 300, 1800, 7200, 21600]);
    }

    public function handle(IntegrationActionLogService $log, CsWebhookPayloadBuilder $builder): void
    {
        // Окно дедупликации закрыто: следующее изменение того же клиента снова поставит событие.
        try {
            Cache::forget(CsWebhookDispatcher::dedupKey($this->event, $this->clientId, $this->extra));
        } catch (\Throwable) {
        }

        $url = trim((string) config('cs.webhook.url', ''));
        $secret = trim((string) config('cs.webhook.secret', ''));
        if ($url === '' || $secret === '') {
            return; // отключили после постановки в очередь
        }

        $data = $builder->build($this->event, $this->clientId, $this->extra);
        if ($data === null) {
            return;
        }

        $body = json_encode([
            'event_id' => $this->eventId,
            'event' => $this->event,
            'occurred_at' => now()->toIso8601String(),
            'data' => $data,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $meta = ['event_id' => $this->eventId, 'event' => $this->event, 'attempt' => $this->attempts()];

        try {
            /** @var Response $response */
            $response = Http::withHeaders([
                'X-Signature' => CsWebhookDispatcher::signature($body, time(), $secret),
                'X-Event-Id' => $this->eventId,
                'Accept' => 'application/json',
            ])
                ->connectTimeout(2)
                ->timeout((int) config('cs.webhook.timeout', 5))
                ->withBody($body, 'application/json')
                ->post($url);
        } catch (\Throwable $e) {
            $log->logApiResponse(null, $this->clientId, 'cs_webhook:' . $this->event, 'POST', $url, $meta, null, $e->getMessage());
            throw $e;
        }

        $error = $response->successful() ? null : 'CS ответил ' . $response->status();
        $log->logApiResponse(null, $this->clientId, 'cs_webhook:' . $this->event, 'POST', $url, $meta, $response, $error);

        if ($error !== null) {
            throw new \RuntimeException($error);
        }
    }
}
