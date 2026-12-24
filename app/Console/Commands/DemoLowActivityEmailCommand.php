<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Models\ClientHealthSnapshot;
use App\Models\IntegrationActionLog;
use App\Models\Organization;
use App\Services\ClientHealth\ClientHealthCalculator;
use App\Services\Mailing\BrevoMailService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Письмо демо-клиенту, который перестал пользоваться CRM. Уходит само, один раз за демо.
 *
 *   php artisan app:demo-low-activity-email             — отправить
 *   php artisan app:demo-low-activity-email --dry-run   — только показать, кому ушло бы
 *
 * Берёт вчерашние снимки светофора (app:client-health-calculate, 01:00) и смотрит сырые
 * цифры CRM за последние 7 дней. Цвет светофора и сам расчёт не трогает.
 *
 * Низкая активность — верно хотя бы одно:
 *  - в CRM заходили не больше чем в 1 день из 7 (лиды и диалоги из интеграций без входов
 *    работой не считаются);
 *  - заходили, но нет ни лида, ни сделки, ни заказа, ни товара, ни смены этапа, ни диалога.
 *
 * Не пишем: первые дни демо (окно в 7 дней ещё пустое), NFR, подключённым, отключённым,
 * без email, если CRM клиента ночью не ответила и если сегодня уже ушло другое демо-письмо.
 */
class DemoLowActivityEmailCommand extends Command
{
    protected $signature = 'app:demo-low-activity-email
        {--dry-run : Не отправлять, только показать список}';

    protected $description = 'Демо: письмо клиенту с низкой активностью за последние 7 дней';

    public const ACTION = 'demo_low_activity';

    /** С какого дня демо оцениваем (1 — день создания). */
    private const FROM_DEMO_DAY = 5;

    /** Дней со входом из 7, при которых считаем, что клиент почти не заходит. */
    private const MAX_LOGIN_DAYS = 1;

    private const TELEGRAM = '@shamcrm_uz';
    private const TELEGRAM_URL = 'https://t.me/shamcrm_uz';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $date = now()->subDay()->toDateString();

        $snapshots = ClientHealthSnapshot::query()
            ->whereDate('date', $date)
            ->where('client_type', 'demo')
            ->with('client')
            ->orderBy('client_id')
            ->get();

