<?php

namespace App\Http\Requests\ClientDiscount;

use App\Models\ClientDiscount;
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
        return [
            'organization_id' => ['required', 'integer', 'exists:organizations,id'],
            'type' => ['required', Rule::in([ClientDiscount::TYPE_AMOUNT, ClientDiscount::TYPE_PERCENT])],
            'amount' => ['exclude_unless:type,amount', 'required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999'],
            'percent' => ['exclude_unless:type,percent', 'required', 'numeric', 'decimal:0,2', 'gt:0', 'max:100'],
            'is_reusable' => ['exclude_unless:type,percent', 'nullable', 'boolean'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'expires_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on', 'after_or_equal:today'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function attributes(): array
    {
        return [
            'organization_id' => 'клиент',
            'type' => 'вид скидки',
            'amount' => 'сумма',
            'percent' => 'процент',
            'starts_on' => 'дата',
            'expires_on' => 'срок действия',
            'comment' => 'комментарий',
        ];
    }

    public function messages(): array
    {
        return [
            'organization_id.required' => 'Выберите клиента из списка.',
            'organization_id.exists' => 'Клиент не найден. Выберите его из списка.',
            'type.*' => 'Выберите вид скидки.',
            'amount.*' => 'Введите сумму больше 0, не больше двух знаков после точки.',
            'percent.*' => 'Введите процент больше 0 и не больше 100.',
            'starts_on.*' => 'Укажите дату документа.',
            'expires_on.*' => 'Срок действия не может быть раньше даты документа и сегодняшнего дня.',
            'comment.max' => 'Комментарий не длиннее 1000 символов.',
        ];
    }
}
