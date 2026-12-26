<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Таблицы и данные для тестов оплаты картой: своя БД sqlite в памяти, рабочую не трогает. */
class VisaPaymentSchema
{
    public const TJ_ORG = 100;
    public const UZ_ORG = 200;
    public const STANDART = 2;
    public const BASE = 1;
    public const PACK = 50;
    public const PRIVATE_PACK = 51;
    public const ONE_TIME = 52;
    public const AI_PLAN = 7;

    public static function up(): void
    {
        config([
            'database.connections.visa_memory' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false],
            'database.default' => 'visa_memory',
            'app.key' => 'base64:' . base64_encode(str_repeat('k', 32)),
            'app.url' => 'https://billing.test',
            'cache.default' => 'array',
            'session.driver' => 'array',
            'queue.default' => 'sync',
            'payments.octobank.shop_id' => 1,
            'payments.octobank.shop_secret' => 'secret',
            'payments.octobank.url' => 'https://octo.test/prepare_payment',
            'payments.octobank.status_url' => 'https://octo.test/prepare_payment',
            'payments.octobank.unique_key' => null,
            'services.payme_merchant.merchant_id' => 'merchant',
            'services.payme_merchant.checkout_url' => 'https://payme.test/',
            'services.click_advanced.service_id' => '111',
            'services.click_advanced.secret_key' => 'click-secret',
            'services.click_advanced.merchant_id' => '222',
            'services.click_advanced.return_url' => null,
            'payments.nbt.rates_url' => 'https://nbt.test/rates',
        ]);
        DB::purge('visa_memory');
        expect(DB::connection()->getDatabaseName())->toBe(':memory:');

