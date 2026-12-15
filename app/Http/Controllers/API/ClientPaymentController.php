<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\CommercialOffer;
use App\Models\Organization;
use App\Models\Payment;
use App\Services\ClientPaymentInvoiceEmailService;
use App\Services\Payment\InvoicePaymentItemPresenter;
use App\Support\ClientAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ClientPaymentController extends Controller
{
    public function invoice(Payment $payment, InvoicePaymentItemPresenter $presenter)
    {
        $this->ensureOwnPayment($payment);

        $payment->load('paymentItems');
        $offer = CommercialOffer::query()
            ->with([
                'organization:id,name,legal_name,INN,email,phone,order_number',
                'items:id,commercial_offer_id,tariff_id,quantity,unit_price,months,total_price',
                'items.tariff:id,name',
                'aiItems.plan:id,name,category',
            ])
            ->where('payment_id', $payment->id)
            ->first();

        // Сначала строки: сумма счёта может уменьшиться, если к внедрению добавили скидку за 12 месяцев.
        $items = $presenter->toApiItems($payment, $offer);

        return response()->json([
            'payment' => [
                'id' => $payment->id,
                'name' => $payment->name,
                'phone' => $payment->phone,
                'email' => $payment->email,
                'sum' => $payment->sum,
                'payment_type' => $payment->payment_type,
                'created_at' => $payment->created_at,
                'organization' => $offer?->organization
                    ? [
                        'id' => $offer->organization->id,
                        'name' => $offer->organization->name,
                        'legal_name' => $offer->organization->legal_name,
                        'INN' => $offer->organization->INN,
                        'email' => $offer->organization->email,
                        'phone' => $offer->organization->phone,
                        'order_number' => $offer->organization->order_number,
                    ]
                    : null,
            ],
            'items' => $items,
            'offer' => $offer
        ]);
    }

    public function updateInvoiceCustomer(Payment $payment, Request $request)
    {
        $this->ensureOwnPayment($payment);

        $data = $request->validate([
            'field' => ['required', 'string', 'in:legal_name,INN,email,phone'],
            'value' => ['nullable', 'string', 'max:255'],
        ]);

        $offer = CommercialOffer::query()
            ->with('organization:id,name,legal_name,INN,email,phone,order_number')
            ->where('payment_id', $payment->id)
            ->firstOrFail();

        $organization = $offer->organization;
        abort_if(!$organization, 404, 'Организация не найдена');

        $field = $data['field'];
        $value = trim((string) ($data['value'] ?? ''));

        $organization->forceFill([
            $field => $value !== '' ? $value : null,
        ])->save();

        $organization->refresh();

        return response()->json([
            'success' => true,
            'customer' => $this->invoiceCustomerData($organization),
        ]);
    }

    public function sendInvoiceEmail(Payment $payment, ClientPaymentInvoiceEmailService $invoiceEmailService)
    {
        $this->ensureOwnPayment($payment);

        try {
            $result = $invoiceEmailService->send($payment);

            return response()->json([
                'success' => true,
                'message' => 'Счет отправлен на почту: ' . $result['email'],
                'email' => $result['email'],
            ]);
        } catch (\Throwable $exception) {
            return response()->json([
                'success' => false,
                'message' => $exception->getMessage(),
            ], 422);
        }
    }

    /**
     * Счёт открывает, правит и отправляет только автор или партнёр его КП (или админ), как сами КП
     * в CommercialOfferStatusController. Раньше по перебору id партнёр читал чужие счета, менял
     * реквизиты чужой организации и рассылал чужие счета на почту.
     */
    private function ensureOwnPayment(Payment $payment): void
    {
        $user = Auth::user();
        if (ClientAccess::isAdmin($user)) {
            return;
        }

        $userId = (int) ($user?->id ?? 0);
        $owned = $userId > 0 && CommercialOffer::query()
            ->where('payment_id', $payment->id)
            ->where(function (Builder $query) use ($userId) {
                $query->where('created_by', $userId)
                    ->orWhere('partner_id', $userId);
            })
            ->exists();

        abort_unless($owned, 404);
    }

    private function invoiceCustomerData(Organization $organization): array
    {
        return [
            'legal_name' => (string) ($organization->legal_name ?: $organization->name ?: ''),
            'INN' => (string) ($organization->INN ?? ''),
            'email' => (string) ($organization->email ?? ''),
            'phone' => (string) ($organization->phone ?? ''),
        ];
    }
}
