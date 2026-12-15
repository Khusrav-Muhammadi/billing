<?php

namespace App\Http\Resources\Cs;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Снимок client_health_snapshots. Из metrics отдаём только числа активности и недели. */
class HealthSnapshotResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $m = is_array($this->metrics) ? $this->metrics : [];

        return [
            'client_id' => (int) $this->client_id,
            'date' => $this->date?->toDateString(),
            'client_type' => $this->client_type,
            'color' => $this->color,
            'health_index' => (int) $this->health_index,
            'logins_score' => $this->logins_score,
            'coverage_score' => $this->coverage_score,
            'dialogs_score' => $this->dialogs_score,
            'deals_score' => $this->entities_score,
            'reasons' => $this->reasons ?? [],
            'reason_text' => $this->reason_text,
            'paid_until' => $this->paid_until?->toDateString(),
            'metrics' => [
                'users_total' => (int) ($m['users_total'] ?? 0),
                'active_users' => (int) data_get($m, 'activity.active_users', 0),
                'active_user_days' => (int) data_get($m, 'activity.active_user_days', 0),
                'weeks' => $m['weeks'] ?? [],
            ],
        ];
    }
}
