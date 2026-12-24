<?php

namespace App\Http\Resources\Cs;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Подписка из CsSubscriptionService (массив). Поля перечислены явно. */
class SubscriptionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $s = $this->resource;

        return [
            'client_id' => $s['client_id'],
            'status' => $s['status'],
            'tariff' => $s['tariff'],
            'pack' => $s['pack'],
            'licenses' => $s['licenses'],
            'paid_from' => $s['paid_from'],
            'paid_until' => $s['paid_until'],
            'amount' => $s['amount'],
            'currency' => $s['currency'],
            'payment_method' => $s['payment_method'],
            'last_payment_at' => $s['last_payment_at'],
            'autorenew' => $s['autorenew'],
            'disconnected_at' => $s['disconnected_at'] ?? null,
            'modules' => $s['modules'],
            'crm_id' => $s['crm_id'] ?? null,
            'implementation' => $s['implementation'] ?? null,
        ];
    }
}
