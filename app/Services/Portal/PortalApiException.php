<?php

namespace App\Services\Portal;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Ошибка служебного API для портала: ответ {error, message} с нужным статусом.
 */
final class PortalApiException extends RuntimeException
{
    public function __construct(public readonly string $error, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['error' => $this->error, 'message' => $this->getMessage()], $this->status);
    }
}
