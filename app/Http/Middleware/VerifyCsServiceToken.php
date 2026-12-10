<?php

namespace App\Http\Middleware;

use App\Services\IntegrationActionLogService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Служебный API для Customer Success: Authorization: Bearer <CS_BILLING_TOKEN> и X-CS-Actor.
 * Пустой токен в env: API выключен (401). Алиас: cs.token.
 * Каждый разрешённый вызов пишется в integration_action_logs с actor.
 */
class VerifyCsServiceToken
{
    public const ACTOR_HEADER = 'X-CS-Actor';

    public function handle(Request $request, Closure $next): Response
    {
        $allowedIps = (array) config('cs.allowed_ips', []);
        if ($allowedIps !== [] && !in_array((string) $request->ip(), $allowedIps, true)) {
            return $this->error('unauthorized', 'Доступ запрещён.', 401);
        }

        $expected = trim((string) config('cs.token', ''));
        if ($expected === '') {
            return $this->error('unauthorized', 'Доступ запрещён.', 401);
        }

        $provided = trim((string) $request->bearerToken());
        if ($provided === '' || !hash_equals($expected, $provided)) {
            return $this->error('unauthorized', 'Доступ запрещён.', 401);
        }

        $actor = trim((string) $request->header(self::ACTOR_HEADER, ''));
        if ($actor === '' || mb_strlen($actor) > 191) {
            return $this->error('actor_required', 'Нужен заголовок X-CS-Actor (email сотрудника или system).', 400);
        }
        $request->attributes->set('cs_actor', $actor);

        $response = $next($request);

        app(IntegrationActionLogService::class)->logCsApiCall(
            $actor,
            $request->method(),
            '/' . ltrim($request->path(), '/'),
            array_keys($request->query()),
            $response->getStatusCode(),
        );

        return $response;
    }

    private function error(string $code, string $message, int $status): Response
    {
        return response()->json(['error' => $code, 'message' => $message], $status);
    }
}
