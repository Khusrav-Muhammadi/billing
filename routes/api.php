<?php

use App\Http\Controllers\API\AiSubscriptionController;
use App\Http\Controllers\API\CommercialOfferController;
use App\Http\Controllers\API\CommercialFooferController;
use App\Http\Controllers\API\ImplementationCatalogController;
use App\Http\Controllers\API\SiteApplicationController;
use App\Http\Controllers\API\V2\DemoRequestController;
use App\Http\Controllers\ProfileController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/


// PDF КП: раньше открыты всем. Теперь только бэкенды (CRM — /api/billing/generate-offer у тенанта,
// партнёрский портал) с сервисным токеном и X-Offer-Actor; лимит 10/мин на actor, журнал
// storage/logs/commercial-offers-*.log (кто, для кого, сумма).
Route::post('getCommercialOfferPdf', [CommercialOfferController::class, 'generate'])->middleware('offer.caller');
Route::post('generateOffer', [CommercialOfferController::class, 'generateOffer'])->middleware('offer.caller');
// GET simple (отладочный PDF с тестовыми данными) удалён: открыт всем, вызывающих нет.

Route::get('email/verify', [SiteApplicationController::class, 'verifyEmail']);
Route::get('partners/email/verify', [SiteApplicationController::class, 'verifyPartnerEmail']);
// Баланс запрашивает CRM (BalanceController) — только с сервисным токеном.
Route::get('clients-balance', [\App\Http\Controllers\ClientController::class, 'getBalance'])->middleware('crm.token');
// GET createInvoice удалён: метода ClientController::createInvoice нет, вызывающих нет.
Route::get('implementation-catalog', [ImplementationCatalogController::class, 'index']);
Route::middleware('auth.basic')->group(function () {
});


// Смену поддомена присылает CRM (TenantSubdomainChangeService). Раньше роут был открыт всем.
Route::post('clients/change-sub-domain', [\App\Http\Controllers\API\ClientController::class, 'changeSubdomain'])->middleware('crm.token');

/*
 * Под auth:sanctum входят и админы (role = admin), и партнёры с менеджерами: токен выдаёт /api/login.
 * - role:admin — деньги, активация, пакеты, доступы, заведение клиентов и организаций, сводки по всем;
 * - partner.approved + проверка владельца в контроллере (App\Support\ClientAccess) — данные партнёра;
 * - без отметки — справочники и своё (профиль, свои заявки, своя сводка).
 * Раньше любой вошедший партнёр мог, например, пополнить баланс любого клиента (create-transaction).
 */
