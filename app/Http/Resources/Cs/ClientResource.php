<?php

namespace App\Http\Resources\Cs;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Клиент для CS. Явный список полей: баланс, ИНН, адрес и внутренние флаги не отдаём. */
class ClientResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $partner = $this->relationLoaded('partner') ? $this->partner : null;
        $manager = $this->relationLoaded('manager') ? $this->manager : null;

        return [
            'id' => (int) $this->id,
            'name' => $this->name,
            'sub_domain' => $this->sub_domain,
            'phone' => $this->phone,
            'email' => $this->email,
            'contact_person' => $this->contact_person,
            'partner' => $partner ? ['id' => (int) $partner->id, 'name' => $partner->name] : null,
            'manager' => $manager ? ['id' => (int) $manager->id, 'name' => $manager->name, 'email' => $manager->email] : null,
            'is_demo' => (bool) $this->is_demo,
            // NFR (not for resale): внутренний или партнёрский аккаунт — в CS не входит в клиентскую базу.
            'nfr' => (bool) $this->nfr,
            'is_active' => (bool) $this->is_active,
            // Подключение системы (organization_connection_statuses): connected | disconnected | null — нет ни одной записи,
            // в разделе «Клиенты» billing такого клиента нет. Заполняет CsController::clients (CsConnectionStatus).
            'organization_connection_status' => $this->resource->getAttributes()['organization_connection_status'] ?? null,
            // В billing нет справочника городов (clients.city_id ни на что не указывает).
            'city' => null,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
