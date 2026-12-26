<?php

namespace App\Jobs;

use App\Jobs\Concerns\DeliversToCrm;
use App\Models\Organization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Открыть или закрыть доступ в CRM: после оплаты и в конце демо. */
class TariffExtensionJob implements ShouldQueue
{
    use DeliversToCrm, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public Organization $organization, public ?bool $has_access = true)
    {
    }

    public function handle(): void
    {
        $organization = $this->organization;
        // Пока ждали повтора, клиента успели отключить: открывать доступ уже нельзя.
        if ($this->has_access && ! $organization->has_access) {
            return;
        }

        try {
            $this->sendToCrm((string) $organization->client?->sub_domain, '/api/organization/tariff-extension', [
                'has_access' => $this->has_access,
                'b_organization_id' => $organization->id,
            ], 'tariff_extension', (int) $organization->id, (int) $organization->client_id);
        } catch (\RuntimeException $e) {
            // Конец демо рассылается каждую ночь сотням организаций, у многих адреса CRM уже нет: повторы не нужны.
            if ($this->has_access) {
                throw $e;
            }
        }
    }
}
