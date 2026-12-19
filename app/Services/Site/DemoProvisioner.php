<?php

namespace App\Services\Site;

use App\Exceptions\DemoProvisioningException;
use App\Support\CrmHttp;
use App\Jobs\SendBillingNumberJob;
use App\Jobs\SendSiteAccessEmailJob;
use App\Jobs\SendToShamJob;
use App\Models\Client;
use App\Models\Country;
use App\Models\DemoRequest;
use App\Models\Organization;
use App\Models\Tariff;
use App\Models\User;
use App\Services\IntegrationActionLogService;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class DemoProvisioner
{
    public function __construct(
        private IntegrationActionLogService $logs,
        private DemoSubdomainGenerator $subdomains,
    ) {
    }

    public function provision(DemoRequest $request): void
    {
        if (!$request->isPending()) {
            return;
        }

        // Джоба может прийти повторно (CRM не ответила, таймаут). Шаг `crm`
        // ставится только после успешного createSubdomain, значит поддомен уже
        // есть и второй раз его создавать нельзя: CRM ответит 409 на наш же
        // тенант, и пользователь увидит «поддомен уже существует».
        // Читаем до resolveClient(): он перезапишет step на `account`.
        $subdomainCreated = $request->step === DemoRequest::STEP_CRM;

        try {
            $client = $this->resolveClient($request);
            $this->ensureSubdomain($request, $client, $subdomainCreated);

            $organization = $this->resolveOrganization($request, $client);
            $password = Str::random(12);
            $loginToken = $this->createOrganizationInCrm($request, $client, $organization, $password);

            // Сначала отдаём доступ: с этого момента сайт уже может открыть
            // кабинет, и ничто дальше не должно этому помешать.
            $base = rtrim($client->crmUrl(), '/');

            $request->markReady(
                $loginToken === null
                    ? $base . '/login'
                    : $base . '/demo-login?token=' . urlencode($loginToken),
                (int) config('demo.login_token_ttl_minutes', 15)
            );

            // Письмо и уведомление менеджеру — уже не критичный путь. Их сбой
            // не должен приводить к откату живого кабинета.
            try {
                $this->notify($client, $organization, $password, $request->purpose !== DemoRequest::PURPOSE_TRAINING);
            } catch (\Throwable $e) {
                Log::error('DemoProvisioner: notifications failed', [
                    'demo_request_id' => $request->id,
                    'error' => $e->getMessage(),
                ]);
            }
        } catch (DemoProvisioningException $e) {
            // Свежий поддомен может быть ещё не проксирован — такие сбои
            // лечит повтор джобы, а не сообщение об ошибке пользователю.
            if ($e->retryable) {
                throw $e;
            }

            $this->fail($request, $e->reason, $e->getMessage(), $e->rollback);
        } catch (\Throwable $e) {
            Log::error('DemoProvisioner: unexpected failure', [
                'demo_request_id' => $request->id,
                'email' => $request->email,
                'step' => $request->step,
                'error' => $e->getMessage(),
            ]);

            $this->fail(
                $request,
                'unexpected',
                'Не удалось подготовить демо. Попробуйте ещё раз или напишите в поддержку.',
                rollback: true
            );
        }
    }

    /** Финальный отказ: вызывается и из provision, и из failed() джобы. */
    public function fail(DemoRequest $request, string $code, string $message, bool $rollback): void
    {
        if ($rollback) {
            $this->rollback($request);
        }

        $request->markFailed($code, $message);
    }

    /* ---------------------------------------------------------------- */
    /* Шаг 1. Клиент в биллинге                                          */
    /* ---------------------------------------------------------------- */

    private function resolveClient(DemoRequest $request): Client
    {
        $request->markStep(DemoRequest::STEP_ACCOUNT);

        if ($request->client_id && $client = Client::query()->find($request->client_id)) {
            return $client;
        }

        $subdomain = $this->subdomains->generateUnique($request->email);

        $attributes = [
            'name' => $request->name,
            'phone' => $request->phone,
            'email' => $request->email,
            'country_id' => $request->country_id ?: 1,
            'is_demo' => true,
            'sub_domain' => $subdomain,
            'manager_id' => $request->manager_id,
            'partner_id' => $this->resolvePartnerId($request),
        ];

        try {
            $client = Client::create($attributes);
        } catch (\Throwable $e) {
            Log::error('DemoProvisioner: failed to create client', [
                'demo_request_id' => $request->id,
                'attributes' => $attributes,
                'error' => $e->getMessage(),
            ]);

            throw new DemoProvisioningException(
                'client_create_failed',
                'Не удалось создать аккаунт. Попробуйте ещё раз через минуту.',
                retryable: true
            );
        }

        $request->update([
            'client_id' => $client->id,
            'sub_domain' => $client->sub_domain,
        ]);

        return $client;
    }

    /** Партнёр менеджера важнее партнёра из ссылки: менеджер закреплён явно. */
    private function resolvePartnerId(DemoRequest $request): ?int
    {
        if ($request->manager_id) {
            $manager = User::query()->find($request->manager_id);

            if ($manager?->partner_id) {
                return (int) $manager->partner_id;
            }
        }

        return $request->partner_id ? (int) $request->partner_id : null;
    }

    /* ---------------------------------------------------------------- */
    /* Шаг 2. Поддомен и база тенанта                                    */
    /* ---------------------------------------------------------------- */

    private function ensureSubdomain(DemoRequest $request, Client $client, bool $alreadyCreated = false): void
    {
        $request->markStep(DemoRequest::STEP_WORKSPACE);

        // Поддомен создан в прошлой попытке — просто идём дальше.
        if ($alreadyCreated) {
            return;
        }

        $url = (string) config('demo.endpoints.create_subdomain');
        $payload = [
            'subdomain' => $client->sub_domain,
            'country' => (int) $client->country_id === 2 ? 'uz' : 'tj',
        ];

        try {
            // createSubdomain в CRM закрыт сервисным токеном (X-Service-Token).
            $response = CrmHttp::client()
                ->timeout((int) config('demo.provisioning.subdomain_timeout', 90))
                ->post($url, $payload);
        } catch (\Throwable $e) {
            $this->logs->logApiResponse(
                organizationId: null,
                clientId: (int) $client->id,
                action: 'create_subdomain',
                method: 'POST',
                url: $url,
                payload: $payload,
                error: $e->getMessage()
            );

            Log::error('DemoProvisioner: createSubdomain unreachable', [
                'demo_request_id' => $request->id,
                'url' => $url,
                'subdomain' => $client->sub_domain,
                'error' => $e->getMessage(),
            ]);

            throw new DemoProvisioningException(
                'subdomain_failed',
                'Не удалось подготовить рабочее пространство. Попробуйте ещё раз через минуту.',
                retryable: true
            );
        }

        $this->logs->logApiResponse(
            organizationId: null,
            clientId: (int) $client->id,
            action: 'create_subdomain',
            method: 'POST',
            url: $url,
            payload: $payload,
            response: $response
        );

        // CRM больше не отдаёт чужой тенант как успех: 409 — поддомен уже занят.
        if ($response->status() === 409) {
            throw new DemoProvisioningException(
                'subdomain_taken',
                'Пользователь с таким поддоменом уже существует. Укажите другой email.'
            );
        }

        if (!$response->successful()) {
            Log::error('DemoProvisioner: createSubdomain rejected', [
                'demo_request_id' => $request->id,
                'url' => $url,
                'subdomain' => $client->sub_domain,
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 500),
            ]);

            throw new DemoProvisioningException(
                'subdomain_failed',
                'Не удалось подготовить рабочее пространство. Попробуйте ещё раз через минуту.',
                retryable: $response->serverError()
            );
        }
    }

    private function resolveOrganization(DemoRequest $request, Client $client): Organization
    {
        $request->markStep(DemoRequest::STEP_CRM);

        if ($request->organization_id && $organization = Organization::query()->find($request->organization_id)) {
            return $organization;
        }

        $organization = Organization::create([
            'name' => $client->name,
            'email' => $client->email,
            'phone' => $client->phone,
            'client_id' => $client->id,
            'has_access' => true,
        ]);

        $request->update(['organization_id' => $organization->id]);

        return $organization;
    }


    private function createOrganizationInCrm(
        DemoRequest $request,
        Client $client,
        Organization $organization,
        string $password
    ): ?string {
        $domain = config('services.sham.domain');
        $url = CrmHttp::tenantUrl((string) $client->sub_domain, (string) $domain, '/api/organization');
        $tariff = $this->demoTariff($client);

        $payload = [
            'name' => $organization->name,
            'email' => $client->email,
            'phone' => $client->phone,
            'tariff_id' => $tariff?->id ?? (int) config('demo.tariff.default', 4),
            'user_count' => $tariff?->user_count,
            'project_count' => $tariff?->project_count,
            'b_organization_id' => $organization->id,
            'password' => $password,
            'is_demo' => true,
            'channels_count' => $tariff?->channels_count ?? 3,
            'issue_demo_login_token' => true,
        ];

        // Сфера и команда из конструктора на сайте: CRM подставит их в онбординг.
        if (!empty($request->onboarding)) {
            $payload['onboarding'] = $request->onboarding;
        }

        $attempts = max(1, (int) config('demo.provisioning.crm_attempts', 8));
        $delayMs = (int) config('demo.provisioning.crm_retry_delay_ms', 1500);
        $timeout = (int) config('demo.provisioning.crm_timeout', 20);

        $lastError = null;
        $lastResponse = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                // Создание организации в CRM — с сервисным токеном (X-Service-Token).
                $response = CrmHttp::client()->timeout($timeout)->post($url, $payload);
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
                $this->pause($attempt, $delayMs);
                continue;
            }

            $lastResponse = $response;

            if ($response->successful()) {
                $this->logs->logApiResponse(
                    organizationId: (int) $organization->id,
                    clientId: (int) $client->id,
                    action: 'create_organization',
                    method: 'POST',
                    url: $url,
                    payload: $payload,
                    response: $response
                );

                SendBillingNumberJob::dispatch((int) $organization->id);

                $token = $response->json('result.demo_login_token');

                if (!is_string($token) || $token === '') {
                    Log::warning('DemoProvisioner: CRM returned no demo login token', [
                        'demo_request_id' => $request->id,
                        'organization_id' => $organization->id,
                    ]);

                    return null;
                }

                return $token;
            }

            $lastError = 'HTTP ' . $response->status();

            if (!$this->isRetryable($response)) {
                break;
            }

            $this->pause($attempt, $delayMs);
        }

        $this->logs->logApiResponse(
            organizationId: (int) $organization->id,
            clientId: (int) $client->id,
            action: 'create_organization',
            method: 'POST',
            url: $url,
            payload: $payload,
            response: $lastResponse,
            error: $lastError
        );


        throw new DemoProvisioningException(
            'crm_unreachable',
            'CRM пока не отвечает. Мы продолжим настройку и пришлём доступы на почту.',
            retryable: true
        );
    }

    private function isRetryable(Response $response): bool
    {
        return $response->serverError() || $response->status() === 429;
    }

    private function pause(int $attempt, int $delayMs): void
    {
        usleep(min($attempt, 4) * $delayMs * 1000);
    }

    private function demoTariff(Client $client): ?Tariff
    {
        $byCountry = (array) config('demo.tariff.by_country', []);
        $default = (int) config('demo.tariff.default',);
        $tariffId = $byCountry[(int) $client->country_id] ?? $default;

        return Tariff::query()->find($tariffId) ?? Tariff::query()->find($default);
    }

    private function notify(Client $client, Organization $organization, string $password, bool $asLead = true): void
    {
        SendSiteAccessEmailJob::dispatch($client, $organization, $password);

        if (!$asLead) {
            return;
        }

        SendToShamJob::dispatch(
            $client->phone,
            $this->demoTariff($client)?->name,
            $client->email,
            $client->name,
            $client->country?->name ?? Country::find($client->country_id)?->name,
            $client->partner?->id
        );
    }

    private function rollback(DemoRequest $request): void
    {
        try {
            if ($request->organization_id) {
                Organization::query()->whereKey($request->organization_id)->delete();
            }

            if ($request->client_id) {
                Client::query()->whereKey($request->client_id)->delete();
            }

            $request->update(['client_id' => null, 'organization_id' => null]);
        } catch (\Throwable $e) {
            Log::error('DemoProvisioner: rollback failed', [
                'demo_request_id' => $request->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
