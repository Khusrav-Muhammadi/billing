<?php

namespace App\Jobs;

use App\Models\Invoice;
use App\Services\Mailing\BrevoMailService;
use App\Services\Payment\InvoiceProvider;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Письмо клиенту со счётом на продление: сумма, период, ссылка на оплату и PDF (через BrevoMailService, как остальные письма billing). */
class SendCsRenewalInvoiceEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        public int $invoiceId,
        public string $to,
        public string $recipientName,
        public string $currency,
        public ?string $paymentUrl,
    ) {
        $this->afterCommit = true;
    }

    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(BrevoMailService $mail, InvoiceProvider $provider): void
    {
        $invoice = Invoice::query()->with('organization:id,client_id')->findOrFail($this->invoiceId);
        $data = json_decode((string) $invoice->additional_data, true) ?: [];
        $number = (string) ($invoice->payment_provider_id ?: $invoice->id);

        $pdf = $provider->generatePDF($invoice)->getContent();

        $sent = $mail->sendWithView(
            to: $this->to,
            subject: 'Счёт на продление shamCRM № ' . $number,
            view: 'mail.cs_renewal_invoice',
            data: [
                'recipientName' => $this->recipientName,
                'number' => $number,
                'amount' => number_format((float) $invoice->total_amount, 2, '.', ' '),
                'currency' => $this->currency,
                'periodFrom' => $data['period_from'] ?? '',
                'periodTo' => $data['period_to'] ?? '',
                'paymentUrl' => $this->paymentUrl,
            ],
            sendInternalCopy: false,
            logContext: [
                'organization_id' => $invoice->organization_id,
                'client_id' => $invoice->organization?->client_id,
                'action' => 'cs_renewal_invoice_email',
            ],
            attachments: [['filename' => 'invoice_' . $number . '.pdf', 'content' => $pdf]],
        );

        if (!$sent) {
            throw new \RuntimeException('Не удалось отправить письмо со счётом на продление.');
        }
    }
}
