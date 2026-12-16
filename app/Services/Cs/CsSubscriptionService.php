<?php

namespace App\Services\Cs;

use App\Models\Client;
use App\Models\ClientBalance;
use App\Models\CommercialOffer;
use App\Models\ConnectedClientServices;
use App\Models\Organization;
use App\Models\OrganizationConnectionStatus;
use App\Models\OrganizationPack;
use App\Models\Tariff;
use App\Services\ClientHealth\ClientHealthContextService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Подписка клиента для Customer Success: тариф, лицензии, срок, подключённые услуги.
 * Срок и тип клиента считает тот же ClientHealthContextService, что и индекс здоровья.
 * Суммы берём из connected_client_services как есть, цен не придумываем.
 */
class CsSubscriptionService
{
    public function __construct(private readonly ClientHealthContextService $context)
    {
    }

    /**
     * @return array{
     *   client_id: int, status: string, tariff: ?array{id: int, name: string}, pack: ?array{id: int, name: string},
     *   licenses: int, paid_from: ?string, paid_until: ?string, amount: ?string, currency: ?string,
     *   crm_id: ?string, implementation: ?bool,
     *   payment_method: ?string, last_payment_at: ?string, autorenew: ?bool, modules: list<array{id: int, name: string, quantity: int}>
     * }
     */
    public function forClient(Client $client, ?Carbon $asOf = null): array
    {
        $asOf = ($asOf ?? now())->copy();
        ['ctx' => $ctx, 'organization' => $organization, 'services' => $services] = $this->resolveServices($client, $asOf);
        $main = $services->first(fn (ConnectedClientServices $s) => (bool) $s->tariff?->is_tariff);
        $modules = $services->filter(fn (ConnectedClientServices $s) => $s->tariff && !$s->tariff->is_tariff);

        $lastIncome = $organization
            ? ClientBalance::query()->where('organization_id', $organization->id)->where('type', 'income')->orderByDesc('date')->orderByDesc('id')->first()
            : null;

        $pack = $organization
            ? OrganizationPack::query()->with('pack:id,name')->where('organization_id', $organization->id)->orderByDesc('date')->orderByDesc('id')->first()
            : null;

        $paidUntil = $ctx['paid_until'] ?? null;
        // Нет активной строки тарифа (демо, тариф только в карточке клиента, отключённый клиент): последний тариф организации,
        // иначе тариф из карточки клиента. Лицензии тогда — пользователи этого тарифа.
        $tariff = $main?->tariff ?? $this->lastTariff($client, $organization);
        $licenses = $this->licenses($services);
        if ($licenses === 0 && $tariff) {
            $licenses = (int) $tariff->user_count;
        }

        return [
            'client_id' => (int) $client->id,
            'status' => $this->status($client, $ctx, $paidUntil, $asOf),
            'tariff' => $tariff ? ['id' => (int) $tariff->id, 'name' => (string) $tariff->name] : null,
            'pack' => $pack?->pack ? ['id' => (int) $pack->pack->id, 'name' => (string) $pack->pack->name] : null,
            'licenses' => $licenses,
            'paid_from' => $ctx['period_started_at'] ?? null,
            'paid_until' => $paidUntil,
            'amount' => $services->isEmpty() ? null : $this->decimal($services->sum(fn (ConnectedClientServices $s) => (float) $s->service_total_amount)),
            'currency' => $this->currency($client, $services),
            'payment_method' => $lastIncome?->source?->value,
            'last_payment_at' => $lastIncome?->date?->toIso8601String(),
            // В billing нет автосписания с карты: баланс организации списывается ежедневно (закрытие дня).
            'autorenew' => null,
            // Отключён в billing (последний статус организации disconnected), для оттока в CS.
            'disconnected_at' => $ctx ? null : $this->disconnectedAt($client),
            // ID клиента в shamCRM.
            'crm_id' => $organization?->order_number ?: null,
            'implementation' => $this->hasImplementation($organization),
            'modules' => $modules->map(fn (ConnectedClientServices $s) => [
                'id' => (int) $s->tariff->id,
                'name' => (string) $s->tariff->name,
                'quantity' => (int) ($s->quantity ?: 1),
            ])->values()->all(),
        ];
    }

    /**
     * Есть ли внедрение по оплаченным КП: включённая строка «Внедрение» с ценой или услуга «Внедрение…».
     * null — оплаченных КП нет, судить не по чему.
     */
    private function hasImplementation(?Organization $organization): ?bool
    {
        $snapshots = $organization
            ? CommercialOffer::query()->where('organization_id', $organization->id)->where('status', 'paid')->pluck('snapshot')
            : collect();
        if ($snapshots->isEmpty()) {
            return null;
        }

        return $snapshots->contains(function ($snapshot) {
            $i = (is_string($snapshot) ? json_decode($snapshot, true) : $snapshot)['implementation'] ?? null;
            if (!is_array($i)) {
                return false;
            }

            return (!empty($i['enabled']) && (float) ($i['price'] ?? 0) > 0)
                || collect($i['extra_services'] ?? [])->contains(fn ($s) => str_starts_with(mb_strtolower(trim((string) ($s['name'] ?? ''))), 'внедрение'));
        });
    }