        if ($snapshots->isEmpty()) {
            // Ночной расчёт не прошёл: по старым цифрам не пишем.
            $this->warn("Снимков демо за {$date} нет: письма не отправлялись.");

            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;

        foreach ($snapshots as $snapshot) {
            try {
                $reason = $this->lowActivityReason($snapshot);
                if ($reason === null) {
                    continue;
                }

                $client = $snapshot->client;
                $organization = $client ? $this->demoOrganization($client) : null;
                if (!$organization || $this->alreadySent($organization) || $this->demoEmailSentToday($organization)) {
                    continue;
                }

                $this->line(sprintf(
                    '#%d %s <%s>: %s',
                    $client->id,
                    $client->sub_domain,
                    $client->email,
                    $reason === 'low_logins' ? 'мало заходил' : 'заходил, но не работал'
                ));

                if ($dryRun) {
                    $sent++;
                    continue;
                }

                $this->send($client, $organization, $reason) ? $sent++ : $failed++;
            } catch (Throwable $e) {
                // Один клиент не должен останавливать остальных.
                $failed++;
                Log::warning('demo-low-activity: письмо не отправлено', [
                    'client_id' => $snapshot->client_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->info(sprintf(
            '%s: %d, ошибок: %d (снимки за %s).',
            $dryRun ? 'Ушло бы писем' : 'Отправлено писем',
            $sent,
            $failed,
            $date
        ));

        return self::SUCCESS;
    }

    /** @return string|null low_logins | no_work | null — активность в норме или оценивать нельзя */
    private function lowActivityReason(ClientHealthSnapshot $snapshot): ?string
    {
        if ($snapshot->color === ClientHealthSnapshot::GREY || !$snapshot->period_started_at) {
            return null;
        }

        $demoDay = (int) $snapshot->period_started_at->diffInDays($snapshot->date, false) + 1;
        if ($demoDay < self::FROM_DEMO_DAY) {
            return null;
        }

        // CRM клиента ночью не ответила: цифр нет, клиент не виноват.
        $metrics = $snapshot->metrics;
        if (!is_array($metrics) || !is_array($metrics['weeks'] ?? null) || !is_array($metrics['activity'] ?? null)) {
            return null;
        }

        // Как в ClientHealthCalculator: старая CRM не отдаёт active_days, тогда берём пользователе-дни.
        $activeDays = data_get($metrics, 'activity.active_days');
        $activeDays = $activeDays !== null
            ? (int) $activeDays
            : (int) data_get($metrics, 'activity.active_user_days', 0);

        if ($activeDays <= self::MAX_LOGIN_DAYS) {
            return 'low_logins';
        }

        return $this->workLastWeek($metrics['weeks']) === 0 ? 'no_work' : null;
    }

    /** Действия за последние 7 дней (неделя 0 из метрик CRM). */
    private function workLastWeek(array $weeks): int
    {
        $work = 0;
        foreach ($weeks as $i => $week) {
            if (!is_array($week) || (int) ($week['week'] ?? $i) !== 0) {
                continue;
            }
            foreach (['dialogs', 'leads_new', 'deals_new', 'orders_new', 'goods_new', 'stage_changes'] as $key) {
                $work += max(0, (int) ($week[$key] ?? 0));
            }
        }

        return $work;
    }

    /** Действующая демо-организация клиента; null — клиенту не пишем. */
    private function demoOrganization(Client $client): ?Organization
    {
        if ($client->nfr || !$client->is_demo || !$client->is_active || trim((string) $client->email) === '') {
            return null;
        }

        $organizations = $client->organizations()->withCount('connections')->orderByDesc('created_at')->get();

        // Хоть одно подключение — клиент уже платный (или был им): это не демо.
        if ($organizations->isEmpty() || $organizations->sum('connections_count') > 0) {
            return null;
        }

        return $organizations->first();
    }

    private function alreadySent(Organization $organization): bool
    {
        // Неудачную отправку не считаем: завтра попробуем ещё раз.
        return $this->emailLogs($organization)
            ->where('action', self::ACTION)
            ->where('successful', true)
            ->exists();
    }

    /** Сегодня уже ушло другое демо-письмо (на 2-й/8-й день, за день до окончания): второе не шлём. */
    private function demoEmailSentToday(Organization $organization): bool
    {
        return $this->emailLogs($organization)
            ->where('action', 'like', 'demo\_%')
            ->where('action', '!=', self::ACTION)
            ->where('occurred_at', '>=', now()->startOfDay())
            ->exists();
    }

    private function emailLogs(Organization $organization)
    {
        return IntegrationActionLog::query()
            ->where('type', 'email')
            ->where(function ($query) use ($organization): void {
                $query->where('organization_id', $organization->id);

                if ($organization->client_id) {
                    $query->orWhere('client_id', $organization->client_id);
                }
            });
    }

    private function send(Client $client, Organization $organization, string $reason): bool
    {
        $subDomain = trim((string) $client->sub_domain);
        $crmUrl = $subDomain !== ''
            ? 'https://' . $subDomain . '.' . config('services.sham.domain')
            : null;

        return app(BrevoMailService::class)->sendWithView(
            to: (string) $client->email,
            subject: '3 шага, чтобы начать работу в shamCRM',
            view: 'mail.demo_low_activity',
            data: [
                'clientName' => $client->name,
                'reason' => $reason,
                'crmUrl' => $crmUrl,
                'telegram' => self::TELEGRAM,
                'telegramUrl' => self::TELEGRAM_URL,
            ],
            sendInternalCopy: false,
            logContext: [
                'organization_id' => $organization->id,
                'client_id' => $client->id,
                'action' => self::ACTION,
            ]
        );
    }
}
