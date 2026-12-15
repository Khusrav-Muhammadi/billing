<?php

namespace App\Services\Cs;

use App\Http\Resources\Cs\ClientResource;
use App\Models\Client;
use App\Models\Invoice;

/** Тело вебхука собирается в job, уже после коммита и вне платёжных транзакций. */
class CsWebhookPayloadBuilder
{
    public function __construct(private readonly CsSubscriptionService $subscriptions)
    {
    }

    /**
     * @param  array<string, mixed>  $extra  мелкие скаляры из слушателя (invoice_id, deleted, sub_domain)
     * @return array|null  null: слать нечего (клиент или счёт пропали)
     */
    public function build(string $event, ?int $clientId, array $extra = []): ?array
    {
        switch ($event) {
            case CsWebhookDispatcher::SUBSCRIPTION_UPDATED:
                $client = $clientId ? Client::query()->find($clientId) : null;

                return $client ? $this->subscriptions->webhookPayload($client) : null;

            case CsWebhookDispatcher::INVOICE_PAID:
                $invoice = Invoice::query()->find((int) ($extra['invoice_id'] ?? 0));
                if (!$invoice || !$clientId) {
                    return null;
                }

                return [
                    'invoice_id' => (int) $invoice->id,
                    'client_id' => $clientId,
                    'amount' => number_format((float) $invoice->total_amount, 2, '.', ''),
                    'paid_at' => ($invoice->updated_at ?? now())->toIso8601String(),
                ];

            case CsWebhookDispatcher::SERVICE_CONNECTION_PAID:
                $connection = app(CsServiceConnectionService::class)->present((int) ($extra['connection_id'] ?? 0));

                return $connection ? ['client_id' => $clientId] + $connection : null;

            case CsWebhookDispatcher::CLIENT_CREATED:
            case CsWebhookDispatcher::CLIENT_UPDATED:
            case CsWebhookDispatcher::CLIENT_DEACTIVATED:
                if (!empty($extra['deleted'])) {
                    return ['id' => $clientId, 'sub_domain' => $extra['sub_domain'] ?? null, 'is_active' => false, 'deleted' => true];
                }
                $client = $clientId ? Client::query()->with(['partner:id,name', 'manager:id,name,email'])->find($clientId) : null;

                return $client ? (new ClientResource($client))->resolve() : null;
        }

        return null;
    }
}
