<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Site\SiteLeadSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendToShamJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Повторы через минуту и через десять: CRM могла быть недоступна. */
    public array $backoff = [60, 600];

    public function __construct(
        public string $phone,
        public ?string $tariff = null,
        public string $email,
        public string $name,
        public ?string $region = null,
        public ?int $partnerId = null
    ) {}

    public function handle(SiteLeadSender $sender): void
    {
        $partner = User::find($this->partnerId);

        // Партнёр завёл демо самому себе на портале: это не заявка клиента.
        if ($partner?->email && strcasecmp($partner->email, $this->email) === 0) {
            return;
        }

        $sender->send([
            'phone' => $this->phone,
            'tarif' => 'VIP',
            'email' => $this->email,
            'name_company' => $this->name,
            'region' => $this->region ?? '',
        ], $partner);
    }
}
