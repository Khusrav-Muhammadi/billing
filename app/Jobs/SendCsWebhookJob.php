<?php

namespace App\Jobs;

use App\Services\Cs\CsWebhookDispatcher;
use App\Services\IntegrationActionLogService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;

/**
 * Отправка одного вебхука в CS. Тело и event_id фиксируются при постановке, подпись считается на каждой
 * попытке заново (окно приёма 5 минут). Не 2xx или сбой сети: повтор через 1, 5, 30 минут, 2 и 6 часов.
 */
class SendCsWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 6;

    public function __construct(
        public string $eventId,
        public string $event,
        public string $body,
        public ?int $clientId = null,
    ) {
        $this->afterCommit = true;
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return (array) config('cs.webhook.backoff', [60, 300, 1800, 7200, 21600]);
    }

    public function handle(IntegrationActionLogService $log): void
    {
        $url = trim((string) config('cs.webhook.url', ''));
        $secret = trim((string) config('cs.webhook.secret', ''));
        if ($url === '' || $secret === '') {
            return; // отключили после постановки в очередь
        }

        $meta = ['event_id' => $this->eventId, 'event' => $this->event, 'attempt' => $this->attempts()];

        try {
            /** @var Response $response */
            $response = Http::withHeaders([
                'X-Signature' => CsWebhookDispatcher::signature($this->body, time(), $secret),
                'X-Event-Id' => $this->eventId,
                'Accept' => 'application/json',
            ])
                ->timeout((int) config('cs.webhook.timeout', 10))
                ->withBody($this->body, 'application/json')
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
