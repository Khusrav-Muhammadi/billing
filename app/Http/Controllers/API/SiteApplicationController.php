<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Jobs\NewErrorMessageJob;
use App\Jobs\NewSiteRequestJob;
use App\Jobs\SendToShamJob;
use App\Jobs\SubDomainJob;
use App\Models\Client;
use App\Models\Country;
use App\Models\SiteApplications;
use App\Models\User;
use App\Services\Site\DemoEmailAvailability;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;


class SiteApplicationController extends Controller
{
    public function index()
    {
        $applications = SiteApplications::query()
            ->latest()
            ->limit(200)
            ->get();

        $types = [
            'partner' => 'Партнёр',
            'corporate' => 'Корпоративная',
            'individual' => 'Индивидуальная',
            'site' => 'Сайт',
            'demo' => 'Демо',
        ];

        return view('admin.site-applications.index', compact('applications', 'types'));
    }

    public function destroy(SiteApplications $siteApplication)
    {
        $siteApplication->delete();

        return redirect()->route('site-application.index')->with('success', 'Запрос удалён');
    }


    public function store(Request $request)
    {
        $validated = $this->validateRequest($request);

        if ($validated['request_type'] === 'demo') {

            $conflict = $this->checkExistingClient($validated);
            if ($conflict) {
                NewErrorMessageJob::dispatch($conflict['message'], [
                    'email' => $validated['email'],
                    'phone' => $validated['phone']
                ]);

                return response()->json([
                    'success' => false,
                    'message' => $conflict['message']
                ], 409);
            }

            $client = $this->createDemoClient($validated);
            if (!$client) {
                return response()->json([
                    'success' => false,
                    'message' => 'Не удалось создать демо-аккаунт. Попробуйте позже.'
                ], 500);
            }

            SubDomainJob::dispatch($client);

            $data = [
                'name' => $client->name,
                'email' => $client->email,
                'phone' => $client->phone,
                'client_id' => $client->id,
                'has_access' => true,
                'partner_id' => $validated['partner_id'],
                'country_id' => $validated['region_id']
            ];
            (new \App\Repositories\OrganizationRepository())->store($client, $data);

            SendToShamJob::dispatch(
                $client->phone,
                $client->tariff?->name,
                $client->email,
                $client->name,
                $client->country?->name,
                $client->partner?->id
            );

        } elseif ($validated['request_type'] === 'individual') {

            SendToShamJob::dispatch(
                $validated['phone'],
                'Тариф: Индивидуальный тариф',
                $validated['email'],
                $validated['fio'],
                Country::find($validated['region_id'])?->name
            );

        } else {
            $this->createRegularApplication($validated);
            NewSiteRequestJob::dispatch(User::first(), $validated['request_type']);
        }

        return response()->json(['success' => true]);
    }


    /**
     * Проверка email для формы демо.
     *
     * Оставлен для старой версии сайта: та считает занятым любой не-2xx ответ.
     * Новая версия использует GET /api/v2/demo/email-check, который отдаёт
     * решение полем `available` и всегда 200.
     */
    public function verifyEmail(Request $request, DemoEmailAvailability $availability)
    {
        $data = $request->validate([
            'email' => 'required|string|max:255',
        ], [
            'email.required' => 'Поле email обязательно.',
            'email.max' => 'Поле email не должно превышать 255 символов.',
        ]);

        $email = mb_strtolower(trim($data['email']));
        $check = $availability->check($email);

        if (!$check['available']) {
            return response()->json([
                'success' => false,
                'reason' => $check['reason'],
                'message' => $check['message'],
            ], in_array($check['reason'], [
                DemoEmailAvailability::REASON_TAKEN,
                DemoEmailAvailability::REASON_SUBDOMAIN,
            ], true) ? 409 : 422);
        }

        return response()->json([
            'success' => true,
            'email' => $email,
        ]);
    }

    // checkEmail() удалён: маршрута и вызовов нет, а check-email в CRM теперь требует X-Service-Token.
    // Дубликаты email проверяет DemoEmailAvailability::existsInCrm.

