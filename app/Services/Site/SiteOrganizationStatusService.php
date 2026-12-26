<?php

namespace App\Services\Site;

use App\Models\Ai\AiBalance;
use App\Models\Ai\AiSubscription;
use App\Models\ClientBalance;
use App\Models\Organization;
use App\Services\Currency\CurrencyConverter;
use App\Services\Discounts\ClientDiscountService;
use App\Services\Organizations\OrganizationValidityService;
use App\Services\Payment\CardPaymentCurrencyService;
use Illuminate\Support\Carbon;

class SiteOrganizationStatusService
{
    public function __construct(
        private readonly SiteOrganizationContextService $organizationContext,
        private readonly OrganizationValidityService $validity,
        private readonly CardPaymentCurrencyService $cardCurrency,
        private readonly SitePaymentLinkService $prices,
        private readonly ClientDiscountService $discounts,
    ) {
    }

    public function build(int $organizationId): array
    {
        $context = $this->organizationContext->resolve($organizationId);
        $discount = $this->discounts->availableFor((int) $context['organization']->id, (string) $context['currency']);

        return $this->buildFor($context['organization'], $context['currency']) + [
            // Карта спишет в другой валюте: {currency, rate, price_per_unit}. null — в валюте клиента.
            'card_payment' => $this->cardCurrency->describe($context['currency'], $context['payment_method_codes'][0] ?? ''),
            // Те же способы, что в каталоге: чтобы открыть окно оплаты, каталог загружать не нужно.
            'payment_methods' => $context['payment_methods'],
            'services' => $this->connectedPacks($context['organization'], $context['currency']),
            // Скидка на следующую оплату. Без скидки ключа нет.
        ] + ($discount !== null ? ['client_discount' => $discount] : []);
    }

    /**
     * То же без проверок resolve() (страна, телефон, email плательщика):
     * для чата поддержки CRM, где важно показать данные, даже если реквизиты не заполнены.
     */
    public function buildFor(Organization $organization, string $currency): array
    {
        $organization->load([
            'client.partner:id,name',
            'latestConnection',
            'connectedServices' => function ($query) {
                $query->where('status', true)->whereNull('deactivated_at');
            },
            'connectedServices.tariff:id,name,is_tariff,is_extra_user,is_one_time,is_external,user_count',
            'connectedServices.offerCurrency:id,symbol_code',
        ]);

        $client = $organization->client;
        $isDemo = (bool) ($client?->is_demo);
        $connectionStatus = (string) ($organization->latestConnection?->status ?? '');
        $tariff = $organization->appTariff;
        $extraUsers = $this->countExtraUsers($organization);
        $validUntil = $this->resolveValidUntil($organization, $isDemo, $client?->created_at);
        $daysLeft = $validUntil
            ? (int) max(0, now()->startOfDay()->diffInDays($validUntil->copy()->startOfDay(), false))
            : null;

        $status = $this->resolveStatus($isDemo, $client?->created_at, $connectionStatus, (bool) $organization->has_access);
        $crmBalance = $this->realBalance($organization, (int) ($client?->country?->currency_id ?? 0));

        return [
            'organization' => [
                'id' => (int) $organization->id,
                'name' => (string) $organization->name,
            ],
            'balance' => $crmBalance,
            'crm_balance' => $crmBalance,
            'currency' => $currency,
            'ai' => $this->aiPayload($organization, $currency),
            'tariff' => $tariff ? [
                'id' => (int) $tariff->id,
                'name' => (string) $tariff->name,
                'users' => (int) ($tariff->user_count ?? 0),
                'extra_users' => $extraUsers,
                'total_users' => (int) ($tariff->user_count ?? 0) + $extraUsers,
            ] : null,
            'valid_until' => $validUntil?->toDateString(),
            'days_left' => $daysLeft,
            'partner' => $this->partnerPayload($client?->partner),
            'status' => $status,
            'is_demo' => $isDemo,
            'has_access' => (bool) $organization->has_access,
        ];
    }

