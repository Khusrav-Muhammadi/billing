<?php

namespace App\Jobs;

use App\Models\Organization;
use App\Services\IntegrationActionLogService;
use App\Support\CrmHttp;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;

/**
 * Отправляет в CRM номер организации в биллинге (organizations.order_number).
 *
 * Запускается, когда организация уже существует в CRM: после успешного
 * создания (CreateOrganizationJob, DemoProvisioner, addOrganization)
 * и при смене order_number. Номер читается из БД в момент отправки,
 * поэтому повтор всегда шлёт актуальное значение.
 */
class SendBillingNumberJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public function backoff(): array
    {
        return [30, 60, 120, 300];
    }

    public function __construct(public readonly int $organizationId)
    {
    }

    public function handle(): void
    {
        $organization = Organization::query()->find($this->organizationId);
        if (! $organization) {
            throw new RuntimeException("SendBillingNumberJob: organization #{$this->organizationId} not found.");
        }

        $billingNumber = trim((string) $organization->order_number);
        if ($billingNumber === '') {
            return;
        }

        $client = $organization->client;
        if (! $client || ! $client->sub_domain) {
            throw new RuntimeException("SendBillingNumberJob: client/sub_domain missing for organization #{$this->organizationId}.");
        }

        $domain = config('services.sham.domain');
        if (! is_string($domain) || trim($domain) === '') {
            throw new RuntimeException('SendBillingNumberJob: services.sham.domain is not configured.');
        }

        $url = CrmHttp::tenantUrl((string) $client->sub_domain, $domain, '/api/organization/billing-number');

        $payload = [
            'b_organization_id' => $this->organizationId,
            'billing_number' => $billingNumber,
        ];

        try {
            $response = CrmHttp::client()->timeout(20)->post($url, $payload);
        } catch (\Throwable $e) {
            $this->log((int) $client->id, $url, $payload, error: $e->getMessage());

            throw new RuntimeException(
                "SendBillingNumberJob: CRM request failed for org #{$this->organizationId}: {$e->getMessage()}",
                0,
                $e
            );
        }

        $this->log((int) $client->id, $url, $payload, response: $response);

        // 404 тоже повторяем: организация в CRM могла ещё не успеть создаться.
        if (! $response->successful()) {
            throw new RuntimeException(
                "SendBillingNumberJob: CRM HTTP {$response->status()} for org #{$this->organizationId}: {$response->body()}"
            );
        }
    }

    private function log(int $clientId, string $url, array $payload, $response = null, ?string $error = null): void
    {
        app(IntegrationActionLogService::class)->logApiResponse(
            organizationId: $this->organizationId,
            clientId: $clientId,
            action: 'billing_number',
            method: 'POST',
            url: $url,
            payload: $payload,
            response: $response,
            error: $error
        );
    }
}
