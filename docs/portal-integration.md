# Биллинг и кабинет партнёров ↔ портал сотрудников (T20)

Общий контракт — `_plan/tasks/SSO-00-spec.md`. Здесь — как это устроено в биллинге и кабинете партнёров (partners.shamcrm.com).

**Только сотрудники shamCRM** — пользователи биллинга с `role = admin`. Партнёры (`partner`), их менеджеры (`manager`) и клиенты
портал не видят: provisioning их не создаёт, не привязывает и не меняет, вход у них как раньше. Вход паролем у сотрудников
пока работает параллельно с SSO (отключение — T22).

Всё выключено по умолчанию: без переменных ниже биллинг и кабинет работают как раньше.

## Что где

| Что | Где |
|---|---|
| Provisioning API приложения `billing` | биллинг, `/api/portal/v1/{roles,users/{portal_uuid}}`, Bearer `PORTAL_SERVICE_TOKEN` |
| Provisioning API приложения `partners` | **тоже биллинг** (учётки кабинета — пользователи биллинга), `/api/portal/partners/v1/...`, Bearer `PORTAL_PARTNERS_SERVICE_TOKEN` |
| Вход в админку биллинга через портал | биллинг, `/auth/portal/redirect`, `/auth/portal/callback` (OIDC + PKCE, `max_age=3600`, проверка `auth_time`) |
| Вход в админку кабинета через портал | кабинет, `/auth/portal/redirect`, `/auth/portal/callback`; токен API выдаёт биллинг: `POST /api/portal/partners/sso-session` |
| Back-channel logout | биллинг `POST /api/auth/portal/backchannel-logout`, кабинет `POST /api/auth/portal/backchannel-logout` |
| Журнал | `storage/logs/portal-*.log` (канал `portal`) в обоих: provisioning с `X-Portal-Actor`, входы, отказы, back-channel |

## Модель (биллинг)

- `users.portal_uuid` — сотрудник портала (`sub` в id_token). Вход через портал ищет пользователя **только** по нему.
- `users.portal_billing_active`, `users.portal_partners_active` — доступ, выданный порталом: `null` — портал не управляет
  (как раньше), `true` — выдан, `false` — отозван.
- `portal_sessions` — сессии админки биллинга, открытые через портал (`sid` → id сессии). В кабинете — своя такая же таблица.

## Provisioning

- `GET /roles` → одна роль `admin` («Администратор биллинга» / «Администратор партнёрской программы»).
- `PUT /users/{uuid}` `{email, name, role: "admin", active}` → `{id, portal_uuid, role}`. Поиск по `portal_uuid`, затем по email
  (без учёта регистра). Найденному админу привязывается `portal_uuid`, логин и пароль не меняются. Email партнёра, менеджера
  или клиента → `422 email_conflict`. Новый сотрудник: `role=admin`, логин = email, случайный пароль (никто не знает).
- `DELETE /users/{uuid}` — отзыв доступа к приложению (пользователь не удаляется), идемпотентно:
  - `billing`: `portal_billing_active=false` — вход паролем и через портал закрыт, открытые сессии (и по паролю) закрываются на
    следующем запросе (`EnsurePortalAccess`), сессии через портал удаляются сразу, `remember_token` меняется. Токены API
    удаляются, если доступа к кабинету у сотрудника нет;
  - `partners`: `portal_partners_active=false` — все токены API сотрудника удаляются (сессии кабинета получают 401 и выходят),
    `/api/login` для него закрыт (его вызывает только кабинет).
- `GET /users/{uuid}` → `{id, portal_uuid, email, name, role, active}`.
- Ошибки `{error, message}`: `role_not_found` 404, `invalid_portal_uuid`/`validation_failed`/`email_conflict` 422, `user_not_found` 404.

NB: админка кабинета работает с биллингом токеном API админа, поэтому доступ к кабинету фактически включает API биллинга
с правами админа. Так было и до портала.

## Вход в кабинет через портал

1. Кабинет: OIDC с порталом (`client_id=partners`), проверка id_token (подпись по JWKS, `iss`, `aud`, `exp`, `nonce`).
2. Кабинет → биллинг `POST /api/portal/partners/sso-session` (`X-Partners-Token`) `{id_token, nonce}`. Биллинг сам проверяет
   id_token (aud = `PORTAL_PARTNERS_CLIENT_ID`), один id_token — один вход, сотрудник по `portal_uuid`, `role=admin`,
   `portal_partners_active=true` → токен API `portal-partners` и пользователь, как у `/api/login`.
3. Кабинет открывает обычную сессию (только админ) → админка (`/admin`).

## Переменные

Биллинг:

| Переменная | Что |
|---|---|
| `PORTAL_URL` / `PORTAL_ISSUER` | портал, по умолчанию `https://portal.shamcrm.com` |
| `PORTAL_SERVICE_TOKEN` | provisioning `billing` (= `provisioning_token` приложения billing в портале) |
| `PORTAL_PARTNERS_SERVICE_TOKEN` | provisioning `partners` (= `provisioning_token` приложения partners) |
| `PORTAL_ALLOWED_IPS` | по желанию, allowlist IP портала |
| `PORTAL_SSO_ENABLED`, `PORTAL_OIDC_CLIENT_SECRET` | вход в биллинг через портал (`client_id` `billing`) |
| `PORTAL_OIDC_MAX_AGE` | step-up, по умолчанию 3600 |
| `PORTAL_PARTNERS_SSO_ENABLED` | разрешить кабинету обмен id_token на токен API (`PORTAL_PARTNERS_CLIENT_ID`, по умолчанию `partners`) |

Кабинет: `PORTAL_URL`, `PORTAL_SSO_ENABLED`, `PORTAL_OIDC_CLIENT_ID` (`partners`), `PORTAL_OIDC_CLIENT_SECRET`. Токен к биллингу — уже
существующий `BILLING_PORTAL_TOKEN`.

## Реестр портала

| | billing | partners |
|---|---|---|
| `client_id` | `billing` | `partners` |
| Плитка | `https://billing-back.shamcrm.com/auth/portal/redirect` | `https://partners.shamcrm.com/auth/portal/redirect` |
| Redirect URI | `https://billing-back.shamcrm.com/auth/portal/callback` | `https://partners.shamcrm.com/auth/portal/callback` |
| Back-channel | `https://billing-back.shamcrm.com/api/auth/portal/backchannel-logout` | `https://partners.shamcrm.com/api/auth/portal/backchannel-logout` |
| Provisioning | `https://billing-back.shamcrm.com/api/portal/v1` | `https://billing-back.shamcrm.com/api/portal/partners/v1` |

Секреты — на сервере, не печатая: `portal:app-credentials billing --secret --token --stdout` → `.env` биллинга;
`portal:app-credentials partners --secret --stdout` → `.env` кабинета; `portal:app-credentials partners --token
--token-var=PORTAL_PARTNERS_SERVICE_TOKEN --stdout` → `.env` биллинга.

## Проверка

`tests/Unit/PortalIntegrationTest.php` (биллинг), `tests/Unit/PortalSsoTest.php` (кабинет): портал подменён `Http::fake`,
RSA-ключи — в тесте (`tests/Support/FakePortal.php`), БД — sqlite в памяти.