Route::middleware('auth:sanctum')->group(function () {

    Route::post('commercial-foofers/payment', [\App\Http\Controllers\ClientPaymentController::class, 'store']);

    Route::get('clients', [\App\Http\Controllers\API\ClientController::class, 'index'])->middleware('partner.approved');
    Route::get('clients/nfr', [\App\Http\Controllers\API\ClientController::class, 'getNfr'])->middleware('partner.approved');
    Route::post('clients/store', [\App\Http\Controllers\API\ClientController::class, 'store'])->middleware('role:admin');
    Route::get('partners', [\App\Http\Controllers\API\ClientController::class, 'getPartners'])->middleware('role:admin');
    Route::get('countries', [\App\Http\Controllers\API\ClientController::class, 'getCountries']);
    Route::get('currencies', [\App\Http\Controllers\API\ClientController::class, 'getCurrencies']);
    Route::get('tariffs', [\App\Http\Controllers\API\ClientController::class, 'getTariffs']);
    Route::get('businessType', [\App\Http\Controllers\API\ClientController::class, 'getBusinessTypes']);
    Route::get('sale', [\App\Http\Controllers\API\ClientController::class, 'sale']);
    Route::get('clients/{client}', [\App\Http\Controllers\API\ClientController::class, 'show'])->middleware('partner.approved');
    // Правка клиента меняет тариф в CRM, скидку и признак демо — только админ.
    Route::patch('clients/{client}', [\App\Http\Controllers\API\ClientController::class, 'update'])->middleware('role:admin');
    Route::post('clients/activation/{client}', [\App\Http\Controllers\API\ClientController::class, 'activation'])->middleware('role:admin');
    Route::post('clients/create-transaction/{id}', [\App\Http\Controllers\API\ClientController::class, 'createTransaction'])->middleware('role:admin');
    Route::get('clients/getOrganizations/{client}', [\App\Http\Controllers\API\ClientController::class, 'getOrganizations'])->middleware('partner.approved');
    Route::get('clients/getTransactions/{client}', [\App\Http\Controllers\API\ClientController::class, 'getTransactions'])->middleware('partner.approved');
    Route::get('clients/getHistory/{client}', [\App\Http\Controllers\API\ClientController::class, 'getHistory'])->middleware('partner.approved');

    Route::post('organizations/access/{organization}', [\App\Http\Controllers\API\OrganizationController::class, 'access'])->middleware('role:admin');
    Route::get('organizations-v2', [\App\Http\Controllers\API\OrganizationController::class, 'indexV2'])->middleware('partner.approved');
    Route::get('organizations-active-v2', [\App\Http\Controllers\API\OrganizationController::class, 'active'])->middleware('partner.approved');
    Route::get('organizations-inActive-v2', [\App\Http\Controllers\API\OrganizationController::class, 'inActive'])->middleware('partner.approved');
    Route::get('organizations-nfr-v2', [\App\Http\Controllers\API\OrganizationController::class, 'nfr'])->middleware('partner.approved');
    Route::get('organizations-demo-v2', [\App\Http\Controllers\API\OrganizationController::class, 'demo'])->middleware('partner.approved');
    // «Взять клиента» из списка демо: закрепляет клиента за вошедшим, поэтому только партнёр.
    Route::post('organizations-v2/{organization}/become-partner', [\App\Http\Controllers\API\OrganizationController::class, 'becomePartner'])->middleware(['role:partner', 'partner.approved']);
    Route::get('organizations-v2/{organization}', [\App\Http\Controllers\API\OrganizationController::class, 'showV2'])->middleware('partner.approved');
    // show и update — своя организация (проверка в контроллере), destroy — только админ (там же).
    Route::apiResource('organizations', \App\Http\Controllers\API\OrganizationController::class)->except(['store'])->middleware('partner.approved');
    // Заведение организации создаёт списания и организацию в CRM — только админ.
    Route::post('organizations/{client}', [\App\Http\Controllers\API\OrganizationController::class, 'store'])->middleware('role:admin');
    Route::post('organizations/addPack/{id}', [\App\Http\Controllers\API\OrganizationController::class, 'addPack'])->middleware('role:admin');
    Route::delete('organizations/delete-pack/{id}', [\App\Http\Controllers\API\OrganizationController::class, 'deletePack'])->middleware('role:admin');

    Route::get('partner-request', [\App\Http\Controllers\API\PartnerRequestController::class, 'index']);
    Route::post('partner-request', [\App\Http\Controllers\API\PartnerRequestController::class, 'store']);
    Route::get('partner-request/{partnerRequest}', [\App\Http\Controllers\API\PartnerRequestController::class, 'show']);
    Route::patch('partner-request/{partnerRequest}', [\App\Http\Controllers\API\PartnerRequestController::class, 'update']);
    Route::patch('partner-request/change-status/{partnerRequest}', [\App\Http\Controllers\API\PartnerRequestController::class, 'changeStatus']);

    Route::get('commercial-foofers', [CommercialFooferController::class, 'offers']);
    Route::post('commercial-foofers', [CommercialFooferController::class, 'store']);
    Route::post('commercial-foofers/payment', [\App\Http\Controllers\ClientPaymentController::class, 'store']);
    Route::get('commercial-foofers/connection-context/{organization}', [CommercialFooferController::class, 'connectionContext']);
    Route::get('commercial-foofers/{commercialOffer}', [CommercialFooferController::class, 'show']);
    Route::patch('commercial-foofers/{commercialOffer}', [CommercialFooferController::class, 'update']);
    Route::delete('commercial-foofers/{commercialOffer}', [CommercialFooferController::class, 'destroy']);

    Route::get('application-data', [CommercialFooferController::class, 'index']);
    Route::get('application-data/organizations', [CommercialFooferController::class, 'organizations']);
    Route::get('application-data/partners', [CommercialFooferController::class, 'partners']);

    // alias for conventional naming
    Route::get('commercial-offers', [CommercialFooferController::class, 'offers']);
    Route::post('commercial-offers', [CommercialFooferController::class, 'store']);
    Route::post('commercial-offers/payment', [\App\Http\Controllers\ClientPaymentController::class, 'store']);
    Route::get('commercial-offers/connection-context/{organization}', [CommercialFooferController::class, 'connectionContext']);
    Route::get('commercial-offers/{commercialOffer}', [CommercialFooferController::class, 'show']);
    Route::patch('commercial-offers/{commercialOffer}', [CommercialFooferController::class, 'update']);
    Route::delete('commercial-offers/{commercialOffer}', [CommercialFooferController::class, 'destroy']);

    // ИИ-подписки всех организаций: только админ (вызывающих по API нет, админка ходит через web).
    Route::get('ai-subscription', [AiSubscriptionController::class, 'index'])->middleware('role:admin');
    Route::get('ai-subscription/{aiSubscription}', [AiSubscriptionController::class, 'show'])->middleware('role:admin');

    Route::get('dashboard', [\App\Http\Controllers\API\DashBoardController::class, 'index']);

    // «Пригласи друга» из админки. Клиент берётся из запроса по client_id/sub_domain, поэтому только админ:
    // партнёр читал бы контакты приглашённых у любого клиента. CRM ходит в crm/referrals.
    Route::get('referrals', [\App\Http\Controllers\API\ReferralController::class, 'index'])->middleware('role:admin');
    Route::post('referrals', [\App\Http\Controllers\API\ReferralController::class, 'store'])->middleware('role:admin');

    Route::group(['prefix' => 'profile'], function () {
        Route::patch('/change-password', [ProfileController::class, 'changePasswordApi']);
        Route::patch('/{user}', [ProfileController::class, 'updateApi']);
    });
});
// GET get/application-data удалён: отдавал цены всех организаций без авторизации. Портал ходит
// в application-data под auth:sanctum, в sham_front осталась только неиспользуемая getApplicationDataUrl().
// Генератор КП (kp.shamcrm.com) берёт прайс через CRM (/api/billing/kp-config у тенанта),
// а CRM — отсюда с сервисным токеном. Без client_prices.
Route::get('crm/kp-config', [CommercialFooferController::class, 'crmKpConfig'])
    ->middleware(['throttle:120,1', 'crm.token']);

