<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\Payment\OnlinePaymentSettlement;
use Illuminate\Console\Command;

class ReconcileOnlinePaymentsCommand extends Command
{
    protected $signature = 'app:reconcile-online-payments {--days=3 : За сколько последних дней проверять платежи}';

    protected $description = 'Спросить Octo и Alif о неоплаченных платежах и провести те, чьё уведомление потерялось';

    public function handle(OnlinePaymentSettlement $settlement): int
    {
        Payment::query()
            ->whereIn('payment_type', ['octo', 'alif'])
            ->whereNull('paid_at')
            ->whereNotNull('transaction_id')
            ->whereBetween('created_at', [now()->subDays(max(1, (int) $this->option('days'))), now()->subMinutes(5)])
            ->orderBy('id')
            ->each(function (Payment $payment) use ($settlement): void {
                try {
                    if ($settlement->refresh($payment) === 'paid') {
                        $this->info("Платёж #{$payment->id} проведён.");
                    }
                } catch (\Throwable $e) {
                    report($e);
                }
            });

        return self::SUCCESS;
    }
}
