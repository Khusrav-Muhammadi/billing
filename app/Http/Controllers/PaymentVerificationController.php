<?php

namespace App\Http\Controllers;

use App\Exceptions\CheckoutUnavailableException;
use App\Models\CommercialOffer;
use App\Models\Payment;
use App\Services\Discounts\ClientDiscountService;
use App\Services\Payment\ClickAdvancedShopService;
use App\Services\Payment\OctoCheckoutService;
use App\Services\Payment\PaymeMerchantService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Carbon\Carbon;

class PaymentVerificationController extends Controller
{
    public function show(Request $request, string $provider, Payment $payment)
    {
        $provider = strtolower(trim($provider));

        if (!in_array($provider, ['alif', 'octo', 'payme', 'click'], true)) {
            abort(404);
        }

        if (strtolower((string) $payment->payment_type) !== $provider) {
            abort(404);
        }

        $offer = $this->offerForPayment($payment);
        $items = $payment->paymentItems()->get(['service_name', 'price']);

        $expiresTs = (int) $request->query('expires', 0);
        $expiresAt = $expiresTs > 0 ? Carbon::createFromTimestamp($expiresTs) : now()->addDays(7);
        $goUrl = URL::temporarySignedRoute('payment.verification.go', $expiresAt, array_filter([
            'provider' => $provider,
            'payment' => $payment->id,
            'return_url' => $this->trustedReturnUrlFromRequest($request),
        ]));

        return view('public.payment-verification', [
            'provider' => $provider,
            'providerLabel' => match ($provider) {
                'alif' => 'Alif',
                'payme' => 'Payme',
                'click' => 'Click',
                default => 'Octo Bank',
            },
            'payment' => $payment,
            'offer' => $offer,
            'items' => $items,
            'goUrl' => $this->isPaid($payment, $offer) ? null : $goUrl,
            'paid' => $this->isPaid($payment, $offer),
        ]);
    }

    public function go(Request $request, string $provider, Payment $payment)
    {
        $provider = strtolower(trim($provider));

        if (!in_array($provider, ['alif', 'octo', 'payme', 'click'], true)) {
            abort(404);
        }

        if (strtolower((string) $payment->payment_type) !== $provider) {
            abort(404);
        }

        $offer = $this->offerForPayment($payment);

        $consent = filter_var($request->input('consent'), FILTER_VALIDATE_BOOLEAN);
        if (!$consent) {
            return redirect()->to($this->signedShowUrl($provider, $payment, $request))->withErrors([
                'consent' => 'Подтвердите согласие с условиями оферты перед оплатой.',
            ]);
        }

        return $this->redirectToCheckout($payment, $offer, $provider, $this->signedShowUrl($provider, $payment, $request));
    }

    public function publicShow(Payment $payment)
    {
        $provider = $this->providerFromPayment($payment);
        $offer = $this->offerForPayment($payment);
        $items = $payment->paymentItems()->get(['service_name', 'price']);
        $paid = $this->isPaid($payment, $offer);
        // Ссылка Alif уже лежит в КП, у остальных она создаётся при нажатии «Перейти к оплате».
        $canPay = !$paid && match ($provider) {
            'octo', 'payme', 'click' => $offer !== null,
            'alif' => trim((string) ($offer?->payment_link ?? '')) !== '',
            default => false,
        };

        return view('public.payment-verification', [
            'provider' => $provider,
            'providerLabel' => match ($provider) {
                'alif' => 'Alif',
                'payme' => 'Payme',
                'click' => 'Click',
                'octo' => 'Visa',
                default => 'Счет',
            },
            'payment' => $payment,
            'offer' => $offer,
            'items' => $items,
            'goUrl' => $canPay ? route('site.payment.go', $payment) : null,
            'canPay' => $canPay,
            'paid' => $paid,
        ]);
    }

    public function publicGo(Request $request, Payment $payment)
    {
        $provider = $this->providerFromPayment($payment);
        if (!in_array($provider, ['alif', 'octo', 'payme', 'click'], true)) {
            abort(404);
        }

        $offer = $this->offerForPayment($payment);
        if (!filter_var($request->input('consent'), FILTER_VALIDATE_BOOLEAN)) {
            return redirect()
                ->route('site.payment.show', $payment)
                ->withErrors([
                    'consent' => 'Подтвердите согласие с условиями оферты перед оплатой.',
                ]);
        }

        return $this->redirectToCheckout($payment, $offer, $provider, route('site.payment.show', $payment));
    }

