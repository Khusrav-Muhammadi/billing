<?php

namespace App\Console\Commands;

use App\Services\Currency\NbtRateService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SyncNbtRateCommand extends Command
{
    protected $signature = 'app:sync-nbt-rate {--date= : Дата Y-m-d, по умолчанию сегодня}';

    protected $description = 'Курс доллара Нацбанка Таджикистана (USD → TJS) в currency_rates';

    public function handle(NbtRateService $rates): int
    {
        try {
            $result = $rates->syncUsd($this->option('date') ?: null);
        } catch (\Throwable $e) {
            Log::error('NBT rate sync failed, last saved rate stays in use', ['error' => $e->getMessage()]);
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('%s: 1 USD = %s TJS (%s)', $result['date'], $result['rate'], $result['created'] ? 'записан' : 'уже был'));

        return self::SUCCESS;
    }
}
