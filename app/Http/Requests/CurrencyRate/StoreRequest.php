<?php

namespace App\Http\Requests\CurrencyRate;

use App\Models\Currency;
use App\Rules\PlausibleRate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $baseCurrencyId = (int) ($this->input('base_currency_id') ?: Currency::query()->where('symbol_code', 'USD')->value('id'));

        return [
            'base_currency_id' => [
                'nullable',
                'integer',
                Rule::exists('currencies', 'id')->where(function ($query) {
                    $query->whereRaw('UPPER(symbol_code) IN (?, ?)', ['USD', 'UZS']);
                }),
            ],
            'rate' => ['required', 'numeric', 'gt:0', new PlausibleRate($baseCurrencyId, (int) $this->route('currency')?->id)],
            'rate_date' => ['required', 'date'],
        ];
    }
}