    /**
     * Переход к провайдеру. Рабочую ссылку берём в момент нажатия, а не сохранённую при создании платежа:
     * Octo живёт 15 минут и умирает после отказа банка, Payme и Click принимают только последнее неоплаченное КП.
     * Если выдать её нельзя, возвращаем на страницу с причиной.
     */
    private function redirectToCheckout(Payment $payment, ?CommercialOffer $offer, string $provider, string $backUrl): RedirectResponse
    {
        if ($this->isPaid($payment, $offer)) {
            return redirect()->to($backUrl);
        }

        try {
            // Скидку могла забрать более новая оплата: тогда по этой ссылке платить уже нельзя.
            $offer && app(ClientDiscountService::class)->holdForCheckout($offer, in_array($provider, ['octo', 'alif'], true));
        } catch (CheckoutUnavailableException $e) {
            return redirect()->to($backUrl)->withErrors(['payment' => $e->getMessage()]);
        }

        $checkoutUrl = trim((string) ($offer?->payment_link ?? ''));
        if ($provider !== 'alif' && $offer) {
            try {
                $checkoutUrl = $provider === 'octo'
                    ? app(OctoCheckoutService::class)->urlFor($payment, (string) ($offer->payable_currency ?: $offer->currency))
                    : $this->orderNumberCheckoutUrl($offer, $provider);
            } catch (CheckoutUnavailableException $e) {
                return redirect()->to($backUrl)->withErrors(['payment' => $e->getMessage()]);
            } catch (\Throwable $e) {
                Log::error('Checkout link failed', ['provider' => $provider, 'payment_id' => $payment->id, 'commercial_offer_id' => $offer->id, 'error' => $e->getMessage()]);

                return redirect()->to($backUrl)->withErrors(['payment' => 'Страница оплаты сейчас не открылась. Попробуйте ещё раз через минуту.']);
            }

            if ($checkoutUrl !== (string) $offer->payment_link) {
                CommercialOffer::query()->whereKey($offer->id)->update(['payment_link' => $checkoutUrl]);
            }
        }

        if ($checkoutUrl === '') {
            abort(404, 'Ссылка на оплату не найдена.');
        }

        return redirect()->away($checkoutUrl);
    }

    /** Payme и Click: ссылка на номер организации. Провайдер спишет последнее неоплаченное КП, поэтому сверяем, что это оно. */
    private function orderNumberCheckoutUrl(CommercialOffer $offer, string $provider): string
    {
        $payme = app(PaymeMerchantService::class);
        if (!$payme->acceptsOffer($offer)) {
            throw new CheckoutUnavailableException('Этот счёт уже не действует: есть более новый. Откройте последнюю ссылку на оплату или создайте новую в CRM.');
        }

        $orderNumber = (string) $offer->organization()->value('order_number');
        $tiyin = PaymeMerchantService::toTiyin((string) $offer->payable_total);

        return $provider === 'payme'
            ? $payme->checkoutUrl($orderNumber, $tiyin)
            : app(ClickAdvancedShopService::class)->checkoutUrl($orderNumber, $tiyin);
    }

    private function isPaid(Payment $payment, ?CommercialOffer $offer): bool
    {
        return $payment->paid_at !== null || (string) ($offer?->status ?? '') === 'paid';
    }

    private function providerFromPayment(Payment $payment): string
    {
        return match (strtolower(trim((string) $payment->payment_type))) {
            'alif' => 'alif',
            'payme' => 'payme',
            'click' => 'click',
            'visa', 'octo' => 'octo',
            default => 'invoice',
        };
    }

    private function offerForPayment(Payment $payment): ?CommercialOffer
    {
        return CommercialOffer::query()
            ->with([
                'organization:id,name',
                'partner:id,name',
            ])
            ->where('payment_id', $payment->id)
            ->latest('id')
            ->first();
    }

    private function signedShowUrl(string $provider, Payment $payment, Request $request): string
    {
        $expiresTs = (int) $request->query('expires', 0);
        $expiresAt = $expiresTs > 0 ? Carbon::createFromTimestamp($expiresTs) : now()->addDays(7);

        return URL::temporarySignedRoute('payment.verification.show', $expiresAt, array_filter([
            'provider' => $provider,
            'payment' => $payment->id,
            'return_url' => $this->trustedReturnUrlFromRequest($request),
        ]));
    }

    private function trustedReturnUrlFromRequest(Request $request): ?string
    {
        $url = trim((string)$request->query('return_url', ''));
        if ($url === '') {
            return null;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (!$host) {
            return null;
        }

        $allowedHosts = array_filter([
            parse_url((string)config('app.url'), PHP_URL_HOST),
            parse_url((string)config('partners.url'), PHP_URL_HOST),
            'partners.shamcrm.com',
        ]);

        return in_array($host, $allowedHosts, true) ? $url : null;
    }
}
