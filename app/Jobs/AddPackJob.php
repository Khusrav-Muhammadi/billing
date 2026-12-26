<?php

namespace App\Jobs;

use App\Jobs\Concerns\DeliversToCrm;
use App\Models\Organization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Один пакет → CRM add-pack. Задача на каждый тип своя: сбой одного пакета не мешает остальным и не
 * отправляет их второй раз (add-pack прибавляет).
 */
class AddPackJob implements ShouldQueue
{
    use DeliversToCrm, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public Organization $organization,
        public string $sub_domain,
        public int $commercialOfferId,
        public string $type,
        public int $amount = 1,
    ) {
    }

    public function handle(): void
    {
        $payload = [
            'type' => $this->type,
            'b_organization_id' => $this->organization->id,
            'amount' => $this->amount,
        ];

        $payload += match ($this->type) {
            'add_user' => ['user_count' => $this->amount],
            'add_sales_funnel' => ['sales_funnel_count' => $this->amount],
            'add_channel', 'add_insta_channel', 'add_mini_app_b2b', 'add_mini_app_b2c' => ['channels_count' => $this->amount, 'channel' => $this->amount],
            default => [],
        };

        $this->sendToCrm(
            $this->sub_domain, '/api/organization/add-pack', $payload, 'add_pack',
            (int) $this->organization->id, (int) $this->organization->client_id, $this->commercialOfferId ?: null
        );
    }
}
