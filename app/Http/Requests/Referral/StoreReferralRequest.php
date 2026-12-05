<?php

namespace App\Http\Requests\Referral;

use Illuminate\Foundation\Http\FormRequest;

class StoreReferralRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Приглашающий: id клиента или его поддомен (CRM знает поддомен).
            'client_id' => ['nullable', 'integer', 'required_without:sub_domain'],
            'sub_domain' => ['nullable', 'string', 'max:63', 'required_without:client_id'],

            'friend_name' => ['required', 'string', 'max:255'],
            'friend_email' => ['required', 'email', 'max:255'],
            'friend_phone' => ['nullable', 'string', 'max:32'],
            'friend_company' => ['nullable', 'string', 'max:255'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'client_id.required_without' => 'Укажите client_id или sub_domain приглашающего.',
            'sub_domain.required_without' => 'Укажите client_id или sub_domain приглашающего.',
            'friend_name.required' => 'Укажите имя друга.',
            'friend_email.required' => 'Укажите почту друга.',
            'friend_email.email' => 'Некорректная почта друга.',
        ];
    }
}
