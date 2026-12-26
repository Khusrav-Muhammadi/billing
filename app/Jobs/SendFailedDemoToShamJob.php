<?php

namespace App\Jobs;

use App\Models\Country;
use App\Models\DemoRequest;
use App\Services\Site\SiteLeadSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Демо-кабинет не создался: отдаём человека в отдел продаж, доступ выдадут вручную.
 *
 * Всегда в общий отдел, а не в CRM партнёра: создать кабинет может только он.
 */
class SendFailedDemoToShamJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Кабинеты обычно не создаются, когда лежит сама CRM, поэтому повторяем до девяти часов. */
    public int $tries = 5;

    public array $backoff = [300, 1800, 7200, 21600];

    public function __construct(public DemoRequest $demoRequest)
    {
    }

    public function handle(SiteLeadSender $sender): void
    {
        $request = $this->demoRequest;

        // Человек уже отправил форму ещё раз: о нём сообщит новая заявка.
        $retried = DemoRequest::query()
            ->where('id', '>', $request->id)
            ->where(fn ($q) => $q->where('email', $request->email)->orWhere('phone', $request->phone))
            ->exists();

        if ($retried) {
            return;
        }

        $sender->send([
            'phone' => $request->phone,
            'email' => $request->email,
            'name_company' => $request->name,
            'region' => Country::query()->find($request->country_id)?->name ?? '',
            'demo_failed' => true,
        ]);
    }
}
