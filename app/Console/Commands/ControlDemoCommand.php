<?php

namespace App\Console\Commands;

use App\Jobs\ConnectionJob;
use App\Jobs\TariffExtensionJob;
use App\Models\IntegrationActionLog;
use App\Models\Organization;
use Illuminate\Console\Command;

class ControlDemoCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:control-demo-command';

    //
    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Command description';

    private const DEMO_DAYS = 14;
    private const FOLLOW_UP_DAYS = [3, 6, 14, 18];

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $organizations = Organization::query()
            ->whereHas('client', function ($query) {
                return $query->where('nfr', false);
            })
            ->whereDoesntHave('connections')
            // Учебные демо кандидатов живут, пока идёт обучение
            ->whereNotIn('client_id', \App\Models\TrainingDemo::query()->whereNull('closed_at')->whereNotNull('client_id')->select('client_id'))
            ->with('client:id,name,email,is_demo,is_active,created_at')
            ->get();

        foreach ($organizations as $organization) {
            $daysSinceCreated = (int)$organization->created_at->diffInDays(now());

            if ($daysSinceCreated > self::DEMO_DAYS) {
                $organization->client?->update(['is_active' => false]);
                TariffExtensionJob::dispatch($organization, false);
            }
        }

    }

}
