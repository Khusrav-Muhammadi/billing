<?php

namespace App\Http\Resources\Cs;

use App\Models\Currency;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Счёт (invoices). Токен скачивания и additional_data не отдаём: PDF идёт через /invoices/{id}/pdf. */
class InvoiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $status = $this->status instanceof \BackedEnum ? $this->status->value : (string) $this->status;
        $currency = $this->currency_id ? Currency::query()->whereKey($this->currency_id)->value('symbol_code') : null;

        return [
            'id' => (int) $this->id,
            'number' => $this->payment_provider_id,
            'client_id' => $this->organization?->client_id ? (int) $this->organization->client_id : null,
            'amount' => number_format((float) $this->total_amount, 2, '.', ''),
            'currency' => $currency,
            'months' => $this->months !== null ? (int) $this->months : null,
            'status' => $status,
            'paid' => $status === 'success',
            'created_at' => $this->created_at?->toIso8601String(),
            'pdf_url' => url('/api/cs/v1/invoices/' . $this->id . '/pdf'),
        ];
    }
}
