<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ClientPaymentRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\Rule|array|string>
     */
    public function rules(): array
    {
        return [
            'organization_id' => ['nullable', 'integer', 'exists:organizations,id'],
            'partner_id' => ['nullable', 'integer', 'exists:users,id'],
            'commercial_offer_id' => ['nullable', 'integer', 'exists:commercial_offers,id'],
            // Backward-compatible alias used by partners API payloads.
            'offer_id' => ['nullable', 'integer', 'exists:commercial_offers,id'],
            'name' => ['required'],
            'phone' => [''],
            'email' => [''],
            'sum' => ['required'],
            'data' => ['array'],
            'data.*.name' => ['required', 'string'],
            'data.*.price' => ['required'],
            'payment_type' => ['required', Rule::in(['alif', 'octo', 'payme', 'click', 'invoice', 'cash'])],
            'return_url' => ['nullable', 'url'],
        ];
    }
}
