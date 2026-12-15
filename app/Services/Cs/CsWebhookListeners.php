<?php

namespace App\Services\Cs;

use App\Models\Client;
use App\Models\ClientBalance;
use App\Models\CommercialOfferStatus;
use App\Models\ConnectedClientServices;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\OrganizationConnectionStatus;
use Illuminate\Support\Facades\Log;

/**
 * Где случаются события для CS. Вместо правок в каждом месте оплаты слушаем модели:
 *  - Invoice.status -> success                      => invoice.paid (+ subscription.updated)
 *  - ClientBalance 'income' (Payme, Click, оплата КП, ручное поступление, реферальный бонус)
 *                                                    => subscription.updated
 *  - OrganizationConnectionStatus (закрытие дня отключает, оплата подключает) => subscription.updated
 *  - ConnectedClientServices (смена тарифа, лицензий, услуг) => subscription.updated
 *  - CommercialOfferStatus paid у подключения доп. услуг из CS => service_connection.paid
 *  - Client: создание, смена полей, деактивация, удаление => client.created/updated/deactivated
 * Всё идёт через CsWebhookDispatcher; при пустом CS_WEBHOOK_URL слушатели ничего не делают.
 */
class CsWebhookListeners
{
    /** Поля клиента, смена которых означает client.updated (last_activity и баланс сюда не входят). */
    private const CLIENT_FIELDS = ['name', 'sub_domain', 'phone', 'email', 'contact_person', 'partner_id', 'manager_id', 'is_demo', 'is_active', 'country_id', 'nfr'];

    private const SERVICE_FIELDS = ['tariff_id', 'quantity', 'status', 'deactivated_at', 'service_total_amount', 'date'];

    public static function register(): void
    {
        Client::created(fn (Client $c) => self::safely(fn () => self::clientEvent(CsWebhookDispatcher::CLIENT_CREATED, $c)));

        Client::updated(function (Client $c) {
            self::safely(function () use ($c) {
                if ($c->wasChanged('is_active') && !$c->is_active) {
                    self::clientEvent(CsWebhookDispatcher::CLIENT_DEACTIVATED, $c);

                    return;
                }
                if ($c->wasChanged(self::CLIENT_FIELDS)) {
                    self::clientEvent(CsWebhookDispatcher::CLIENT_UPDATED, $c);
                }
                if ($c->wasChanged('tariff_id')) {
                    self::subscription($c);
                }
            });
        });

        Client::deleted(fn (Client $c) => self::safely(function () use ($c) {
            if (!CsWebhookDispatcher::enabled()) {
                return;
            }
            app(CsWebhookDispatcher::class)->dispatch(CsWebhookDispatcher::CLIENT_DEACTIVATED, (int) $c->id, [
                'deleted' => true,
                'sub_domain' => $c->sub_domain,
            ]);
        }));

        Invoice::updated(function (Invoice $i) {
            self::safely(function () use ($i) {
                if (!CsWebhookDispatcher::enabled() || !$i->wasChanged('status')) {
                    return;
                }
                $status = $i->status instanceof \BackedEnum ? $i->status->value : (string) $i->status;
                if ($status !== 'success') {
                    return;
                }
                $clientId = self::clientIdOfOrganization((int) $i->organization_id);
                if (!$clientId) {
                    return;
                }
                app(CsWebhookDispatcher::class)->dispatch(CsWebhookDispatcher::INVOICE_PAID, $clientId, ['invoice_id' => (int) $i->id]);
                self::subscription($clientId);
            });
        });

        // Оплата КП, выставленного для счёта CS (Payme, Click, подтверждение вручную): счёт становится оплаченным,
        // дальше срабатывает Invoice::updated (invoice.paid) и ClientBalance (subscription.updated).
        CommercialOfferStatus::created(function (CommercialOfferStatus $s) {
            self::safely(function () use ($s) {
                if ($s->status !== 'paid') {
                    return;
                }
                self::serviceConnectionPaid((int) $s->commercial_offer_id);
                $invoiceId = app(CsRenewalRequestStore::class)->invoiceIdByOffer((int) $s->commercial_offer_id);
                $invoice = $invoiceId ? Invoice::query()->find($invoiceId) : null;
                if ($invoice && (string) $invoice->status !== 'success') {
                    $invoice->status = 'success';
                    $invoice->save();
                }
            });
        });

        ClientBalance::created(function (ClientBalance $b) {
            self::safely(function () use ($b) {
                if ($b->type === 'income') {
                    self::subscriptionForOrganization((int) $b->organization_id);
                }
            });
        });

        OrganizationConnectionStatus::created(fn (OrganizationConnectionStatus $s) => self::safely(
            fn () => self::subscriptionForOrganization((int) $s->organization_id)
        ));

        ConnectedClientServices::created(fn (ConnectedClientServices $s) => self::safely(
            fn () => self::subscriptionForOrganization((int) $s->client_id) // client_id тут = id организации
        ));
        ConnectedClientServices::updated(function (ConnectedClientServices $s) {
            self::safely(function () use ($s) {
                if ($s->wasChanged(self::SERVICE_FIELDS)) {
                    self::subscriptionForOrganization((int) $s->client_id);
                }
            });
        });
    }

    /** Оплачено подключение доп. услуг, созданное через CS: service_connection.paid. */
    private static function serviceConnectionPaid(int $offerId): void
    {
        if (!CsWebhookDispatcher::enabled()) {
            return;
        }
        $row = app(CsServiceConnectionStore::class)->byOffer($offerId);
        if ($row) {
            app(CsWebhookDispatcher::class)->dispatch(CsWebhookDispatcher::SERVICE_CONNECTION_PAID, (int) $row->client_id, ['connection_id' => $offerId]);
        }
    }

    private static function clientEvent(string $event, Client $client): void
    {
        app(CsWebhookDispatcher::class)->dispatch($event, (int) $client->id);
    }

    private static function subscriptionForOrganization(int $organizationId): void
    {
        if (!CsWebhookDispatcher::enabled()) {
            return;
        }
        if ($clientId = self::clientIdOfOrganization($organizationId)) {
            self::subscription($clientId);
        }
    }

    private static function subscription(int|Client $client): void
    {
        app(CsWebhookDispatcher::class)->dispatch(
            CsWebhookDispatcher::SUBSCRIPTION_UPDATED,
            $client instanceof Client ? (int) $client->id : $client,
        );
    }

    private static function clientIdOfOrganization(int $organizationId): ?int
    {
        $clientId = Organization::query()->whereKey($organizationId)->value('client_id');

        return $clientId ? (int) $clientId : null;
    }

    private static function safely(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            Log::error('CsWebhookListeners: ' . $e->getMessage());
        }
    }
}
