<?php

namespace App\Jobs;

use App\Jobs\Concerns\DeliversToCrm;
use App\Models\Organization;
use App\Models\Tariff;
use App\Services\Crm\CrmLimits;
use App\Support\CrmPackTypes;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Тариф и итоговые лимиты организации (включено + куплено) → CRM. Повтор безопасен: числа итоговые. */
class UpdateTariffJob implements ShouldQueue
{
    use DeliversToCrm, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected const ACTION = 'update_tariff';

    /** @param  int  $offerId  оплаченное КП; 0 — тариф сменили вручную */
    public function __construct(public Organization $organization, public int $tariff_id, public string $domain, public int $offerId = 0)
    {
    }

    public function handle(): void
    {
        $tariff = Tariff::query()
            ->whereKey($this->tariff_id)
            ->where('is_tariff', true)
            ->firstOrFail();

        $response = $this->send('/api/organization/update-tariff', [
            'b_organization_id' => $this->organization->id,
            'tariff_id' => $tariff->id,
            ...CrmLimits::forOrganization($this->organization, $tariff),
            // CRM держит права этих пакетов при смене тарифа.
            'packs' => CrmPackTypes::activeFor($this->organization),
        ], static::ACTION);

        // CRM, которая принимает воронки итогом, возвращает их в ответе. Старая поле не знает: ей прибавляем разницу.
        if ($this->offerId > 0 && $response->json('result.sales_funnel_count') === null) {
            $increase = CrmLimits::salesFunnelIncrease($this->organization, $tariff, $this->offerId);
            if ($increase > 0) {
                $this->send('/api/organization/add-pack', [
                    'type' => 'add_sales_funnel',
                    'b_organization_id' => $this->organization->id,
                    'amount' => $increase,
                    'sales_funnel_count' => $increase,
                ], 'add_pack');
            }
        }
    }

    private function send(string $path, array $payload, string $action): \Illuminate\Http\Client\Response
    {
        return $this->sendToCrm($this->domain, $path, $payload, $action, (int) $this->organization->id, (int) $this->organization->client_id, $this->offerId ?: null);
    }
}
