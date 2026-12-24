<?php

namespace App\Services\Training;

use App\Jobs\ProvisionDemoAccountJob;
use App\Jobs\SendPartnerDemoLinkCodeJob;
use App\Models\Client;
use App\Models\DemoRequest;
use App\Models\Organization;
use App\Models\TrainingDemo;
use App\Models\User;
use App\Services\Site\DemoEmailAvailability;
use App\Support\CrmHttp;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Учебное демо кандидата: создать или привязать (код на почту демо), войти, собрать факты для проверки практики.
 * По образцу PartnerOwnDemoService, но без партнёра, NFR и заявок в продажи.
 */
class TrainingDemoService
{
    private const CODE_TTL_MINUTES = 15;
    private const MAX_ATTEMPTS = 5;

    public function __construct(private readonly DemoEmailAvailability $availability)
    {
    }

    public function current(int $candidate): ?array
    {
        $demo = TrainingDemo::query()->where('candidate_id', $candidate)->first();

        return $demo ? $this->serialize($this->refreshClient($demo)) : null;
    }

    /**
     * @param  array{name: string, email: string, phone: string, country_id?: int|null}  $data
     *
     * @throws ValidationException
     */
    public function create(int $candidate, array $data): array
    {
        return Cache::lock('training_demo_'.$candidate, 30)->block(10, function () use ($candidate, $data) {
            $demo = TrainingDemo::query()->where('candidate_id', $candidate)->first();
            if ($demo && !$this->failed($demo)) {
                return $this->serialize($this->refreshClient($demo));
            }

            $this->hit('create', $candidate, 5, 3600, 'email');
            $email = DemoEmailAvailability::normalize($data['email']);
            $check = $this->availability->check($email);
            if (!$check['available']) {
                throw ValidationException::withMessages(['email' => $check['message']]);
            }

            $request = DB::transaction(function () use ($candidate, $data, $email) {
                $request = DemoRequest::create([
                    'name' => trim($data['name']),
                    'email' => $email,
                    'phone' => $data['phone'],
                    'country_id' => $data['country_id'] ?? null,
                    'purpose' => DemoRequest::PURPOSE_TRAINING,
                    'status' => DemoRequest::STATUS_QUEUED,
                    'step' => DemoRequest::STEP_ACCOUNT,
                    'user_agent' => 'onboarding',
                ]);
                TrainingDemo::query()->updateOrCreate(
                    ['candidate_id' => $candidate],
                    ['demo_request_id' => $request->id, 'client_id' => null, 'closed_at' => null, 'limits_raised_at' => null],
                );

                return $request;
            });
            ProvisionDemoAccountJob::dispatch($request);

            return $this->current($candidate);
        });
    }

    /** @throws ValidationException */
    public function startLink(int $candidate, string $email, string $name): array
    {
        $this->hit('link', $candidate, 5, self::CODE_TTL_MINUTES * 60, 'email');
        $this->assertNoDemo($candidate, 'email');

        $email = DemoEmailAvailability::normalize($email);
        // Только демо: рабочую CRM клиента или партнёра учебной сделать нельзя
        $client = Client::query()->whereRaw('LOWER(email) = ?', [$email])
            ->where('is_demo', true)->where('nfr', false)->latest('id')->first();

        if (!$client || !$this->organization($client)) {
            throw ValidationException::withMessages(['email' => 'Демо shamCRM с такой почтой не найдено. Проверьте почту или создайте новое демо.']);
        }
        $this->assertFree($client, $candidate, 'email');

        $code = (string) random_int(100000, 999999);
        Cache::put($this->codeKey($candidate), [
            'client_id' => $client->id,
            'hash' => hash('sha256', $code),
            'attempts' => 0,
        ], now()->addMinutes(self::CODE_TTL_MINUTES));

        SendPartnerDemoLinkCodeJob::dispatch($email, $code, $name, $this->crmHost($client), self::CODE_TTL_MINUTES, 'mail.training_demo_link_code');

        return ['email' => $email, 'ttl_minutes' => self::CODE_TTL_MINUTES];
    }

