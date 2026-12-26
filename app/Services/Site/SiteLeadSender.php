<?php

namespace App\Services\Site;

use App\Models\Client;
use App\Models\Organization;
use App\Models\User;
use App\Services\IntegrationActionLogService;
use App\Support\CrmHttp;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Лид с сайта -> CRM.
 *
 * Лид партнёра идёт в CRM партнёра. Если её нет или она не приняла лид, он уходит
 * в общий отдел продаж с пометкой, чей это клиент: заявка не должна пропасть.
 */
class SiteLeadSender
{
    private const WEBHOOK = '/api/messengerSettings/site/webhook';

    public function __construct(private IntegrationActionLogService $logs)
    {
    }

    public function send(array $payload, ?User $partner = null): void
    {
        $payload['partner'] = $partner ? 'Клиент партнёра: ' . $partner->name : '';

        $client = Client::query()
            ->where('email', $payload['email'])
            ->orWhere('phone', $payload['phone'])
            ->with('organizations:id,client_id')
            ->first();
        $organizationId = $client?->organizations?->first()?->id;

        $targets = array_unique([...$this->partnerCrms($partner), self::salesCrm($payload['region'] ?? null)]);

        foreach ($targets as $base) {
            $url = $base . self::WEBHOOK;
            $response = null;
            $error = null;

            try {
                $response = Http::acceptJson()->timeout(15)->post($url, $payload);
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }

            $this->logs->logApiResponse(
                organizationId: $organizationId ? (int) $organizationId : null,
                clientId: $client?->id ? (int) $client->id : null,
                action: 'send_to_sham',
                method: 'POST',
                url: $url,
                payload: $payload,
                response: $response,
                error: $error
            );

            if ($response?->successful()) {
                return;
            }

            Log::error('Ошибка при отправке в Sham API', [
                'url' => $url,
                'phone' => $payload['phone'],
                'status' => $response?->status(),
                'error' => $error ?? mb_substr((string) $response?->body(), 0, 500),
            ]);
        }

        throw new RuntimeException('Ошибка при отправке в Sham API');
    }

    public static function salesCrm(?string $region): string
    {
        return $region === 'Узбекистан'
            ? 'https://sham-new-back.shamcrm.com'
            : 'https://fingroupcrm-new-back.shamcrm.com';
    }

    /**
     * Адрес CRM из карточки партнёра. В sham_link у партнёров с портала лежит реферальная
     * ссылка на сайт, а у старых бывает http:// или слеш в конце: берём только хост CRM.
     */
    public static function crmFromLink(?string $link): ?string
    {
        $host = strtolower((string) parse_url(trim((string) $link), PHP_URL_HOST));
        $domain = preg_quote((string) config('services.sham.domain', 'shamcrm.com'), '/');

        return preg_match('/^[a-z0-9-]+-back\.' . $domain . '$/', $host) ? 'https://' . $host : null;
    }

    /** @return list<string> */
    private function partnerCrms(?User $partner): array
    {
        if (!$partner) {
            return [];
        }

        $crms = [self::crmFromLink($partner->sham_link)];

        // Рабочая CRM партнёра (NFR), как у тёплых лидов в PartnerLeadService.
        $demo = $partner->demo_client_id ? Client::query()->find($partner->demo_client_id) : null;
        if ($demo?->nfr && $demo->sub_domain
            && Organization::query()->where('client_id', $demo->id)->orderBy('id')->first()?->has_access) {
            $crms[] = CrmHttp::tenantUrl((string) $demo->sub_domain, (string) config('services.sham.domain', 'shamcrm.com'));
        }

        return array_values(array_filter($crms));
    }
}
