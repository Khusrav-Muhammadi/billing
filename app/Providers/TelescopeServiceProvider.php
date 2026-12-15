<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\TelescopeApplicationServiceProvider;

class TelescopeServiceProvider extends TelescopeApplicationServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Telescope::night();

        $this->hideSensitiveRequestDetails();

        $isLocal = $this->app->environment('local');

        // TELESCOPE_RECORD_ALL=true — писать все записи и на проде (по умолчанию только ошибки и проблемы).
        $recordAll = (bool) config('telescope.record_all', false);

        Telescope::filter(function (IncomingEntry $entry) use ($isLocal, $recordAll) {
            return $isLocal || $recordAll ||
                   $entry->isReportableException() ||
                   $entry->isFailedRequest() ||
                   $entry->isFailedJob() ||
                   $entry->isScheduledTask() ||
                   $entry->hasMonitoredTag();
        });
    }

    /**
     * Prevent sensitive request details from being logged by Telescope.
     */
    protected function hideSensitiveRequestDetails(): void
    {
        // Всегда, в любом окружении: в запросы billing приходят ключи Payme/Click, сервисные токены, пароли.
        Telescope::hideRequestParameters([
            '_token',
            'password',
            'password_confirmation',
            'current_password',
            'new_password',
            'code',
            'token',
            'secret',
            'secret_key',
            'sign_string',
        ]);

        Telescope::hideRequestHeaders([
            'cookie',
            'x-csrf-token',
            'x-xsrf-token',
            'authorization',
            'php-auth-pw',
            'x-service-token',
            'x-site-token',
            'x-partners-token',
            'signature',
        ]);

        Telescope::hideResponseParameters([
            'token',
            'access_token',
            'plainTextToken',
        ]);
    }

    /**
     * Register the Telescope gate.
     *
     * This gate determines who can access Telescope in non-local environments.
     */
    protected function gate(): void
    {
        Gate::define('viewTelescope', function ($user) {
            // Только админы billing (users.role = admin), вошедшие в веб-админку.
            return ($user->role ?? null) === 'admin';
        });
    }
}