    /** @throws ValidationException */
    public function confirmLink(int $candidate, string $code): array
    {
        return Cache::lock('training_demo_'.$candidate, 30)->block(10, function () use ($candidate, $code) {
            $key = $this->codeKey($candidate);
            $pending = Cache::get($key);
            if (!$pending) {
                throw ValidationException::withMessages(['code' => 'Код истёк. Запросите новый.']);
            }
            if (!hash_equals($pending['hash'], hash('sha256', trim($code)))) {
                $pending['attempts']++;
                if ($pending['attempts'] >= self::MAX_ATTEMPTS) {
                    Cache::forget($key);
                    throw ValidationException::withMessages(['code' => 'Слишком много попыток. Запросите новый код.']);
                }
                Cache::put($key, $pending, now()->addMinutes(self::CODE_TTL_MINUTES));
                throw ValidationException::withMessages(['code' => 'Неверный код.']);
            }

            Cache::forget($key);
            $this->assertNoDemo($candidate, 'code');
            $client = Client::query()->findOrFail($pending['client_id']);
            $this->assertFree($client, $candidate, 'code');
            TrainingDemo::query()->updateOrCreate(
                ['candidate_id' => $candidate],
                ['client_id' => $client->id, 'demo_request_id' => null, 'closed_at' => null, 'limits_raised_at' => null],
            );

            return $this->current($candidate);
        });
    }

    /** Одноразовая ссылка входа. */
    public function loginUrl(int $candidate): string
    {
        if (!RateLimiter::attempt('training_demo_login_'.$candidate, 20, fn () => true)) {
            throw new RuntimeException('Too many training demo logins.');
        }
        [$client, $organization] = $this->ready($candidate);
        $this->raiseLimits($candidate, $client, $organization);

        // own_crm: через 14 дней CRM снимает is_demo, а обучение ещё идёт
        $token = $this->call($client, '/api/organization/demo-login-token', ['b_organization_id' => $organization->id, 'own_crm' => true])
            ->json('result.demo_login_token');
        if (!is_string($token) || $token === '') {
            throw new RuntimeException('CRM did not issue demo login token.');
        }

        return rtrim($client->crmUrl(), '/').'/demo-login?token='.urlencode($token);
    }