        self::tables();
        self::seed();
    }

    private static function tables(): void
    {
        Schema::create('currencies', function (Blueprint $t) { $t->id(); $t->string('name')->nullable(); $t->string('symbol_code'); });
        Schema::create('countries', function (Blueprint $t) { $t->id(); $t->string('name'); $t->unsignedBigInteger('currency_id')->nullable(); });
        Schema::create('currency_rates', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('base_currency_id'); $t->unsignedBigInteger('quote_currency_id');
            $t->decimal('rate', 20, 6); $t->date('rate_date')->nullable(); $t->timestamps();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('email')->nullable(); $t->string('phone')->nullable(); $t->string('role')->nullable();
            $t->unsignedBigInteger('currency_id')->nullable(); $t->unsignedBigInteger('account_id')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('clients', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('phone')->nullable(); $t->string('email')->nullable(); $t->string('contact_person')->nullable();
            $t->unsignedBigInteger('country_id'); $t->unsignedBigInteger('partner_id')->nullable(); $t->boolean('is_active')->default(true); $t->boolean('is_demo')->default(false); $t->timestamps();
        });
        Schema::create('organizations', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('phone')->nullable(); $t->string('email')->nullable(); $t->string('order_number')->nullable();
            $t->unsignedBigInteger('client_id'); $t->string('legal_name')->nullable(); $t->string('INN')->nullable(); $t->boolean('has_access')->default(true); $t->boolean('ai_gift_promo_used')->default(false); $t->timestamps();
        });
        Schema::create('tariffs', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->boolean('is_tariff')->default(false); $t->boolean('is_extra_user')->default(false); $t->boolean('is_public')->default(true);
            $t->boolean('is_one_time')->default(false); $t->boolean('is_external')->default(false); $t->boolean('can_increase')->default(false); $t->string('category')->nullable();
            $t->string('one_time_label')->nullable(); $t->unsignedBigInteger('parent_tariff_id')->nullable(); $t->unsignedBigInteger('partner_id')->nullable();
            $t->integer('user_count')->nullable(); $t->date('end_date')->nullable(); $t->timestamps();
        });
        Schema::create('tariff_included_services', function (Blueprint $t) {
            $t->unsignedBigInteger('tariff_id'); $t->unsignedBigInteger('service_id'); $t->integer('quantity')->default(1); $t->boolean('is_paid')->default(false); $t->timestamps();
        });
        Schema::create('prices', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('tariff_id'); $t->unsignedBigInteger('organization_id')->nullable(); $t->unsignedBigInteger('currency_id');
            $t->string('kind')->nullable(); $t->decimal('sum', 14, 4); $t->date('start_date')->nullable(); $t->date('date')->nullable(); $t->timestamps();
        });
        Schema::create('tariff_currencies', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('tariff_id'); $t->unsignedBigInteger('currency_id'); $t->decimal('tariff_price', 14, 4)->nullable(); });
        Schema::create('payments', function (Blueprint $t) {
            $t->id(); $t->string('name')->nullable(); $t->string('phone')->nullable(); $t->string('email')->nullable(); $t->decimal('sum', 20, 4); $t->string('payment_type');
            $t->string('transaction_id')->nullable(); $t->string('provider_status')->nullable(); $t->timestamp('paid_at')->nullable(); $t->json('webhook_payload')->nullable(); $t->timestamps();
        });
        Schema::create('payment_items', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('payment_id'); $t->string('service_name'); $t->decimal('price', 20, 4); $t->timestamps(); });
        Schema::create('commercial_offers', function (Blueprint $t) {
            $t->id();
            foreach (['organization_id', 'partner_id', 'tariff_id', 'payment_id', 'created_by'] as $c) { $t->unsignedBigInteger($c)->nullable(); }
            foreach (['status', 'request_type', 'currency', 'payable_currency', 'card_payment_type', 'client_name', 'client_phone', 'client_email', 'partner_name', 'partner_phone', 'partner_email', 'payer_type', 'manager_name'] as $c) { $t->string($c)->nullable(); }
            foreach (['original_total', 'monthly_total', 'period_total', 'grand_total', 'payable_total'] as $c) { $t->decimal($c, 20, 4)->default(0); }
            $t->decimal('conversion_rate', 20, 6)->nullable(); $t->integer('period_months')->nullable(); $t->integer('extra_users')->default(0);
            $t->timestamp('saved_at')->nullable(); $t->timestamp('locked_at')->nullable(); $t->date('status_date')->nullable(); $t->date('pricing_date')->nullable();
            $t->text('payment_link')->nullable(); $t->json('snapshot')->nullable(); $t->timestamps();
        });
        Schema::create('commercial_offer_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('commercial_offer_id'); $t->unsignedBigInteger('tariff_id'); $t->decimal('quantity', 14, 4); $t->decimal('unit_price', 20, 4);
            $t->integer('months'); $t->decimal('discount_percent', 8, 4)->default(0); $t->decimal('partner_percent', 8, 4)->default(0); $t->decimal('total_price', 20, 4); $t->timestamps();
        });
        Schema::create('commercial_offer_statuses', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('commercial_offer_id'); $t->string('status'); $t->date('status_date')->nullable(); $t->string('payment_method')->nullable();
            $t->unsignedBigInteger('author_id')->nullable(); $t->unsignedBigInteger('account_id')->nullable(); $t->string('payment_order_number')->nullable(); $t->timestamps();
        });
        Schema::create('commercial_offer_ai_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('commercial_offer_id'); $t->unsignedBigInteger('plan_id'); $t->integer('period_months')->default(0); $t->integer('demo_days')->default(0); $t->integer('gift_months')->default(0);
            foreach (['unit_price', 'discount_percent', 'implementation_discount_percent', 'implementation_price', 'partner_percent', 'original_price', 'total_price', 'current_month_amount', 'balance_topup'] as $c) { $t->decimal($c, 20, 4)->default(0); }
            $t->boolean('implementation_price_manual')->default(false); $t->timestamps();
        });
        Schema::create('connected_client_services', function (Blueprint $t) {
            $t->id();
            foreach (['client_id', 'partner_id', 'tariff_id', 'commercial_offer_id', 'account_id', 'offer_currency_id', 'payable_currency_id'] as $c) { $t->unsignedBigInteger($c)->nullable(); }
            $t->integer('quantity')->default(1); $t->decimal('service_total_amount', 20, 4)->default(0); $t->decimal('payable_amount', 20, 4)->nullable(); $t->boolean('status')->default(true);
            $t->timestamp('date')->nullable(); $t->timestamp('deactivated_at')->nullable(); $t->timestamps();
        });
        Schema::create('ai_balances', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('organization_id'); $t->unsignedBigInteger('currency_id'); $t->decimal('limited_balance', 20, 4)->default(0); $t->decimal('ai_balance', 20, 4)->default(0);
            $t->boolean('is_agent_enabled')->default(false); $t->timestamp('scheduled_activation_at')->nullable(); $t->timestamps();
        });
        Schema::create('ai_balance_transactions', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('organization_id'); $t->unsignedBigInteger('currency_id'); $t->string('type'); $t->string('target_balance'); $t->decimal('amount', 20, 4); $t->string('description')->nullable(); $t->timestamps();
        });
        Schema::create('ai_subscriptions', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('organization_id'); $t->unsignedBigInteger('plan_id'); $t->boolean('status')->default(true); $t->integer('period_months')->default(0);
            $t->decimal('price_paid', 20, 4)->default(0); $t->timestamp('started_at')->nullable(); $t->timestamp('expires_at')->nullable(); $t->unsignedBigInteger('commercial_offer_id')->nullable(); $t->timestamps();
        });
        Schema::create('ai_tariff_plans', function (Blueprint $t) { $t->id(); $t->string('name'); $t->string('category')->nullable(); $t->integer('daily_minutes')->nullable(); $t->unsignedBigInteger('ai_model_id')->nullable(); $t->boolean('is_active')->default(true); $t->timestamps(); });

        Schema::create('client_balances', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('organization_id'); $t->unsignedBigInteger('currency_id')->nullable(); $t->string('type'); $t->decimal('sum', 20, 4); });
        foreach ([
            '2026_10_17_000000_create_click_balance_payments_table', '2026_11_03_000000_create_payme_balance_transactions_table',
            '2026_11_26_120000_add_offer_to_payme_balance_transactions', '2026_12_03_140000_add_offer_to_click_balance_payments',
            '2026_12_09_120000_add_is_test_to_payme_balance_transactions', '2026_12_26_120000_create_payment_checkout_attempts_table',
            '2026_12_26_150000_create_client_discounts_tables', '2026_12_26_170000_add_commercial_offer_id_to_payments',
        ] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
    }

    private static function seed(): void
    {
        DB::table('currencies')->insert([['id' => 1, 'symbol_code' => 'USD'], ['id' => 2, 'symbol_code' => 'UZS'], ['id' => 3, 'symbol_code' => 'TJS']]);
        DB::table('countries')->insert([['id' => 1, 'name' => 'Таджикистан', 'currency_id' => 3], ['id' => 2, 'name' => 'Узбекистан', 'currency_id' => 2]]);
        self::rate(9.0077, '2026-07-07');
        DB::table('users')->insert([
            ['id' => 1, 'name' => 'Админ', 'email' => 'admin@example.test', 'phone' => '1', 'role' => 'admin', 'currency_id' => null],
            ['id' => 30, 'name' => 'Партнёр USD', 'email' => 'partner@example.test', 'phone' => '992000', 'role' => 'partner', 'currency_id' => 1],
        ]);
        DB::table('clients')->insert([
            ['id' => 10, 'name' => 'Клиент TJ', 'phone' => '992900000000', 'email' => 'tj@example.test', 'country_id' => 1],
            ['id' => 20, 'name' => 'Клиент UZ', 'phone' => '998900000000', 'email' => 'uz@example.test', 'country_id' => 2],
        ]);
        DB::table('organizations')->insert([
            ['id' => self::TJ_ORG, 'name' => 'Орг TJ', 'phone' => '992900000000', 'email' => 'tj@example.test', 'client_id' => 10, 'order_number' => '987654321'],
            ['id' => self::UZ_ORG, 'name' => 'Орг UZ', 'phone' => '998900000000', 'email' => 'uz@example.test', 'client_id' => 20, 'order_number' => '123456789'],
        ]);
        $tariff = fn (array $row): array => $row + ['is_tariff' => false, 'is_public' => true, 'is_one_time' => false, 'can_increase' => false, 'user_count' => null];
        DB::table('tariffs')->insert(array_map($tariff, [
            ['id' => self::BASE, 'name' => 'BASE', 'is_tariff' => true, 'user_count' => 3],
            ['id' => self::STANDART, 'name' => 'STANDART', 'is_tariff' => true, 'user_count' => 10],
            ['id' => self::PACK, 'name' => 'Доп. канал', 'can_increase' => true],
            ['id' => self::PRIVATE_PACK, 'name' => 'Особый пакет', 'is_public' => false],
            ['id' => self::ONE_TIME, 'name' => 'Настройка', 'is_one_time' => true],
        ]));
        DB::table('tariff_included_services')->insert(['tariff_id' => self::STANDART, 'service_id' => self::PACK, 'quantity' => 2, 'is_paid' => false]);
        $price = fn (int $tariff, int $currency, float $sum): array => ['tariff_id' => $tariff, 'currency_id' => $currency, 'kind' => 'base', 'sum' => $sum];
        // У тарифа отдельный прайс в USD (39): раньше карта списывала его, а не цену каталога 470 TJS.
        DB::table('prices')->insert([
            $price(self::STANDART, 3, 470), $price(self::STANDART, 1, 39), $price(self::STANDART, 2, 500000),
            $price(self::BASE, 3, 200), $price(self::PACK, 2, 65000), $price(self::PACK, 3, 60), $price(self::PACK, 1, 9),
        ]);
    }

    public static function rate(float $rate, string $date): void
    {
        DB::table('currency_rates')->insert(['base_currency_id' => 1, 'quote_currency_id' => 3, 'rate' => $rate, 'rate_date' => $date]);
    }
}
