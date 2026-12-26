<?php

namespace App\Services\Crm;

use App\Models\ConnectedClientServices;
use App\Models\Organization;
use App\Models\Tariff;
use Illuminate\Support\Collection;

/**
 * Итоговые лимиты организации для CRM: включено в тариф + куплено сверх него.
 *
 * CRM add-pack только прибавляет, поэтому приростами лимит собирался неверно: включённая в тариф воронка
 * не учитывалась нигде, а продление возвращало пользователей и каналы к базе тарифа.
 */
class CrmLimits
{
    /** Каналов меньше этого не шлём: столько CRM всегда получала на любом тарифе. */
    private const MIN_CHANNELS = 3;

    private const CHANNEL_TYPES = ['add_channel', 'add_insta_channel', 'add_mini_app_b2b', 'add_mini_app_b2c'];

    /** Типы, которые уходят в CRM итоговым числом вместе с тарифом. */
    public const COUNTED_TYPES = ['add_user', 'add_sales_funnel', ...self::CHANNEL_TYPES];

    /** @return array{user_count: int, channels_count: int, sales_funnel_count: int} */
    public static function forOrganization(Organization $organization, Tariff $tariff): array
    {
        return self::total($tariff, self::services($organization)->where('status', true)->get());
    }

    /**
     * Сколько воронок прибавить, если CRM ещё не принимает их итогом: новое число минус то, что было
     * до этого КП. У новой организации в CRM стоит 0, поэтому уходит всё, включая воронку тарифа.
     */
    public static function salesFunnelIncrease(Organization $organization, Tariff $tariff, int $offerId): int
    {
        $previous = self::services($organization)->where('commercial_offer_id', '!=', $offerId)->where('status', false)->get();
        $last = $previous->max('deactivated_at');
        $previous = $previous->filter(fn (ConnectedClientServices $row): bool => $row->deactivated_at == $last);
        $oldTariff = $previous->map->tariff->first(fn (?Tariff $t): bool => (bool) $t?->is_tariff);

        $before = $previous->isEmpty() ? 0 : self::total($oldTariff, $previous)['sales_funnel_count'];

        return max(0, self::forOrganization($organization, $tariff)['sales_funnel_count'] - $before);
    }

    private static function services(Organization $organization)
    {
        return ConnectedClientServices::query()->with('tariff')->where('client_id', $organization->id);
    }

    /** @return array{user_count: int, channels_count: int, sales_funnel_count: int} */
    private static function total(?Tariff $tariff, Collection $rows): array
    {
        $bought = fn (array $types): int => (int) $rows
            ->filter(fn (ConnectedClientServices $row): bool => in_array($row->tariff?->type, $types, true))
            ->sum(fn (ConnectedClientServices $row): int => max(1, (int) $row->quantity));

        $included = $tariff?->includedServices ?? collect();
        $quantity = fn (Tariff $service): int => max(1, (int) $service->pivot->quantity);

        return [
            'user_count' => (int) $tariff?->user_count + $bought(['add_user']),
            // Лимит каналов в CRM действует на каждый вид канала отдельно, поэтому берём наибольший, а не сумму.
            'channels_count' => max(self::MIN_CHANNELS, (int) $included->whereIn('type', ['add_channel', 'add_insta_channel'])->map($quantity)->max())
                + $bought(self::CHANNEL_TYPES),
            'sales_funnel_count' => (int) $included->where('type', 'add_sales_funnel')->sum($quantity) + $bought(['add_sales_funnel']),
        ];
    }
}
