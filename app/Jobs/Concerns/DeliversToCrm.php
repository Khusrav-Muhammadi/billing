<?php

namespace App\Jobs\Concerns;

use App\Services\IntegrationActionLogService;
use App\Support\CrmHttp;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Отправка в CRM с повторами: ответ пишется в журнал, а при ошибке задача падает и очередь повторяет её
 * (через 1, 5, 15 минут, 1 и 3 часа). Раньше ошибка только записывалась, и клиент оставался без оплаченного.
 */
trait DeliversToCrm
{
    public int $tries = 6;

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 900, 3600, 10800];
    }

    /**
     * Отправить сразу, а если CRM не ответила, поставить повтор в очередь.
     * Оплата при этом проводится до конца: письмо, ИИ и бонусы от CRM не зависят.
     */
    public static function deliver(mixed ...$arguments): void
    {
        try {
            static::dispatchSync(...$arguments);
        } catch (\Throwable $e) {
            Log::error(class_basename(static::class) . ': CRM delivery failed, queued for retry', ['error' => $e->getMessage()]);
            static::dispatch(...$arguments)->delay(now()->addMinute())->afterCommit();
        }
    }

    private function sendToCrm(string $subDomain, string $path, array $payload, string $action, int $organizationId, int $clientId, ?int $offerId = null): Response
    {
        $url = CrmHttp::tenantUrl($subDomain, (string) config('services.sham.domain'), $path);
        $log = fn (array $result) => app(IntegrationActionLogService::class)->logApiResponse(...$result + [
            'organizationId' => $organizationId,
            'clientId' => $clientId,
            'action' => $action,
            'method' => 'POST',
            'url' => $url,
            'payload' => $payload,
            'commercialOfferId' => $offerId,
        ]);

        try {
            $response = CrmHttp::client()->post($url, $payload);
        } catch (\Throwable $e) {
            $log(['error' => $e->getMessage()]);

            throw new RuntimeException("CRM {$action} failed for org #{$organizationId}: {$e->getMessage()}", 0, $e);
        }

        $log(['response' => $response]);

        if (! $response->successful()) {
            throw new RuntimeException("CRM {$action} HTTP {$response->status()} for org #{$organizationId}");
        }

        return $response;
    }
}