    /**
     * Организация клиента и её активные услуги: единый источник и для подписки, и для счёта на продление.
     *
     * @return array{ctx: ?array, organization: ?Organization, services: Collection<int, ConnectedClientServices>}
     */
    public function resolveServices(Client $client, ?Carbon $asOf = null): array
    {
        $asOf = ($asOf ?? now())->copy();
        $ctx = $this->context->resolve($client, $asOf);

        $organization = $ctx
            ? Organization::query()->find($ctx['organization_id'])
            : $client->organizations()->orderBy('id')->first();

        return [
            'ctx' => $ctx,
            'organization' => $organization,
            'services' => $organization ? $this->activeServices($organization, $asOf) : collect(),
        ];
    }

    /**
     * Активные подключённые услуги клиента для карточки CS: тариф и доп. услуги, сумма в месяц и валюта.
     *
     * @return list<array<string, mixed>>
     */
    public function servicesFor(Client $client): array
    {
        ['services' => $services] = $this->resolveServices($client);

        return $services->map(fn (ConnectedClientServices $s) => [
            'id' => (int) $s->id,
            'service_id' => $s->tariff ? (int) $s->tariff->id : null,
            'name' => (string) ($s->tariff?->name ?? 'Услуга'),
            'is_tariff' => (bool) $s->tariff?->is_tariff,
            'quantity' => (int) ($s->quantity ?: 1),
            'amount' => $this->decimal((float) $s->service_total_amount),
            'currency' => $s->offerCurrency?->symbol_code ? strtoupper((string) $s->offerCurrency->symbol_code) : null,
            'since' => $s->date ? Carbon::parse($s->date)->toDateString() : null,
            'commercial_offer_id' => $s->commercial_offer_id ? (int) $s->commercial_offer_id : null,
        ])->values()->all();
    }

    /** Короткая версия для вебхука subscription.updated. */
    public function webhookPayload(Client $client): array
    {
        $s = $this->forClient($client);

        return [
            'client_id' => $s['client_id'],
            'paid_until' => $s['paid_until'],
            'licenses' => $s['licenses'],
            'tariff' => $s['tariff'],
        ];
    }

    /** @return Collection<int, ConnectedClientServices> */
    private function activeServices(Organization $organization, Carbon $asOf): Collection
    {
        $date = $asOf->toDateString();

        return ConnectedClientServices::query()
            ->with(['tariff:id,name,user_count,is_tariff,is_extra_user', 'offerCurrency:id,symbol_code'])
            ->where('client_id', $organization->id)
            ->whereDate('date', '<=', $date)
            ->where(fn ($q) => $q->whereNull('deactivated_at')->orWhereDate('deactivated_at', '>=', $date))
            ->orderBy('id')
            ->get();
    }

    private function lastTariff(Client $client, ?Organization $organization): ?Tariff
    {
        if ($organization) {
            $row = ConnectedClientServices::query()
                ->with('tariff:id,name,user_count,is_tariff,is_extra_user')
                ->where('client_id', $organization->id)
                ->whereHas('tariff', fn ($q) => $q->where('is_tariff', true)->where(fn ($w) => $w->whereNull('is_extra_user')->orWhere('is_extra_user', false)))
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->first();
            if ($row?->tariff) {
                return $row->tariff;
            }
        }

        return $client->tariff_id ? Tariff::query()->find($client->tariff_id, ['id', 'name', 'user_count', 'is_tariff']) : null;
    }

    /** Дата последнего отключения, если сейчас ни одна организация клиента не подключена. */
    private function disconnectedAt(Client $client): ?string
    {
        $ids = $client->organizations()->pluck('id');
        if ($ids->isEmpty()) {
            return null;
        }
        $last = OrganizationConnectionStatus::query()
            ->whereIn('organization_id', $ids)
            ->orderByDesc('status_date')
            ->orderByDesc('id')
            ->first(['status', 'status_date']);

        return $last && $last->status === 'disconnected' ? Carbon::parse($last->status_date)->toDateString() : null;
    }

    private function licenses(Collection $services): int
    {
        $count = 0;
        foreach ($services as $service) {
            $tariff = $service->tariff;
            if (!$tariff) {
                continue;
            }
            if ($tariff->is_tariff) {
                $count += (int) $tariff->user_count;
            } elseif ($tariff->is_extra_user) {
                $count += (int) ($service->quantity ?: 1) * (int) ($tariff->user_count ?: 1);
            }
        }

        return $count;
    }

    private function currency(Client $client, Collection $services): ?string
    {
        $first = $services->first();
        $currency = $first?->offerCurrency;
        if ($currency) {
            return (string) $currency->symbol_code;
        }

        return $client->country?->currency?->symbol_code;
    }

    private function status(Client $client, ?array $ctx, ?string $paidUntil, Carbon $asOf): string
    {
        if (!$ctx) {
            return 'inactive';
        }
        if ($paidUntil !== null && Carbon::parse($paidUntil)->lt($asOf->copy()->startOfDay())) {
            return 'expired';
        }

        return $ctx['client_type'] === 'demo' ? 'demo' : 'active';
    }

    private function decimal(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
