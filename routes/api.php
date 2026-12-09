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


Route::post('getCommercialOfferPdf', [CommercialOfferController::class, 'generate']);
Route::post('generateOffer', [CommercialOfferController::class, 'generateOffer']);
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

Route::middleware('auth:sanctum')->group(function () {

    Route::post('commercial-foofers/payment', [\App\Http\Controllers\ClientPaymentController::class, 'store']);

    Route::get('clients', [\App\Http\Controllers\API\ClientController::class, 'index']);
    Route::get('clients/nfr', [\App\Http\Controllers\API\ClientController::class, 'getNfr']);
    Route::post('clients/store', [\App\Http\Controllers\API\ClientController::class, 'store']);
    Route::get('partners', [\App\Http\Controllers\API\ClientController::class, 'getPartners']);
    Route::get('countries', [\App\Http\Controllers\API\ClientController::class, 'getCountries']);
    Route::get('currencies', [\App\Http\Controllers\API\ClientController::class, 'getCurrencies']);
    Route::get('tariffs', [\App\Http\Controllers\API\ClientController::class, 'getTariffs']);
    Route::get('businessType', [\App\Http\Controllers\API\ClientController::class, 'getBusinessTypes']);
    Route::get('sale', [\App\Http\Controllers\API\ClientController::class, 'sale']);
    Route::get('clients/{client}', [\App\Http\Controllers\API\ClientController::class, 'show']);
    Route::patch('clients/{client}', [\App\Http\Controllers\API\ClientController::class, 'update']);
    Route::post('clients/activation/{client}', [\App\Http\Controllers\API\ClientController::class, 'activation']);
    Route::post('clients/create-transaction/{id}', [\App\Http\Controllers\API\ClientController::class, 'createTransaction']);
    Route::get('clients/getOrganizations/{client}', [\App\Http\Controllers\API\ClientController::class, 'getOrganizations']);
    Route::get('clients/getTransactions/{client}', [\App\Http\Controllers\API\ClientController::class, 'getTransactions']);
    Route::get('clients/getHistory/{client}', [\App\Http\Controllers\API\ClientController::class, 'getHistory']);

    Route::post('organizations/access/{organization}', [\App\Http\Controllers\API\OrganizationController::class, 'access']);
    Route::get('organizations-v2', [\App\Http\Controllers\API\OrganizationController::class, 'indexV2']);
    Route::get('organizations-active-v2', [\App\Http\Controllers\API\OrganizationController::class, 'active']);
    Route::get('organizations-inActive-v2', [\App\Http\Controllers\API\OrganizationController::class, 'inActive']);
    Route::get('organizations-nfr-v2', [\App\Http\Controllers\API\OrganizationController::class, 'nfr']);
    Route::get('organizations-demo-v2', [\App\Http\Controllers\API\OrganizationController::class, 'demo']);
    Route::post('organizations-v2/{organization}/become-partner', [\App\Http\Controllers\API\OrganizationController::class, 'becomePartner']);
    Route::get('organizations-v2/{organization}', [\App\Http\Controllers\API\OrganizationController::class, 'showV2']);
    Route::apiResource('organizations', \App\Http\Controllers\API\OrganizationController::class)->except(['store']);
    Route::post('organizations/{client}', [\App\Http\Controllers\API\OrganizationController::class, 'store']);
    Route::post('organizations/addPack/{id}', [\App\Http\Controllers\API\OrganizationController::class, 'addPack']);
    Route::delete('organizations/delete-pack/{id}', [\App\Http\Controllers\API\OrganizationController::class, 'deletePack']);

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

    Route::get('ai-subscription', [AiSubscriptionController::class, 'index']);
    Route::get('ai-subscription/{aiSubscription}', [AiSubscriptionController::class, 'show']);

    Route::get('dashboard', [\App\Http\Controllers\API\DashBoardController::class, 'index']);

    // «Пригласи друга» из админки.
    Route::get('referrals', [\App\Http\Controllers\API\ReferralController::class, 'index']);
    Route::post('referrals', [\App\Http\Controllers\API\ReferralController::class, 'store']);

    Route::group(['prefix' => 'profile'], function () {
        Route::patch('/change-password', [ProfileController::class, 'changePasswordApi']);
        Route::patch('/{user}', [ProfileController::class, 'updateApi']);
    });
});
// GET get/application-data удалён: отдавал цены всех организаций без авторизации. Портал ходит
// в application-data под auth:sanctum, в sham_front осталась только неиспользуемая getApplicationDataUrl().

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

// «Пригласи друга» из CRM (приглашающий по sub_domain). Без токена по просьбе, только лимит запросов.
Route::middleware('throttle:30,1')->group(function () {
    Route::get('crm/referrals', [\App\Http\Controllers\API\ReferralController::class, 'index']);
    Route::post('crm/referrals', [\App\Http\Controllers\API\ReferralController::class, 'store']);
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

Route::middleware('auth:sanctum')->group(function () {
    Route::patch('client-payment/invoice/{payment}/customer', [\App\Http\Controllers\API\ClientPaymentController::class, 'updateInvoiceCustomer']);
});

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
