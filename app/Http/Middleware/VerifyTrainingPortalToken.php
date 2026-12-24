<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Server-to-server роуты онбординга (X-Training-Token). Алиас: training.token. */
class VerifyTrainingPortalToken
{
    public const HEADER = 'X-Training-Token';

    public function handle(Request $request, Closure $next): Response
    {
        $expected = trim((string) config('training_portal.token', ''));
        if ($expected === '') {
            return response()->json(['message' => 'TRAINING_PORTAL_TOKEN не настроен.'], 503);
        }

        if (!hash_equals($expected, trim((string) $request->header(self::HEADER, '')))) {
            return response()->json(['message' => 'Неверный или отсутствующий токен.'], 401);
        }

        return $next($request);
    }
}