// X-Site-Token зашит во фронт CRM (sham_front app/utils/billingSiteCatalog.js), то есть публичный.
// Под ним только то, что вызывает фронт: каталог, статус организации и ссылки на оплату.
// Лимиты site-read / site-write в RouteServiceProvider; throttle стоит до проверки токена.
// Удалены (вызывающих нет): GET site/services, POST site/extra-services — состав услуг и заказ
// для любой организации; GET/POST site/referrals — приглашения любого клиента с контактами друзей
// (админка ходит в referrals под auth:sanctum, CRM — в crm/referrals).
Route::middleware(['throttle:site-read', 'site.token'])->group(function () {
    Route::get('site/catalog', [\App\Http\Controllers\API\SiteCatalogController::class, 'show']);
    Route::get('site/organization', [\App\Http\Controllers\API\SiteOrganizationController::class, 'show']);
});
Route::middleware(['throttle:site-write', 'site.token'])->group(function () {
    Route::post('site/payment-link', [\App\Http\Controllers\API\SitePaymentController::class, 'createLink']);
    Route::post('site/renewal', [\App\Http\Controllers\API\SiteRenewalController::class, 'store']);
    Route::post('site/ai-topup', [\App\Http\Controllers\API\SiteAiTopUpController::class, 'store']);
});
Route::post('client/activity/{subdomain}', [\App\Http\Controllers\ClientController::class, 'updateActivity'])->middleware('crm.token');

// «Пригласи друга» из CRM (приглашающий по sub_domain). CRM шлёт X-Service-Token
// (SendReferralToBillingJob через BillingHttp). Без токена GET отдавал контакты приглашённых
// любого клиента по sub_domain.
Route::middleware(['throttle:30,1', 'crm.token'])->group(function () {
    Route::get('crm/referrals', [\App\Http\Controllers\API\ReferralController::class, 'index']);
    Route::post('crm/referrals', [\App\Http\Controllers\API\ReferralController::class, 'store']);
});

// Те же каталог, статус организации и оплаты, что site/*, но для фронта CRM через её бэкенд:
// CRM сама подставляет b_organization_id тенанта и шлёт X-Service-Token, а crm.organization
// сверяет организацию с поддоменами тенанта. Контроллеры и сервисы общие с site/*.
// site/* выше (публичный X-Site-Token из старого бандла фронта) удалить, когда старые бандлы
// уйдут из кешей после выкатки фронта fix/billing-proxy, затем сменить SITE_API_TOKEN.
Route::middleware(['crm.token', 'crm.organization'])->prefix('crm/site')->group(function () {
    Route::get('catalog', [\App\Http\Controllers\API\SiteCatalogController::class, 'show']);
    Route::get('organization', [\App\Http\Controllers\API\SiteOrganizationController::class, 'show']);
    Route::post('payment-link', [\App\Http\Controllers\API\SitePaymentController::class, 'createLink']);
    Route::post('renewal', [\App\Http\Controllers\API\SiteRenewalController::class, 'store']);
    Route::post('ai-topup', [\App\Http\Controllers\API\SiteAiTopUpController::class, 'store']);
});

Route::options('/{any}', function (Request $request) {
    return response()->json(['status' => 'ok'], 200, [
        'Access-Control-Allow-Origin' => '*',
        'Access-Control-Allow-Methods' => 'GET, POST, PUT, DELETE, OPTIONS',
        'Access-Control-Allow-Headers' => 'Content-Type, Authorization, X-Site-Token',
    ]);
})->where('any', '.*');
Route::post('sendRequest', [SiteApplicationController::class, 'store']);