    /** MX/A check с поддержкой IDN (домейн сюда уже в ASCII). */
    private function hasDns(string $asciiDomain): bool
    {
        // MX предпочтительнее; если нет — допускаем A как fallback
        return checkdnsrr($asciiDomain, 'MX') || checkdnsrr($asciiDomain, 'A');
    }
    private function validateWithApi(string $email): array
    {
        // Ключи emailvalidation.io только из env (EMAILVALIDATION_API_KEY, EMAILVALIDATION_API_KEY_BACKUP).
        // Раньше были зашиты в код.
        $primaryKey = trim((string) config('services.emailvalidation.key', ''));
        $backupKey = trim((string) config('services.emailvalidation.backup_key', ''));

        if ($primaryKey === '') {
            $primaryKey = $backupKey;
            $backupKey = '';
        }

        if ($primaryKey === '') {
            Log::warning('emailvalidation.io: ключ не настроен (EMAILVALIDATION_API_KEY), проверка email пропущена');

            return [
                'api_used'     => false,
                'deliverable'  => true,
                'state'        => 'skipped',
                'format_valid' => null,
                'smtp_check'   => null,
                'disposable'   => null,
            ];
        }

        try {
            $resp = $this->sendEmailValidationRequest($email, $primaryKey);

            if ($resp->status() === 429 && !empty($backupKey)) {
                $resp = $this->sendEmailValidationRequest($email, $backupKey);

                if ($resp->status() === 429) {
                    return [
                        'api_used'     => false,
                        'deliverable'  => true, // Пропускаем из-за лимита
                        'state'        => 'rate_limited',
                        'format_valid' => null,
                        'smtp_check'   => null,
                        'disposable'   => null,
                    ];
                }
            }

            if ($resp->status() === 429) {
                return [
                    'api_used'     => false,
                    'deliverable'  => true, // Пропускаем из-за лимита (без ключа deliverable вызывающий код падал)
                    'state'        => 'rate_limited',
                    'format_valid' => null,
                    'smtp_check'   => null,
                    'disposable'   => null,
                ];
            }

            if ($resp->successful()) {
                $data = $resp->json();
                $deliverable = (($data['state'] ?? '') === 'deliverable');

                return [
                    'api_used' => true,
                    'deliverable' => $deliverable,
                    'state' => $data['state'] ?? null,
                    'format_valid' => (bool)($data['format_valid'] ?? false),
                    'smtp_check' => (bool)($data['smtp_check'] ?? false),
                    'disposable' => (bool)($data['disposable'] ?? false),
                ];
            }

            return [
                'api_used' => false,
                'deliverable' => null,
                'state' => null,
                'format_valid' => null,
                'smtp_check' => null,
                'disposable' => null,
            ];
        } catch (\Throwable $e) {
            return [
                'api_used' => false,
                'deliverable' => null,
                'state' => null,
                'format_valid' => null,
                'smtp_check' => null,
                'disposable' => null,
            ];
        }
    }
    private function checkExistingClient(array $data): ?array
    {
        $email = $data['email'] ?? null;
        $subdomain = $email ? $this->generateSubdomain($email) : null;

        if ($email) {
            $clientByEmail = Client::query()->where('email', $email)->first();
            if ($clientByEmail) {
                return [
                    'reason' => 'email',
                    'client' => $clientByEmail,
                    'message' => 'Этот email уже используется в системе. Если это вы — восстановите доступ через форму входа.',
                ];
            }
        }

        if ($subdomain) {
            $clientBySub = Client::query()->where('sub_domain', $subdomain)->first();
            if ($clientBySub) {
                return [
                    'reason' => 'subdomain',
                    'client' => $clientBySub,
                    'message' => 'Пользователь с таким поддоменом уже существует.',
                ];
            }
        }

        return null;
    }

    private function validateRequest(Request $request): array
    {
        return $request->validate([
            'fio' => 'required|string|max:255',
            'phone' => 'required|string|max:20',
            'email' => [Rule::requiredIf($request->input('request_type') === 'demo'), 'nullable', 'email', 'max:255'],
            'region_id' => 'nullable|integer',
            'request_type' => 'required|string|in:demo,partner,corporate,individual,site',
            'organization' => 'nullable|string|max:255',
            'comment' => 'nullable|string|max:2000',
            'partner_id' => 'nullable',
            'manager_id' => 'nullable',
        ], [
            'fio.required' => 'Поле ФИО обязательно для заполнения.',
            'fio.string' => 'Поле ФИО должно быть строкой.',
            'fio.max' => 'Поле ФИО не должно превышать 255 символов.',
            'phone.required' => 'Поле телефон обязательно для заполнения.',
            'phone.string' => 'Поле телефон должно быть строкой.',
            'phone.max' => 'Поле телефон не должно превышать 20 символов.',
            'email.required' => 'Поле email обязательно для демо-аккаунта.',
            'email.email' => 'Пожалуйста введите правильный адрес почты',
            'email.max' => 'Поле email не должно превышать 255 символов.',
            'region_id.integer' => 'Поле регион должно быть числом.',
            'request_type.required' => 'Поле тип заявки обязательно для заполнения.',
            'request_type.string' => 'Поле тип заявки должно быть строкой.',
            'request_type.in' => 'Поле тип заявки должно быть одним из: demo, partner, corporate, individual.',
        ]);
    }

    private function sendEmailValidationRequest(string $email, ?string $apiKey)
    {
        return Http::timeout(10)->get('https://api.emailvalidation.io/v1/info', [
            'apikey' => $apiKey,
            'email' => $email,
        ]);
    }

