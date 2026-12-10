<?php

namespace App\Services\Cs;

use App\Models\Client;
use App\Models\ClientBalance;
use App\Models\ConnectedClientServices;
use App\Models\Organization;
use App\Models\OrganizationPack;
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

        return [
            'client_id' => (int) $client->id,
            'status' => $this->status($client, $ctx, $paidUntil, $asOf),
            'tariff' => $main ? ['id' => (int) $main->tariff->id, 'name' => (string) $main->tariff->name] : null,
            'pack' => $pack?->pack ? ['id' => (int) $pack->pack->id, 'name' => (string) $pack->pack->name] : null,
            'licenses' => $this->licenses($services),
            'paid_from' => $ctx['period_started_at'] ?? null,
            'paid_until' => $paidUntil,
            'amount' => $services->isEmpty() ? null : $this->decimal($services->sum(fn (ConnectedClientServices $s) => (float) $s->service_total_amount)),
            'currency' => $this->currency($client, $services),
            'payment_method' => $lastIncome?->source?->value,
            'last_payment_at' => $lastIncome?->date?->toIso8601String(),
            // В billing нет автосписания с карты: баланс организации списывается ежедневно (закрытие дня).
            'autorenew' => null,
            'modules' => $modules->map(fn (ConnectedClientServices $s) => [
                'id' => (int) $s->tariff->id,
                'name' => (string) $s->tariff->name,
                'quantity' => (int) ($s->quantity ?: 1),
            ])->values()->all(),
        ];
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
            ->with('tariff:id,name,user_count,is_tariff,is_extra_user')
            ->where('client_id', $organization->id)
            ->whereDate('date', '<=', $date)
            ->where(fn ($q) => $q->whereNull('deactivated_at')->orWhereDate('deactivated_at', '>=', $date))
            ->orderBy('id')
            ->get();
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
