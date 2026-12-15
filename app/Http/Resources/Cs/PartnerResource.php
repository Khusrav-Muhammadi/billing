<?php

namespace App\Http\Resources\Cs;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Партнёр (пользователь с ролью partner). Пароль, токены, адрес и платёжные настройки не отдаём. */
class PartnerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'name' => $this->name,
            'phone' => $this->phone,
            'email' => $this->email,
        ];
    }
}