    private function isNotTempDomain(string $domain): bool
    {
        $tempDomains = ['10minutemail.com', 'tempmail.org', 'guerrillamail.com', 'mailinator.com'];
        return !in_array(strtolower($domain), $tempDomains, true);
    }

    // (Опционально оставляем — вдруг используется ещё где-то)
    private function fallbackEmailValidation(string $email): bool
    {
        $domain = substr(strrchr($email, "@"), 1);
        $hasRecords = checkdnsrr($domain, 'MX') || checkdnsrr($domain, 'A');
        $isNotTemp = $this->isNotTempDomain($domain);
        return $hasRecords && $isNotTemp;
    }

    private function createDemoClient(array $data): ?Client
    {
        $countryId = $data['region_id'] ?? 1;

        $tariffId = match ($countryId) {
            2 => 8,
            default => 4,
        };

        $clientData = [
            'name' => $data['fio'],
            'phone' => $data['phone'],
            'email' => $data['email'],
            'country_id' => $countryId,
            'is_demo' => true,
            'sub_domain' => $this->generateSubdomain($data['email']),
            'manager_id' => $data['manager_id'] ?? null,
            'partner_id' => $data['partner_id'] ?? null,
        ];

        if (!empty($clientData['manager_id'])) {
            $manager = \App\Models\User::query()->find($clientData['manager_id']);
            if ($manager && !empty($manager->partner_id)) {
                $clientData['partner_id'] = $manager->partner_id;
            }
        }

        try {
            return Client::create($clientData);
        } catch (\Exception $e) {
            Log::error('Ошибка создания демо-клиента: ' . $e->getMessage(), $clientData);
            return null;
        }
    }

    private function generateSubdomain(string $email): string
    {
        $email = $email . '-new';
        [$local, $domain] = explode('@', $email);
        $isPublic = in_array(strtolower($domain), config('app.public_domains'));
        return Str::of($isPublic ? $local : $local . $domain)
            ->replace('_', '')
            ->lower()
            ->replaceMatches('/[^a-z0-9-]/', '')
            ->trim('-')
            ->replaceMatches('/-+/', '-')
            ->whenEmpty(fn() => 'default');
    }

    private function createRegularApplication(array $data): void
    {
        SiteApplications::create([
            'fio' => $data['fio'],
            'phone' => $data['phone'],
            'email' => $data['email'] ?? null,
            'organization' => $data['organization'] ?? null,
            'region' => Country::query()->find($data['region_id'] ?? null)?->name,
            'request_type' => $data['request_type'],
            'comment' => $data['comment'] ?? null,
        ]);
    }

    public function verifyPartnerEmail(Request $request)
    {
        $request->validate([
            'email' => 'required|string|max:255',
        ], [
            'email.required' => 'Поле email обязательно.',
            'email.max'      => 'Поле email не должно превышать 255 символов.',
        ]);

        $raw   = trim((string)$request->input('email'));
        $email = mb_strtolower($raw);

        $atPos = strrpos($email, '@');
        if ($atPos === false || $atPos === mb_strlen($email) - 1) {
            return response()->json([
                'success' => false,
                'reason'  => 'invalid_format',
                'message' => 'Пожалуйста введите правильный адрес почты.',
            ], 422);
        }

        $domain = substr($email, $atPos + 1);

        $asciiDomain = function_exists('idn_to_ascii')
            ? (idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain)
            : $domain;

        $subdomain = $this->generateSubdomain($email);
        if (Client::query()->where('email', $email)->exists()) {
            return response()->json([
                'success' => false,
                'reason'  => 'email_exists',
                'message' => 'Клиент успешно найден',
            ], 200);
        }

        if (Client::query()->where('sub_domain', $subdomain)->exists()) {
            return response()->json([
                'success' => false,
                'reason'  => 'subdomain_exists',
                'message' => 'Пользователь с таким поддоменом уже существует.',
            ], 409);
        }

        if (!$this->hasDns($asciiDomain)) {
            return response()->json([
                'success' => false,
                'reason'  => 'dns_not_found',
                'message' => 'Указанный email адрес не является действительным.',
                'details' => ['domain' => $domain],
            ], 422);
        }

        $formatValid = filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
        if (!$formatValid) {
            return response()->json([
                'success' => false,
                'reason'  => 'invalid_format',
                'message' => 'Пожалуйста введите правильный адрес почты.',
            ], 422);
        }


        $api = $this->validateWithApi($email);
        if (!$api['deliverable']) {
            return response()->json([
                'success' => false,
                'reason'  => 'not_deliverable',
                'message' => 'Указанный email адрес не является действительным.',
                'details' => $api,
            ], 422);
        }

        if (!Client::query()->where('email', $email)->exists()) {
            return response()->json([
                'success' => false,
                'reason'  => 'email_exists',
                'message' => 'Клиент не найден , почта проверена',
            ], 400);
        }

        return response()->json([
            'success'   => true,
            'email'     => $email
        ]);
    }

}
