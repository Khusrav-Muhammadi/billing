<?php

namespace App\Http\Requests\CurrencyRate;

use App\Rules\PlausibleRate;
use Illuminate\Foundation\Http\FormRequest;

class UpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rate = $this->route('currencyRate');

        return [
            'rate' => ['required', 'numeric', 'gt:0', new PlausibleRate((int) $rate->base_currency_id, (int) $rate->quote_currency_id, (int) $rate->id)],
            'rate_date' => ['required', 'date'],
        ];
    }
}
