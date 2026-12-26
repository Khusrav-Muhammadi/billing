<?php

namespace App\Services\CommercialOffers;

use App\Jobs\AddPackJob;
use App\Jobs\ConnectionJob;
use App\Jobs\UpdateTariffJob;
use App\Models\Client;
use App\Models\CommercialOffer;
use App\Models\ConnectedClientServices;
use App\Models\Organization;
use App\Models\OrganizationConnectionStatus;
use App\Models\Tariff;
use App\Services\Crm\CrmLimits;
use App\Services\Storage\StorageQuotaSyncService;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class CommercialOfferProvisioningService
{
    public function provisionConnection(CommercialOffer $offer): void
    {
        $context = $this->resolveContext($offer);
        if (! $context) {
            throw new RuntimeException(
                "CommercialOfferProvisioningService: cannot provision connection for offer #{$offer->id} (organization/client/sub_domain missing)."
            );
        }

        $this->deliverTariff(ConnectionJob::class, $offer, $context['organization']);
        $this->deliverPermissionPacks($offer, $context['organization']);
        // Лимит хранилища шлём итогом (тариф + пакеты), не приростом.
        $this->syncStorageQuota($context['organization']);
    }

    public function provisionConnectionExtraServices(CommercialOffer $offer): void
    {
        $context = $this->resolveContext($offer);
        if (! $context) {
            throw new RuntimeException(
                "CommercialOfferProvisioningService: cannot provision extra services for offer #{$offer->id} (organization/client/sub_domain missing)."
            );
        }

        // Только новые паки этого доп.КП — не пересылать уже выданные. Пользователей, каналы и воронки здесь
        // прибавляем, а не шлём итогом: лимит, поднятый клиенту в CRM вручную, покупка снижать не должна.
        foreach ($this->offerPacks($offer) as $type => $amount) {
            $this->deliverPack($offer, $context['organization'], $type, $amount);
        }
        $this->syncStorageQuota($context['organization']);
    }

    public function provisionRenewal(CommercialOffer $offer): void
    {
        $context = $this->resolveContext($offer);
        if (! $context) {
            throw new RuntimeException(
                "CommercialOfferProvisioningService: cannot provision renewal for offer #{$offer->id} (organization/client/sub_domain missing)."
            );
        }

        $this->deliverTariff(UpdateTariffJob::class, $offer, $context['organization']);
        $this->deliverPermissionPacks($offer, $context['organization']);
        // Хранилище — абсолютное значение, поэтому дельту считать не нужно.
        $this->syncStorageQuota($context['organization']);
    }

    /**
     * Лимит хранилища не должен ронять подключение, если CRM недоступна:
     * ошибку пишем в лог, ночная команда app:sync-storage-quotas дошлёт.
     */
    private function syncStorageQuota(Organization $organization): void
    {
        try {
            app(StorageQuotaSyncService::class)->syncOrganization((int) $organization->id);
        } catch (\Throwable $e) {
            Log::error('Storage quota sync failed after provisioning', [
                'organization_id' => $organization->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return array{organization: Organization, client: Client}|null
     */
    private function resolveContext(CommercialOffer $offer): ?array
    {
        $offer->loadMissing([
            'organization:id,client_id',
            'organization.client:id,sub_domain',
            'items:id,commercial_offer_id,tariff_id,quantity',
            'items.tariff:id,is_tariff,is_extra_user',
        ]);

        $organization = $offer->organization;
        $client = $organization?->client;
        $subDomain = trim((string) ($client?->sub_domain ?? ''));

        if (! $organization || ! $client || $subDomain === '') {
            return null;
        }

        return [
            'organization' => $organization,
            'client' => $client,
        ];
    }

    /**
     * Тариф вместе с итоговыми лимитами: пользователи, каналы, воронки (включено + куплено).
     *
     * @param  class-string<UpdateTariffJob>  $job
     */
    private function deliverTariff(string $job, CommercialOffer $offer, Organization $organization): void
    {
        $tariffId = (int) ($offer->tariff_id ?? 0);
        if ($tariffId <= 0 || ! OrganizationConnectionStatus::query()->where('commercial_offer_id', $offer->id)->exists()) {
            return;
        }

        $job::deliver($organization, $tariffId, (string) $organization->client->sub_domain, (int) $offer->id);
    }

    /** Пакеты, которые открывают разделы CRM (склад, магазин, SMS, телефония). Повторная выдача ничего не прибавляет. */
    private function deliverPermissionPacks(CommercialOffer $offer, Organization $organization): void
    {
        $packs = $this->offerPacks($offer);
        // Mini App открывает раздел магазина, а его канал уже посчитан в общем лимите.
        if (isset($packs['add_mini_app_b2b']) || isset($packs['add_mini_app_b2c'])) {
            $packs['online-shop'] ??= 1;
        }

        foreach (array_diff_key($packs, array_flip(CrmLimits::COUNTED_TYPES)) as $type => $amount) {
            $this->deliverPack($offer, $organization, $type, $amount);
        }
    }

    private function deliverPack(CommercialOffer $offer, Organization $organization, string $type, int $amount): void
    {
        AddPackJob::deliver($organization, (string) $organization->client->sub_domain, (int) $offer->id, $type, $amount);
    }

    /**
     * Подключённые этим КП пакеты: тип CRM → количество. Без типа — услуги людей (обучение): в CRM их нет.
     * Хранилище шлёт SyncStorageQuotaJob итоговым значением.
     *
     * @return array<string, int>
     */
    private function offerPacks(CommercialOffer $offer): array
    {
        return ConnectedClientServices::query()
            ->with('tariff')
            ->where('client_id', $offer->organization_id)
            ->where('commercial_offer_id', $offer->id)
            ->where('status', true)
            ->get()
            ->filter(fn (ConnectedClientServices $row): bool => ! $row->tariff?->is_tariff
                && ! in_array(trim((string) $row->tariff?->type), ['', Tariff::TYPE_ADD_STORAGE], true))
            ->groupBy(fn (ConnectedClientServices $row): string => trim((string) $row->tariff->type))
            ->map(fn ($rows): int => (int) $rows->sum(fn (ConnectedClientServices $row): int => max(1, (int) $row->quantity)))
            ->all();
    }
}
