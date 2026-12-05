<?php

namespace App\Console\Commands;

use App\Services\Referrals\ReferralService;
use Illuminate\Console\Command;

/**
 * Начисляет бонус за друзей, которые уже оплатили, но приглашающему сразу
 * начислить не удалось (например, у его организации не было платных услуг).
 */
class RewardPendingReferralsCommand extends Command
{
    protected $signature = 'app:referrals-reward-pending';

    protected $description = 'Начислить отложенные бонусы «Пригласи друга».';

    public function handle(ReferralService $service): int
    {
        $count = $service->rewardPending();
        $this->info("Начислено бонусов: {$count}");

        return self::SUCCESS;
    }
}