    private function resolveStatus(bool $isDemo, mixed $createdAt, string $connectionStatus, bool $hasAccess): string
    {
        if ($isDemo) {
            $demoUntil = Carbon::parse($createdAt)->addDays(14);
            return $demoUntil->isFuture() ? 'demo' : 'demo_expired';
        }

        if ($connectionStatus === 'connected') {
            return $hasAccess ? 'active' : 'connected';
        }

        if ($connectionStatus === 'disconnected') {
            return 'disconnected';
        }

        return 'inactive';
    }

    private function resolveValidUntil(Organization $organization, bool $isDemo, mixed $createdAt): ?Carbon
    {
        if ($isDemo && $createdAt) {
            return Carbon::parse($createdAt)->addDays(14)->startOfDay();
        }

        return $this->validity->calculateValidUntil($organization);
    }

    private function realBalance(Organization $organization, int $currencyId): float
    {
        $query = ClientBalance::query()->where('organization_id', (int) $organization->id);
        if ($currencyId > 0) {
            $query->where('currency_id', $currencyId);
        }

        $income = (float) (clone $query)->where('type', 'income')->sum('sum');
        $outcome = (float) (clone $query)->where('type', 'outcome')->sum('sum');

        return round($income - $outcome, 4);
    }

    private function countExtraUsers(Organization $organization): int
    {
        $count = 0;
        foreach ($organization->connectedServices as $service) {
            if (!$service->tariff || !(bool) $service->tariff->is_extra_user) {
                continue;
            }
            if ($service->status === false || $service->deactivated_at) {
                continue;
            }
            $count += max(1, (int) ($service->quantity ?? 1));
        }

        return $count;
    }

    /** Купленные пакеты сверх тарифа: войдут в продление. Без доп. пользователей, разовых и внешних услуг. */
    private function connectedPacks(Organization $organization, string $currency): array
    {
        $packs = [];
        foreach ($organization->connectedServices as $row) {
            $service = $row->tariff;
            if (!$service || $service->is_tariff || $service->is_extra_user || $service->is_one_time || $service->is_external) {
                continue;
            }
            $id = (int) $service->id;
            $quantity = max(1, (int) $row->quantity);
            // Цена продления за единицу в месяц, как в SitePaymentLinkService: из прайса, а если её там нет — текущая.
            $packs[$id] ??= ['id' => $id, 'name' => (string) $service->name, 'quantity' => 0, 'price' => $this->prices->priceOrZero($service, $currency)];
            $packs[$id]['quantity'] += $quantity;
            if ($packs[$id]['price'] <= 0 && CurrencyConverter::code($row->offerCurrency?->symbol_code) === $currency) {
                $packs[$id]['price'] = round((float) $row->service_total_amount / $quantity, 4);
            }
        }

        return array_values($packs);
    }

    private function aiPayload(Organization $organization, string $fallbackCurrency): array
    {
        $balance = AiBalance::query()
            ->with('currency:id,symbol_code')
            ->where('organization_id', (int) $organization->id)
            ->first();

        $hasActiveSubscription = AiSubscription::query()
            ->where('organization_id', (int) $organization->id)
            ->where('status', true)
            ->where(function ($query) {
                $query->whereNull('expires_at')->orWhere('expires_at', '>=', now());
            })
            ->exists();

        $isAgentEnabled = (bool) ($balance?->is_agent_enabled);

        return [
            'connected' => $isAgentEnabled || $hasActiveSubscription,
            'is_agent_enabled' => $isAgentEnabled,
            'limited_balance' => round((float) ($balance?->limited_balance ?? 0), 4),
            'ai_balance' => round((float) ($balance?->ai_balance ?? 0), 4),
            'currency' => strtoupper(trim((string) ($balance?->currency?->symbol_code ?: $fallbackCurrency))),
        ];
    }

    private function partnerPayload(mixed $partner): ?array
    {
        if (!$partner) {
            return null;
        }

        return [
            'id' => (int) $partner->id,
            'name' => (string) $partner->name,
        ];
    }
}
