<?php

namespace App\Services\Referrals;

use App\Enums\PaymentType;
use App\Jobs\ActivationJob;
use App\Models\Client;
use App\Models\ClientBalance;
use App\Models\CommercialOffer;
use App\Models\CommercialOfferStatus;
use App\Models\ConnectedClientServices;
use App\Models\Organization;
use App\Models\OrganizationConnectionStatus;
use App\Models\Referral;
use App\Support\RegistryDateTimeResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * «Пригласи друга».
 *
 * 1. Клиент создаёт приглашение (данные друга). Источник вызова не важен: CRM, сайт, админка.
 * 2. Когда друг впервые оплачивает КП на подключение, приглашение находится по почте
 *    друга и переходит в friend_paid.
 * 3. Приглашающему (его первой организации) на баланс зачисляется месячная сумма его
 *    действующих услуг. Закрытие дня списывает её по дням, то есть подключение
 *    продлевается примерно на месяц.
 */
class ReferralService
{
    /** Причина в реестре подключений при переподключении за счёт бонуса. */
    public const CONNECTION_REASON = 'referral_bonus';

    public function resolveInviter(?int $clientId, ?string $subDomain): Client
    {
        $query = Client::query();

        if (!empty($clientId)) {
            $query->where('id', $clientId);
        } elseif (trim((string) $subDomain) !== '') {
            $query->where('sub_domain', trim((string) $subDomain));
        } else {
            throw ValidationException::withMessages(['client_id' => 'Укажите client_id или sub_domain приглашающего.']);
        }

        $client = $query->first();
        if (!$client) {
            throw ValidationException::withMessages(['client_id' => 'Приглашающий клиент не найден.']);
        }

        return $client;
    }

    public function create(Client $inviter, array $data, ?string $source = null): Referral
    {
        $email = Referral::normalizeEmail($data['friend_email'] ?? '');

        $ownEmails = collect([$inviter->email])
            ->merge($inviter->organizations()->pluck('email'))
            ->map(fn ($value) => Referral::normalizeEmail($value))
            ->filter()
            ->all();

        if (in_array($email, $ownEmails, true)) {
            throw ValidationException::withMessages(['friend_email' => 'Нельзя пригласить самого себя.']);
        }

        if (Referral::query()->where('friend_email', $email)->exists()) {
            throw ValidationException::withMessages(['friend_email' => 'Этого человека уже пригласили.']);
        }

        // Действующего (не демо) клиента приглашать бессмысленно: он уже платит.
        $alreadyClient = Client::query()
            ->whereRaw('LOWER(TRIM(email)) = ?', [$email])
            ->where(fn ($q) => $q->whereNull('is_demo')->orWhere('is_demo', false))
            ->exists();
        if ($alreadyClient) {
            throw ValidationException::withMessages(['friend_email' => 'Этот человек уже является клиентом shamCRM.']);
        }

        $phone = preg_replace('/\D+/', '', (string) ($data['friend_phone'] ?? ''));

        return Referral::query()->create([
            'inviter_client_id' => (int) $inviter->id,
            'inviter_organization_id' => $this->firstOrganizationId($inviter),
            'friend_name' => trim((string) $data['friend_name']),
            'friend_email' => $email,
            'friend_phone' => $phone !== '' ? $phone : null,
            'friend_company' => $data['friend_company'] ?? null,
            'comment' => $data['comment'] ?? null,
            'status' => Referral::STATUS_INVITED,
            'source' => $source,
        ]);
    }

