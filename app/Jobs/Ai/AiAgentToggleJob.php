<?php

namespace App\Jobs\Ai;

use App\Jobs\Concerns\DeliversToCrm;
use App\Models\Ai\AiBalance;
use App\Models\Organization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;

class AiAgentToggleJob implements ShouldQueue
{
    use DeliversToCrm, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public readonly int $organizationId,
        public readonly bool $enabled
    ) {
    }

    public function handle(): void
    {
        $organization = Organization::query()->find($this->organizationId);

        if (! $organization) {
            throw new RuntimeException(
                "AiAgentToggleJob: organization #{$this->organizationId} not found."
            );
        }

        $client = $organization->client;
        if (! $client || ! $client->sub_domain) {
            throw new RuntimeException(
                "AiAgentToggleJob: client/sub_domain missing for organization #{$this->organizationId}."
            );
        }

        // Пока ждали повтора, агента могли переключить обратно.
        if (AiBalance::query()->where('organization_id', $this->organizationId)->where('is_agent_enabled', ! $this->enabled)->exists()) {
            return;
        }

        $this->sendToCrm((string) $client->sub_domain, '/api/ai/agent-toggle', [
            'enabled' => $this->enabled,
            'b_organization_id' => $this->organizationId,
        ], 'ai_agent_toggle', $this->organizationId, (int) $client->id);
    }
}
