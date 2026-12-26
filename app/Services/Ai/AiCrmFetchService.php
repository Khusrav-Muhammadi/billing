<?php

namespace App\Services\Ai;

use App\Models\Ai\AiBalance;
use App\Models\Ai\AiModel;
use App\Models\Ai\AiSubscription;
use App\Models\Ai\AiUsageRawLog;
use App\Services\IntegrationActionLogService;
use App\Support\CrmHttp;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class AiCrmFetchService
{
    /** @var array<string, array<string, float|int>|null> */
    private array $prices = [];

    public function __construct(
        private readonly IntegrationActionLogService $logService
    ) {
    }

    /**
     * Fetch token-usage logs from CRM for all active subscriptions.
     */
    public function fetchAll(): void
    {
        $subscriptions = AiSubscription::query()
            ->with(['organization.client'])
            ->active()
            ->where('started_at', '<=', now())
            ->where('expires_at', '>=', now())
            ->orderBy('id')
            ->get();

        foreach ($subscriptions as $subscription) {
            try {
                $this->fetchForSubscription($subscription);
            } catch (\Throwable $e) {
                Log::error('AiCrmFetchService: failed to fetch for subscription', [
                    'subscription_id' => $subscription->id,
                    'organization_id' => $subscription->organization_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function fetchForSubscription(AiSubscription $subscription): void
    {
        $organization = $subscription->organization;
        $client = $organization->client;

        if (! $client || ! $client->sub_domain) {
            return;
        }

        $domain = config('services.sham.domain');
        $url = CrmHttp::tenantUrl((string) $client->sub_domain, (string) $domain, '/api/ai/token-logs');

        $params = [
            'b_organization_id' => (int) $organization->id,
            'limit' => 1000,
        ];
        if ($subscription->last_crm_fetch_at) {
            $params['since'] = $subscription->last_crm_fetch_at->toIso8601String();
        }

        // Момент до первого запроса: логи, появившиеся во время загрузки, придут в следующий раз.
        // Повторно пришедшие не задвоятся: пара organization_id + crm_log_id уникальна.
        $fetchStartedAt = now();
        $currencyId = $this->balanceCurrencyId((int) $organization->id);
        $this->pricePendingLogs((int) $organization->id, $currencyId);

        do {
            try {
                $response = CrmHttp::client()->withHeaders([
                    'Accept' => 'application/json',
                ])->get($url, $params);
            } catch (\Throwable $e) {
                $this->logService->logApiResponse(
                    organizationId: (int) $organization->id,
                    clientId: (int) $client->id,
                    action: 'ai_token_logs_fetch',
                    method: 'GET',
                    url: $url,
                    payload: $params,
                    error: $e->getMessage()
                );
                return;
            }

            $this->logService->logApiResponse(
                organizationId: (int) $organization->id,
                clientId: (int) $client->id,
                action: 'ai_token_logs_fetch',
                method: 'GET',
                url: $url,
                payload: $params,
                response: $response,
                withResponseBody: ! $response->successful()
            );

            if (! $response->successful()) {
                Log::warning('AiCrmFetchService: non-200 response', [
                    'subscription_id' => $subscription->id,
                    'status' => $response->status(),
                ]);
                return;
            }

            $logs = $this->extractLogsPayload($response->json());
            if ($logs === []) {
                break;
            }

            // Сохраняем каждую страницу сразу: сколько бы логов ни накопилось, ни один не потеряется.
            $this->persistLogs((int) $organization->id, $currencyId, $logs);

            $afterId = (int) (end($logs)['id'] ?? 0);
            $params['after_id'] = $afterId;
        } while ($afterId > 0 && count($logs) >= $params['limit']);

        $subscription->update(['last_crm_fetch_at' => $fetchStartedAt]);
    }

    /**
     * CRM ApiResponse wraps payload as { result: ..., errors: null }.
     * Also accept { data: ... } for compatibility.
     */
    private function extractLogsPayload(mixed $json): array
    {
        if (! is_array($json)) {
            return [];
        }

        $logs = $json['result'] ?? $json['data'] ?? $json;

        // result may itself be { data: [...] }
        if (is_array($logs) && array_key_exists('data', $logs) && is_array($logs['data'])) {
            $logs = $logs['data'];
        }

        if (! is_array($logs)) {
            return [];
        }

        // Associative single object → wrap
        if ($logs !== [] && $this->isAssoc($logs) && isset($logs['id'])) {
            return [$logs];
        }

        // List of logs
        if ($logs !== [] && $this->isAssoc($logs) && ! isset($logs[0])) {
            return [];
        }

        return array_values($logs);
    }

    private function isAssoc(array $arr): bool
    {
        return array_keys($arr) !== range(0, count($arr) - 1);
    }

    private function balanceCurrencyId(int $organizationId): int
    {
        $currencyId = (int) AiBalance::query()->where('organization_id', $organizationId)->value('currency_id');
        if ($currencyId <= 0) {
            throw new RuntimeException(
                "AiCrmFetchService: org #{$organizationId} has no ai_balances.currency_id; cannot price tokens without balance currency."
            );
        }

        return $currencyId;
    }

    private function persistLogs(int $organizationId, int $currencyId, array $logs): void
    {
        $rows = [];
        foreach ($logs as $log) {
            $crmLogId = is_array($log) ? (int) ($log['id'] ?? 0) : 0;
            if (! $crmLogId) {
                continue;
            }

            $promptTokens = (int) ($log['prompt_tokens'] ?? 0);
            $row = [
                'organization_id' => $organizationId,
                'crm_log_id' => $crmLogId,
                'model_name' => (string) ($log['model_key'] ?? ''),
                'prompt_tokens' => $promptTokens,
                // prompt_tokens уже включает cache hits, больше него кэша быть не может.
                'prompt_cache_hit_tokens' => min($promptTokens, (int) ($log['prompt_cache_hit_tokens'] ?? 0)),
                'completion_tokens' => (int) ($log['completion_tokens'] ?? 0),
                'processed' => false,
                'created_at' => $log['created_at'] ?? now()->toDateTimeString(),
                'fetched_at' => now(),
            ];
            $rows[] = $row + $this->cost($row, $currencyId);
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            AiUsageRawLog::query()->insertOrIgnore($chunk);
        }
    }

    /** Логи без цены (модель ещё не заведена) оцениваем, как только цена появилась: их спишет обычный биллинг. */
    private function pricePendingLogs(int $organizationId, int $currencyId): void
    {
        AiUsageRawLog::query()
            ->where('organization_id', $organizationId)
            ->unprocessed()
            ->whereNull('cost_currency_id')
            ->chunkById(500, function ($logs) use ($currencyId): void {
                foreach ($logs as $log) {
                    $cost = $this->cost($log->only(['model_name', 'prompt_tokens', 'prompt_cache_hit_tokens', 'completion_tokens', 'created_at']), $currencyId);
                    if ($cost['cost_currency_id'] !== null) {
                        $log->update($cost);
                    }
                }
            });
    }

    /**
     * Стоимость лога и снимок цен. Нет цены — cost_currency_id пустой: лог сохранён, но не списывается.
     *
     * @return array<string, float|int|null>
     */
    private function cost(array $log, int $currencyId): array
    {
        $price = $this->price((string) $log['model_name'], (string) $log['created_at'], $currencyId);
        // miss по цене входа, hit — по цене cache.
        $cost = $price === null ? 0 : (
            ($log['prompt_tokens'] - $log['prompt_cache_hit_tokens']) * $price['price_per_1m_input']
            + $log['prompt_cache_hit_tokens'] * $price['price_per_1m_cache']
            + $log['completion_tokens'] * $price['price_per_1m_output']
        ) / 1_000_000;

        return [
            'calculated_cost' => round($cost, 6),
            'cost_currency_id' => $price['currency_id'] ?? null,
            'price_per_1m_input_snapshot' => $price['price_per_1m_input'] ?? null,
            'price_per_1m_cache_snapshot' => $price['price_per_1m_cache'] ?? null,
            'price_per_1m_output_snapshot' => $price['price_per_1m_output'] ?? null,
            'margin_percent_snapshot' => $price['margin_percent'] ?? null,
        ];
    }

    /** Цена модели на дату; одинаковые запросы за один прогон не повторяем. */
    private function price(string $modelName, string $at, int $currencyId): ?array
    {
        $key = implode('|', [$modelName, Carbon::parse($at)->toDateString(), $currencyId]);
        if (! array_key_exists($key, $this->prices)) {
            try {
                $this->prices[$key] = $this->resolveTokenPricing($modelName, $at, $currencyId);
            } catch (RuntimeException $e) {
                Log::error('AiCrmFetchService: usage saved without price, add it in AI models', ['error' => $e->getMessage()]);
                $this->prices[$key] = null;
            }
        }

        return $this->prices[$key];
    }

    /**
     * Цена токенов на дату лога из ai_model_prices строго в currency_id баланса.
     * Нет прайса в этой валюте — RuntimeException (никакого FX / USD-fallback / 0).
     *
     * @return array{
     *     price_per_1m_input: float,
     *     price_per_1m_cache: float,
     *     price_per_1m_output: float,
     *     margin_percent: float,
     *     currency_id: int
     * }
     */
    private function resolveTokenPricing(string $modelName, string $at, int $currencyId): array
    {
        $modelName = trim($modelName);
        if ($modelName === '') {
            throw new RuntimeException('AI usage log has empty model_key; cannot price tokens.');
        }

        if ($currencyId <= 0) {
            throw new RuntimeException('AI token pricing requires balance currency_id.');
        }

        $onDate = Carbon::parse($at)->toDateString();

        $aiModel = AiModel::query()
            ->where('name', $modelName)
            ->where('is_active', true)
            ->first();

        if (! $aiModel) {
            throw new RuntimeException(
                "AI model [{$modelName}] not found or inactive; cannot price tokens."
            );
        }

        $price = $aiModel->resolvePriceAt($onDate, $currencyId);
        if (! $price || (int) $price->currency_id !== $currencyId) {
            throw new RuntimeException(
                "AI model [{$modelName}] has no price in currency_id={$currencyId} for date {$onDate}; "
                . 'add price for this currency (no FX conversion).'
            );
        }

        if ($price->price_per_1m_cache === null) {
            throw new RuntimeException(
                "AI model [{$modelName}] price #{$price->id} has no price_per_1m_cache; "
                . 'add cache token price.'
            );
        }

        // Списание по продажной цене (cost / (1 - margin/100)), уже в price_per_1m_*.
        return [
            'price_per_1m_input' => (float) $price->price_per_1m_input,
            'price_per_1m_cache' => (float) $price->price_per_1m_cache,
            'price_per_1m_output' => (float) $price->price_per_1m_output,
            'margin_percent' => (float) $price->margin_percent,
            'currency_id' => (int) $price->currency_id,
        ];
    }
}
