<?php

namespace App\Jobs;

use App\Jobs\Concerns\DeliversToCrm;
use App\Models\Client;
use App\Models\Organization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * Включить или отключить организации одного клиента: сначала признаки в биллинге, затем CRM.
 * Если CRM не ответила, очередь повторит отправку.
 */
class ActivationJob implements ShouldQueue
{
    use DeliversToCrm, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public array $organizationIds, public string $domain, public bool $activation,
                                public bool  $updateClient = false, public int $authId = 1, public string $reject_cause = '')
    {
    }

    public function handle(): void
    {
        if ($this->attempts() <= 1) {
            $this->saveState();
        }

        // Если решение успели поменять (оплатили или отключили), старую команду не повторяем.
        $organizations = Organization::query()
            ->whereIn('id', $this->organizationIds)
            ->where('has_access', $this->activation)
            ->get(['id', 'client_id']);
        if ($organizations->isEmpty()) {
            return;
        }

        $this->sendToCrm($this->domain, '/api/organization/activation', [
            'b_organizations' => $organizations->pluck('id')->all(),
            'has_access' => $this->activation,
        ], $this->activation ? 'activation' : 'deactivation', (int) $organizations->first()->id, (int) $organizations->first()->client_id);
    }

    private function saveState(): void
    {
        DB::transaction(function (): void {
            $organizations = Organization::query()->whereIn('id', $this->organizationIds)->get();
            foreach ($organizations as $organization) {
                $organization->update(['has_access' => $this->activation, 'reject_cause' => $this->reject_cause]);
            }

            foreach (Client::query()->whereIn('id', $organizations->pluck('client_id')->unique())->get() as $client) {
                // Клиент активен, пока доступ есть хотя бы у одной его организации.
                $client->is_active = $client->organizations()->where('has_access', true)->exists();
                $client->reject_cause = $client->is_active ? null : $this->reject_cause;
                $client->save();
            }
        });
    }
}