    /** Один раз на демо, при первом входе. Сбой не мешает войти: повторим при следующем. */
    private function raiseLimits(int $candidate, Client $client, Organization $organization): void
    {
        $demo = TrainingDemo::query()->where('candidate_id', $candidate)->whereNull('limits_raised_at')->first();
        if (!$demo) {
            return;
        }
        try {
            $this->call($client, '/api/organization/training-limits', ['b_organization_id' => $organization->id]);
            $demo->forceFill(['limits_raised_at' => now()])->save();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Что кандидат сделал в демо с указанного момента. */
    public function facts(int $candidate, string $since): array
    {
        [$client, $organization] = $this->ready($candidate);
        $facts = $this->call($client, '/api/organization/training-facts', ['b_organization_id' => $organization->id, 'since' => $since])->json('result');
        if (!is_array($facts)) {
            throw new RuntimeException('CRM returned no training facts.');
        }

        return $facts;
    }

    public function close(int $candidate): void
    {
        TrainingDemo::query()->where('candidate_id', $candidate)->whereNull('closed_at')->update(['closed_at' => now()]);
    }

    /** @param  array<string, mixed>  $payload */
    private function call(Client $client, string $path, array $payload): Response
    {
        try {
            // Соединение с CRM изредка срывается (cURL 7): повторяем только его, ответы с ошибкой — нет
            $response = CrmHttp::client()->connectTimeout(3)->timeout(12)
                ->retry(3, 500, fn ($e) => $e instanceof ConnectionException, throw: false)
                ->post(CrmHttp::tenantUrl((string) $client->sub_domain, (string) config('services.sham.domain'), $path), $payload);
        } catch (ConnectionException $e) {
            throw new RuntimeException("CRM {$path}: нет соединения, client {$client->id}", 0, $e);
        }
        if (!$response->successful()) {
            throw new RuntimeException("CRM {$path}: HTTP {$response->status()}, client {$client->id}");
        }

        return $response;
    }

    /** @return array{0: Client, 1: Organization} */
    private function ready(int $candidate): array
    {
        $demo = TrainingDemo::query()->where('candidate_id', $candidate)->whereNull('closed_at')->first();
        $client = $demo ? $this->refreshClient($demo)->client : null;
        $organization = $client ? $this->organization($client) : null;
        if (!$client || !$organization || $demo->demoRequest?->isPending()) {
            throw new RuntimeException("Training demo is not ready, candidate {$candidate}.");
        }

        return [$client, $organization];
    }

    /** Клиента создаёт очередь: переносим его из заявки, когда появился. */
    private function refreshClient(TrainingDemo $demo): TrainingDemo
    {
        $clientId = $demo->demoRequest?->client_id;
        if (!$demo->client_id && $clientId && !$demo->demoRequest->isPending()) {
            $demo->update(['client_id' => $clientId]);
            $demo->unsetRelation('client');
        }

        return $demo;
    }

    private function failed(TrainingDemo $demo): bool
    {
        return !$demo->client_id && (!$demo->demoRequest || $demo->demoRequest->status === DemoRequest::STATUS_FAILED);
    }

    /** @throws ValidationException */
    private function assertNoDemo(int $candidate, string $field): void
    {
        $demo = TrainingDemo::query()->where('candidate_id', $candidate)->first();
        if ($demo && !$this->failed($demo)) {
            throw ValidationException::withMessages([$field => 'У вас уже есть учебное демо.']);
        }
    }

    /** @throws ValidationException */
    private function assertFree(Client $client, int $candidate, string $field): void
    {
        $taken = TrainingDemo::query()->where('client_id', $client->id)->where('candidate_id', '!=', $candidate)->exists()
            || User::query()->where('demo_client_id', $client->id)->exists();
        if ($taken) {
            throw ValidationException::withMessages([$field => 'Это демо уже занято. Создайте новое.']);
        }
    }

    private function organization(Client $client): ?Organization
    {
        return Organization::query()->where('client_id', $client->id)->orderBy('id')->first();
    }

    private function serialize(TrainingDemo $demo): array
    {
        $request = $demo->demoRequest;
        $client = $demo->client;
        $pending = (bool) $request?->isPending();
        $failed = $this->failed($demo);

        return [
            'status' => $pending ? 'pending' : ($failed ? 'failed' : 'ready'),
            'email' => $client?->email ?? $request?->email,
            'crm_host' => $client ? $this->crmHost($client) : '',
            'step_number' => $pending ? $request->stepNumber() : null,
            'step_total' => count(DemoRequest::STEPS),
            'message' => $failed ? $request?->failure_reason : null,
        ];
    }

    private function crmHost(Client $client): string
    {
        return $client->sub_domain ? (string) parse_url($client->crmUrl(), PHP_URL_HOST) : '';
    }

    /** @throws ValidationException */
    private function hit(string $action, int $candidate, int $max, int $decay, string $field): void
    {
        $key = "training_demo_{$action}_{$candidate}";
        if (RateLimiter::tooManyAttempts($key, $max)) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));
            throw ValidationException::withMessages([$field => "Слишком много попыток. Попробуйте через {$minutes} мин."]);
        }
        RateLimiter::hit($key, $decay);
    }

    private function codeKey(int $candidate): string
    {
        return 'training_demo_link_code_'.$candidate;
    }
}
