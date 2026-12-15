<?php

namespace App\Services\Portal;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Provisioning API (контракт 2) для двух приложений портала: billing (админка биллинга) и partners
 * (админка кабинета партнёров — учётные записи там те же, что в биллинге).
 *
 * Только сотрудники shamCRM: роль биллинга admin. Партнёров (role = partner), их менеджеров (role = manager)
 * и прочих портал не создаёт, не привязывает и не меняет — email такого пользователя даёт email_conflict.
 *
 * portal_uuid — users.portal_uuid (sub в id_token). Доступ по приложению — users.portal_{app}_active:
 * null — портал им не управляет, true — выдан, false — отозван.
 */
final class PortalUsers
{
    public const APPS = ['billing', 'partners'];

    public const ROLE = 'admin';

    /** @var array<string, array{name: string, description: string}> */
    private const ROLES = [
        'billing' => [
            'name' => 'Администратор биллинга',
            'description' => 'Сотрудник shamCRM: админка биллинга — клиенты, организации, оплаты, тарифы, партнёры, отчёты',
        ],
        'partners' => [
            'name' => 'Администратор партнёрской программы',
            'description' => 'Сотрудник shamCRM: админка кабинета партнёров — заявки и партнёры, уровни, договоры, академия, светофор',
        ],
    ];

    /**
     * @return list<array{key: string, name: string, description: string}>
     */
    public static function roles(string $app): array
    {
        return [['key' => self::ROLE] + self::ROLES[$app]];
    }

    public static function find(string $portalUuid): ?User
    {
        return User::query()->where('portal_uuid', $portalUuid)->first();
    }

    /**
     * Создать или обновить сотрудника и выдать (active=true) или отозвать (active=false) доступ к приложению.
     * Идемпотентно.
     *
     * @param  array{email: string, name: string, role: string, active: bool}  $data
     *
     * @throws PortalApiException
     */
    public static function upsert(string $app, string $portalUuid, array $data, ?string $actor = null): User
    {
        $email = Str::lower(trim($data['email']));
        if ($data['role'] !== self::ROLE) {
            throw new PortalApiException('role_not_found', 'Нет такой роли: '.$data['role'], 404);
        }

        return DB::transaction(function () use ($app, $portalUuid, $data, $email, $actor) {
            $user = User::query()->where('portal_uuid', $portalUuid)->lockForUpdate()->first();
            if ($user === null) {
                $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->lockForUpdate()->first();
                if ($user !== null && $user->portal_uuid !== null && $user->portal_uuid !== $portalUuid) {
                    throw new PortalApiException('email_conflict', 'Email уже привязан к другому сотруднику портала', 422);
                }
            }
            if ($user !== null && ! self::isStaff($user)) {
                // Партнёр, менеджер партнёра или клиент: портал ими не управляет.
                throw new PortalApiException('email_conflict', 'Этот email у учётной записи партнёра или клиента, а не сотрудника shamCRM', 422);
            }
            if ($user !== null && User::query()->whereRaw('LOWER(email) = ?', [$email])->whereKeyNot($user->id)->exists()) {
                throw new PortalApiException('email_conflict', 'Этот email занят другим пользователем биллинга', 422);
            }

            $isNew = $user === null;
            $old = $isNew ? [] : self::snapshot($user);
            $user ??= new User;

            $user->forceFill([
                'name' => Str::limit(trim($data['name']), 255, ''),
                'email' => $email,
                'portal_uuid' => $portalUuid,
                self::flag($app) => $data['active'],
            ]);
            if ($isNew) {
                $user->forceFill([
                    'role' => self::ROLE,
                    'login' => self::freeLogin($email),
                    // Пароль никто не знает: вход только через портал.
                    'password' => Str::random(64),
                ]);
            }
            $user->save();

            if (! $data['active']) {
                self::closeAccess($app, $user);
            }

            $new = self::snapshot($user);
            if ($isNew || $old !== $new) {
                self::audit($isNew ? 'user_created' : 'user_updated', $app, $user, $actor, ['old' => $old, 'new' => $new]);
            }

            return $user;
        });
    }

    /**
     * Отозвать доступ к приложению (не удалять) и закрыть сессии и токены. Идемпотентно: неизвестный uuid — не ошибка.
     */
    public static function deactivate(string $app, string $portalUuid, ?string $actor = null): ?User
    {
        return DB::transaction(function () use ($app, $portalUuid, $actor) {
            $user = User::query()->where('portal_uuid', $portalUuid)->lockForUpdate()->first();
            if ($user === null) {
                return null;
            }

            $was = $user->getAttribute(self::flag($app));
            $user->forceFill([self::flag($app) => false])->save();
            $closed = self::closeAccess($app, $user);

            if ($was !== false || $closed > 0) {
                self::audit('user_deactivated', $app, $user, $actor, ['was_active' => $was, 'closed' => $closed]);
            }

            return $user;
        });
    }

    /**
     * @return array{id: int, portal_uuid: string|null, email: string, name: string, role: string, active: bool}
     */
    public static function payload(string $app, User $user): array
    {
        return [
            'id' => (int) $user->id,
            'portal_uuid' => $user->portal_uuid,
            'email' => (string) $user->email,
            'name' => (string) $user->name,
            'role' => (string) $user->role,
            'active' => $user->getAttribute(self::flag($app)) === true,
        ];
    }

    public static function flag(string $app): string
    {
        return 'portal_'.$app.'_active';
    }

    public static function isStaff(User $user): bool
    {
        return mb_strtolower(trim((string) $user->role)) === self::ROLE;
    }

    public static function audit(string $action, string $app, ?User $user, ?string $actor, array $context = []): void
    {
        Log::channel('portal')->info('portal.'.$action, array_merge([
            'app' => $app,
            'user_id' => $user?->id,
            'portal_uuid' => $user?->portal_uuid,
            'actor' => $actor !== null && $actor !== '' ? Str::limit($actor, 255, '') : null,
        ], $context));
    }

    /**
     * Закрыть доступ к приложению.
     *  - billing: сессии админки через портал, «запомнить меня»; вход паролем закрывает portal_billing_active=false.
     *  - partners: токены API биллинга этого сотрудника (ими работает кабинет партнёров — его сессии получат 401
     *    и выйдут). Если доступ к кабинету не выдан, токены удаляются и при отзыве биллинга: больше их некому использовать.
     */
    private static function closeAccess(string $app, User $user): int
    {
        $closed = 0;
        if ($app === 'billing') {
            $closed += PortalSessions::revokeUser($user);
            if ($user->portal_partners_active !== true) {
                $closed += $user->tokens()->delete();
            }
        } else {
            $closed += $user->tokens()->delete();
        }

        return $closed;
    }

    private static function freeLogin(string $email): string
    {
        $login = Str::limit($email, 255, '');
        $n = 1;
        while (User::query()->where('login', $login)->exists()) {
            $login = Str::limit($email, 250, '').'-'.(++$n);
        }

        return $login;
    }

    /**
     * @return array<string, mixed>
     */
    private static function snapshot(User $user): array
    {
        return [
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'portal_uuid' => $user->portal_uuid,
            'portal_billing_active' => $user->portal_billing_active,
            'portal_partners_active' => $user->portal_partners_active,
        ];
    }
}