    public function listFor(Client $inviter): Collection
    {
        return Referral::query()
            ->with('rewardCurrency:id,name,symbol_code')
            ->where('inviter_client_id', (int) $inviter->id)
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Вызывается из обработчика оплаты КП. Ошибки не пробрасывает:
     * бонус не должен ломать саму оплату.
     */
    public function handleOfferPaid(CommercialOffer $offer, CommercialOfferStatus $status): void
    {
        try {
            $this->registerFriendPayment($offer, $status);
        } catch (\Throwable $e) {
            Log::error('ReferralService: не удалось обработать оплату друга', [
                'commercial_offer_id' => $offer->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function registerFriendPayment(CommercialOffer $offer, CommercialOfferStatus $status): void
    {
        if ((string) $status->status !== 'paid') {
            return;
        }

        if ((string) ($offer->request_type ?: 'connection') !== 'connection') {
            return;
        }

        $organization = Organization::query()->with('client')->find((int) $offer->organization_id);
        $client = $organization?->client;
        if (!$client) {
            return;
        }

        $emails = collect([$client->email, $organization->email])
            ->map(fn ($value) => Referral::normalizeEmail($value))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($emails)) {
            return;
        }

        $paidAt = RegistryDateTimeResolver::resolve($offer, $status);

        $referral = DB::transaction(function () use ($emails, $client, $offer, $paidAt): ?Referral {
            $referral = Referral::query()
                ->whereIn('friend_email', $emails)
                ->where('status', Referral::STATUS_INVITED)
                ->where('created_at', '<=', $paidAt)
                ->where('inviter_client_id', '!=', (int) $client->id)
                ->lockForUpdate()
                ->first();

            if (!$referral) {
                return null;
            }

            $referral->update([
                'status' => Referral::STATUS_FRIEND_PAID,
                'friend_client_id' => (int) $client->id,
                'friend_commercial_offer_id' => (int) $offer->id,
                'friend_paid_at' => $paidAt,
            ]);

            return $referral;
        });

        if ($referral) {
            $this->reward($referral);
        }
    }

    /**
     * Зачисляет бонус приглашающему. Если у его организации сейчас нет платных
     * услуг (не из чего считать месяц), приглашение остаётся в friend_paid,
     * и ночная команда app:referrals-reward-pending попробует позже.
     */
    public function reward(Referral $referral): bool
    {
        $result = DB::transaction(function () use ($referral): ?array {
            /** @var Referral|null $locked */
            $locked = Referral::query()->lockForUpdate()->find($referral->id);
            if (!$locked || $locked->status !== Referral::STATUS_FRIEND_PAID) {
                return null;
            }

            $organization = $this->rewardOrganization($locked);
            if (!$organization) {
                return null;
            }

            $now = now();
            $monthly = $this->monthlyAmount((int) $organization->id, $now);
            if ($monthly === null) {
                return null;
            }

            // Закрытие дня считает баланс на 23:30. Бонус, пришедший позже, датируем
            // 23:30, иначе в 23:50 организацию отключат при уже зачисленном бонусе.
            $closingTime = $now->copy()->setTime(23, 30, 0);
            $balanceDate = $now->greaterThan($closingTime) ? $closingTime : $now;

            $balance = ClientBalance::query()->create([
                'date' => $balanceDate,
                'organization_id' => (int) $organization->id,
                'sum' => $monthly['sum'],
                'currency_id' => $monthly['currency_id'],
                'type' => 'income',
                'source' => PaymentType::REFERRAL,
            ]);

            $locked->update([
                'status' => Referral::STATUS_REWARDED,
                'inviter_organization_id' => (int) $organization->id,
                'client_balance_id' => (int) $balance->id,
                'reward_sum' => $monthly['sum'],
                'reward_currency_id' => $monthly['currency_id'],
                'rewarded_at' => $now,
            ]);

            $reconnect = $this->registerReconnectIfNeeded($organization, $now);

            return ['organization' => $organization, 'reconnect' => $reconnect];
        });

        if ($result === null) {
            return false;
        }

        if ($result['reconnect']) {
            $organization = $result['organization'];
            $subDomain = trim((string) ($organization->client?->sub_domain ?? ''));
            if ($subDomain !== '') {
                ActivationJob::dispatch([(int) $organization->id], $subDomain, true)->afterCommit();
            }
        }

        return true;
    }

    /** Повторная попытка для тех, кому не смогли начислить сразу. */
    public function rewardPending(): int
    {
        $count = 0;

        Referral::query()
            ->where('status', Referral::STATUS_FRIEND_PAID)
            ->orderBy('id')
            ->each(function (Referral $referral) use (&$count): void {
                try {
                    if ($this->reward($referral)) {
                        $count++;
                    }
                } catch (\Throwable $e) {
                    Log::error('ReferralService: не удалось начислить бонус', [
                        'referral_id' => $referral->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            });

        return $count;
    }

    private function rewardOrganization(Referral $referral): ?Organization
    {
        $organizationId = $referral->inviter_organization_id
            ?: $this->firstOrganizationId(Client::query()->find($referral->inviter_client_id));

        return $organizationId
            ? Organization::query()->with('client:id,sub_domain')->find($organizationId)
            : null;
    }

    private function firstOrganizationId(?Client $client): ?int
    {
        if (!$client) {
            return null;
        }

        $id = $client->organizations()->orderBy('id')->value('id');

        return $id ? (int) $id : null;
    }

    /**
     * Месячная сумма действующих услуг организации — те же правила, что в закрытии
     * дня: без внешних и разовых тарифов, одна валюта. Валюта берётся из услуг,
     * без подстановки по умолчанию; если её нет — null.
     *
     * @return array{sum: float, currency_id: int}|null
     */
    private function monthlyAmount(int $organizationId, Carbon $date): ?array
    {
        $services = ConnectedClientServices::query()
            ->with('tariff:id,is_external,is_one_time')
            ->where('client_id', $organizationId)
            ->whereDate('date', '<=', $date->toDateString())
            ->where(function ($q) use ($date) {
                $q->whereNull('deactivated_at')
                    ->orWhereDate('deactivated_at', '>=', $date->toDateString());
            })
            ->get(['id', 'tariff_id', 'service_total_amount', 'offer_currency_id', 'payable_currency_id'])
            ->filter(fn (ConnectedClientServices $service): bool =>
                !(bool) ($service->tariff?->is_external ?? false)
                && !(bool) ($service->tariff?->is_one_time ?? false)
                && (float) $service->service_total_amount > 0
            )
            ->values();

        if ($services->isEmpty()) {
            return null;
        }

        $currencyOf = fn (ConnectedClientServices $service): int =>
            (int) ($service->offer_currency_id ?: $service->payable_currency_id ?: 0);

        $currencyId = $currencyOf($services->first());
        if ($currencyId <= 0) {
            return null;
        }

        $sum = 0.0;
        foreach ($services as $service) {
            if ($currencyOf($service) === $currencyId) {
                $sum += round((float) $service->service_total_amount, 4);
            }
        }

        $sum = round($sum, 4);
        if ($sum <= 0) {
            return null;
        }

        return ['sum' => $sum, 'currency_id' => $currencyId];
    }

    /**
     * Если организацию отключили за нехватку баланса, после бонуса подключаем
     * обратно. Отключения по другим причинам (вручную, истёк период) не трогаем.
     */
    private function registerReconnectIfNeeded(Organization $organization, Carbon $now): bool
    {
        $latest = OrganizationConnectionStatus::query()
            ->where('organization_id', (int) $organization->id)
            ->where('status_date', '<=', $now)
            ->orderByDesc('status_date')
            ->orderByDesc('id')
            ->first();

        if (!$latest || $latest->status !== 'disconnected' || $latest->reason !== 'insufficient_balance') {
            return false;
        }

        OrganizationConnectionStatus::query()->create([
            'organization_id' => (int) $organization->id,
            'status' => 'connected',
            'status_date' => $now,
            'commercial_offer_id' => null,
            'day_closing_id' => null,
            'author_id' => null,
            'reason' => self::CONNECTION_REASON,
        ]);

        $organization->update(['has_access' => true]);

        return true;
    }
}
