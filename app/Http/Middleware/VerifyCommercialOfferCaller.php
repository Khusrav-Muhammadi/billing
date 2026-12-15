<?php

namespace App\Http\Middleware;

use App\Support\CrmHttp;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Генерация PDF КП (generateOffer, getCommercialOfferPdf) — только для своих бэкендов.
 *
 * Раньше маршруты были открыты всему интернету: любой мог гонять Browsershot (тяжёлый Chrome)
 * и складывать файлы в storage. Теперь:
 * - сервисный токен X-Service-Token (BILLING_CRM_TOKEN: CRM и партнёрский портал);
 * - заголовок X-Offer-Actor — кто генерирует: crm:{тенант}:{id пользователя} или partner:{id};
 * - лимит 10 PDF в минуту на actor (а не на IP: все вызовы идут с IP серверов).
 *
 * Лимит считаем здесь, после проверки токена, а не throttle-мидлваром: иначе по известному
 * actor можно было бы без токена выбить чужой лимит.
 * Алиас: offer.caller.
 */
class VerifyCommercialOfferCaller
{
    public const ACTOR_HEADER = 'X-Offer-Actor';
    public const ACTOR_NAME_HEADER = 'X-Offer-Actor-Name';
    public const ACTOR_ATTRIBUTE = 'commercial_offer_actor';
    public const ACTOR_NAME_ATTRIBUTE = 'commercial_offer_actor_name';

    public const MAX_PER_MINUTE = 10;

    /** crm:acme-back:15, crm:acme-back:ai, partner:42 */
    private const ACTOR_PATTERN = '/^(crm|partner)(:[A-Za-z0-9._-]{1,100}){1,2}$/';

    public function handle(Request $request, Closure $next): Response
    {
        $expected = trim((string) config('services.sham.crm_token', ''));
        if ($expected === '') {
            return response()->json(['message' => 'BILLING_CRM_TOKEN не настроен.'], 503);
        }

        $provided = trim((string) $request->header(CrmHttp::HEADER, ''));
        if ($provided === '' || !hash_equals($expected, $provided)) {
            return response()->json(['message' => 'Неверный или отсутствующий сервисный токен.'], 401);
        }

        $actor = self::normalizeActor($request->header(self::ACTOR_HEADER));
        if ($actor === null) {
            return response()->json(['message' => 'Не указан или неверен заголовок ' . self::ACTOR_HEADER . '.'], 422);
        }

        $key = 'commercial-offer:' . sha1($actor);
        if (RateLimiter::tooManyAttempts($key, self::MAX_PER_MINUTE)) {
            $retryAfter = max(1, RateLimiter::availableIn($key));

            return response()->json(['message' => 'Слишком много КП подряд. Повторите через ' . $retryAfter . ' с.'], 429)
                ->header('Retry-After', (string) $retryAfter);
        }
        RateLimiter::hit($key, 60);

        $request->attributes->set(self::ACTOR_ATTRIBUTE, $actor);
        $request->attributes->set(self::ACTOR_NAME_ATTRIBUTE, self::normalizeActorName($request->header(self::ACTOR_NAME_HEADER)));

        return $next($request);
    }

    public static function normalizeActor(mixed $value): ?string
    {
        $actor = trim((string) $value);

        return preg_match(self::ACTOR_PATTERN, $actor) === 1 ? $actor : null;
    }

    /** Имя для журнала: без управляющих символов, не длиннее 120. */
    public static function normalizeActorName(mixed $value): string
    {
        $name = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $value);

        return mb_substr(trim($name), 0, 120);
    }
}