/*
 * Демо-доступ с сайта. Выдача идёт в фоне: store отдаёт uuid заявки,
 * сайт показывает прогресс и опрашивает show до статуса ready.
 */
Route::prefix('v2/demo')->group(function () {
    Route::get('email-check', [DemoRequestController::class, 'emailCheck'])
        ->middleware('throttle:60,1');
    Route::post('requests', [DemoRequestController::class, 'store'])
        ->middleware('throttle:10,1');
    Route::get('requests/{uuid}', [DemoRequestController::class, 'show'])
        ->middleware('throttle:240,1');
});

// Совместимость со старым бандлом сайта, который ещё может быть в кеше браузера.
Route::post('v2/sendRequest', [DemoRequestController::class, 'store'])
    ->middleware('throttle:10,1');
Route::post('login', [\App\Http\Controllers\API\AuthController::class, 'login']);

// GET organization/tariff-info/{organization} удалён: был открыт всем, фронт CRM перестал его вызывать (sham_front 07438c5b).
// Реквизиты организации: фронт CRM ходит через свой бэкенд (CRM -> биллинг с сервисным токеном).
// Раньше браузер дёргал этот роут напрямую, и он был открыт всем.
Route::middleware('crm.token')->group(function () {
    Route::get('organization/legal-info/{organization}', [\App\Http\Controllers\API\OrganizationController::class, 'getLegalInfo']);
    Route::post('organization/legal-info/{organization}', [\App\Http\Controllers\API\OrganizationController::class, 'addLegalInfo']);
    // Чат техподдержки CRM: тариф, услуги и срок клиента для сотрудника поддержки.
    Route::get('crm/support/client-info', [\App\Http\Controllers\API\CrmSupportController::class, 'clientInfo']);
    // Блок «Активность демо-клиентов» на «Рабочем месте» CRM (только Узбекистан).
    Route::get('crm/demo-activity', [\App\Http\Controllers\API\CrmSupportController::class, 'demoActivity']);
});
// POST add-organization удалён: открыт всем, вызывающих нет (клиент искался по хосту самого биллинга).

// POST payment/alif/webhook/change-tariff удалён: ClientRepository::webhookChangeTariff не существует, вызывающих нет.
Route::post('client-payment/webhook/alif', [\App\Http\Controllers\ClientPaymentController::class, 'alifWebhook'])
    ->name('client-payment.webhook.alif');
Route::post('client-payment/webhook/octo', [\App\Http\Controllers\ClientPaymentController::class, 'octoWebhook'])
    ->name('client-payment.webhook.octo');
Route::post('click/advanced-shop', \App\Http\Controllers\API\ClickAdvancedShopController::class)
    ->middleware('click.token')
    ->name('click.advanced-shop');
Route::post('click/invoice', \App\Http\Controllers\API\ClickInvoiceController::class)
    ->middleware('crm.token')
    ->name('click.invoice.create');
Route::get('click/balance-checkout/{orderNumber}', \App\Http\Controllers\API\ClickBalanceCheckoutController::class)
    ->middleware('crm.token')
    ->name('click.balance-checkout');

Route::post('payme/merchant', \App\Http\Controllers\API\PaymeMerchantController::class)
    ->middleware(\App\Http\Middleware\CheckPaymeAuth::class)
    ->name('payme.merchant');

Route::get('payme/balance-checkout/{orderNumber}', \App\Http\Controllers\API\PaymeBalanceCheckoutController::class)
    ->middleware('crm.token')
    ->name('payme.balance-checkout');

// PATCH client-payment/invoice/{payment}/customer здесь был дублем: routes/payments.php грузится позже
// и регистрирует тот же адрес с partner.approved, поэтому этот роут всё равно не срабатывал.

// GET tariff-difference удалён: был открыт всем, фронт CRM перестал его вызывать (sham_front 3591915f).
Route::get('tariff', [\App\Http\Controllers\TariffController::class, 'getTariffByCurrency']);
Route::get('t/tariff', [\App\Http\Controllers\TariffController::class, 'tariff']);
// Смена тарифа по sub_domain — только server-to-server. Раньше был открыт всем.
Route::post('change-tariff', [\App\Http\Controllers\API\ClientController::class, 'changeTariff'])->middleware('crm.token');


// POST /payment и POST /payment/webhook/{provider} удалены: создание счетов Octo/Alif без авторизации
// и вебхук без проверки подписи. Фронт CRM перестал вызывать /payment в sham_front 3591915f; онлайн-оплаты
// идут через client-payment/webhook/{octo,alif}.
// GET partners/{country_id} удалён: отдавал почту, телефоны и платёжные настройки партнёров;
// сайт перестал его вызывать (crm_again 76f95580d).


Route::post('client-activation', [\App\Http\Controllers\API\OneC\ClientController::class, 'activation']);
