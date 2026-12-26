<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        $schedule->command('app:control-demo-command')->dailyAt('00:01');
        // Telescope на проде: хранить записи 72 часа.
        $schedule->command('telescope:prune --hours=72')->dailyAt('03:30');
        $schedule->command('send:email')->dailyAt('00:01');
        // Потерянные уведомления Octo и Alif: спрашиваем банк и проводим оплату сами.
        $schedule->command('app:reconcile-online-payments')->everyTenMinutes()->withoutOverlapping();
        // Курс доллара Нацбанка Таджикистана. Повторы на случай, если сайт не ответил: на одну дату пишется одна строка.
        $schedule->command('app:sync-nbt-rate')->cron('5 6,9,12 * * *')->withoutOverlapping();

        // app:control-nfr-command удалена в fb59706 (4 мая 2026): NFR — рабочая CRM партнёра и не отключается.
        // Строка расписания осталась и каждую ночь падала с «command not defined».
        // Тёплые лиды партнёров: SLA 24 часа (команда ничего не делает, пока PARTNERS_LEADS_ENABLED=false).
        $schedule->command('partners:leads-sla')->everyTenMinutes()->withoutOverlapping();
        $schedule->command('app:notify-client')->dailyAt('09:00')->withoutOverlapping();
        $schedule->command('app:mark-unpartnered-organizations-without-connection')->dailyAt('00:05')->withoutOverlapping();
        $schedule->command('app:create-day-closing')->dailyAt('23:50')->withoutOverlapping();
        // До закрытия дня, чтобы зачисленный бонус успел попасть в баланс.
        $schedule->command('app:referrals-reward-pending')->dailyAt('23:00')->withoutOverlapping();

 
      $schedule->command('app:ai-fetch-and-bill')->everyThirtyMinutes()->withoutOverlapping();
        $schedule->command('app:ai-end-of-month')->dailyAt('23:59')->withoutOverlapping();
        $schedule->command('app:ai-start-of-month')->dailyAt('00:01')->withoutOverlapping();
        // Запасной запуск, если ночью сервер был недоступен: второй раз месяц не купится.
        $schedule->command('app:ai-start-of-month')->dailyAt('07:00')->withoutOverlapping();
        $schedule->command('app:ai-check-scheduled')->dailyAt('09:00')->withoutOverlapping();
        // Просроченный тариф анализа должен обнулить минуты в CRM.
        $schedule->command('app:ai-sync-call-analyse-quotas --queued')->dailyAt('00:10')->withoutOverlapping();
        // Лимит файлового хранилища в CRM: тариф + активные пакеты add_storage.
        $schedule->command('app:sync-storage-quotas --queued')->dailyAt('00:15')->withoutOverlapping();
        // Индекс здоровья клиента (светофор) за вчера: после закрытия дня (23:50) и ночных синхронизаций.
        $schedule->command('app:client-health-calculate')->dailyAt('01:00')->withoutOverlapping(180)->runInBackground();
        // Демо: письмо клиенту с низкой активностью за 7 дней, по вчерашним снимкам светофора (утром, не ночью).
        $schedule->command('app:demo-low-activity-email')->dailyAt('10:00')->withoutOverlapping();
        // Токены Sanctum живут 7 дней (config/sanctum.php): удаляем истёкшие больше суток назад.
        $schedule->command('sanctum:prune-expired --hours=24')->dailyAt('03:30')->withoutOverlapping();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
