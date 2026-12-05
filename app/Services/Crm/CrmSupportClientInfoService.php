<?php

namespace App\Services\Crm;

use App\Models\Ai\AiSubscription;
use App\Models\Client;
use App\Models\ConnectedClientServices;
use App\Models\Organization;
use App\Services\Site\SiteConnectedServicesService;
use App\Services\Site\SiteOrganizationStatusService;

/**
 * Карточка клиента для чата техподдержки CRM: тариф, подключённые услуги, до какого числа оплачено.
 *
 * Собирается из тех же сервисов, что кабинет на сайте, но без проверок реквизитов плательщика:
 * сотруднику поддержки данные нужны, даже если у клиента не заполнен телефон или email.
 * Срок не хранится: valid_until = сегодня + баланс / дневная стоимость активных услуг (OrganizationValidityService).
 */
class CrmSupportClientInfoService
{
    public function __construct(
        private readonly SiteOrganizationStatusService $status,
        private readonly SiteConnectedServicesService $services,
    ) {
    }

    /** По id организации биллинга (CRM organizations.b_organization_id), иначе по поддомену клиента. */
    public function find(?int $organizationId, ?string $subDomain): ?Organization
    {
        if ($organizationId) {
            $organization = Organization::query()->find($organizationId);
            if ($organization) {
                return $organization;
            }
        }

        $subDomain = trim((string) $subDomain);
        if ($subDomain === '') {
            return null;
        }

        $client = Client::query()->where('sub_domain', $subDomain)->first();

        return $client?->organizations()->orderBy('id')->first();
    }

    public function build(Organization $organization): array
    {
        $organization->loadMissing(['client.country.currency', 'client.manager:id,name']);
        $client = $organization->client;
        $currency = strtoupper(trim((string) ($client?->country?->currency?->symbol_code ?? '')));

        $status = $this->status->buildFor($organization, $currency);
        $services = $this->services->buildFor($organization);

        return [
            'organization' => [
                'id' => (int) $organization->id,
                'name' => (string) $organization->name,
                'billing_number' => $organization->order_number ? (string) $organization->order_number : null,
            ],
            'client' => $client ? [
                'id' => (int) $client->id,
                'name' => (string) $client->name,
                'sub_domain' => $client->sub_domain,
                'phone' => $client->phone,
                'email' => $client->email,
                'is_active' => (bool) $client->is_active,
                'created_at' => $client->created_at?->toDateString(),
                'last_activity' => $client->last_activity?->toDateTimeString(),
                'manager' => $client->manager ? [
                    'id' => (int) $client->manager->id,
                    'name' => (string) $client->manager->name,
                ] : null,
            ] : null,
            'status' => $status['status'],
            'is_demo' => $status['is_demo'],
            'has_access' => $status['has_access'],
            'valid_until' => $status['valid_until'],
            'days_left' => $status['days_left'],
            'balance' => $status['balance'],
            'currency' => $status['currency'],
            'tariff' => $status['tariff'] ? $status['tariff'] + [
                'category' => $services['tariff']['category'] ?? null,
            ] : null,
            'extra_users' => $services['extra_users'],
            'services' => $services['services'],
            'connections' => $this->connections($organization),
            'ai' => $status['ai'] + ['subscription' => $this->aiSubscription($organization)],
            'partner' => $status['partner'],
        ];
    }

    /** Активные подключения с датой и суммой в месяц (в валюте предложения). */
    private function connections(Organization $organization): array
    {
        return ConnectedClientServices::query()
            ->where('client_id', $organization->id)
            ->where('status', true)
            ->whereNull('deactivated_at')
            ->with(['tariff:id,name,is_tariff,is_extra_user,is_one_time', 'offerCurrency:id,symbol_code'])
            ->orderBy('date')
            ->orderBy('id')
            ->get()
            ->map(fn (ConnectedClientServices $row) => [
                'id' => (int) $row->id,
                'tariff_id' => (int) $row->tariff_id,
                'name' => (string) ($row->tariff?->name ?? ''),
                'kind' => match (true) {
                    (bool) $row->tariff?->is_tariff && !(bool) $row->tariff?->is_extra_user => 'tariff',
                    (bool) $row->tariff?->is_extra_user => 'extra_users',
                    default => 'service',
                },
                'quantity' => $row->quantity === null ? 1 : max(1, (int) $row->quantity),
                'connected_at' => $row->date?->toDateString(),
                'is_one_time' => (bool) ($row->tariff?->is_one_time ?? false),
                'monthly_amount' => $row->service_total_amount !== null ? round((float) $row->service_total_amount, 2) : null,
                'currency' => $row->offerCurrency?->symbol_code ? strtoupper((string) $row->offerCurrency->symbol_code) : null,
            ])
            ->values()
            ->all();
    }

    private function aiSubscription(Organization $organization): ?array
    {
        $subscription = AiSubscription::query()
            ->with('plan:id,name')
            ->where('organization_id', (int) $organization->id)
            ->where('status', true)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', now()))
            ->orderByDesc('expires_at')
            ->first();

        if (!$subscription) {
            return null;
        }

        return [
            'plan' => $subscription->plan?->name,
            'started_at' => $subscription->started_at ? \Illuminate\Support\Carbon::parse($subscription->started_at)->toDateString() : null,
            'expires_at' => $subscription->expires_at ? \Illuminate\Support\Carbon::parse($subscription->expires_at)->toDateString() : null,
        ];
    }
}
