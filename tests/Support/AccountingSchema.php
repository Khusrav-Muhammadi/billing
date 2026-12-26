<?php

namespace Tests\Support;

use App\Models\Client;
use App\Models\CommercialOffer;
use App\Models\CommercialOfferStatus;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\VisaPaymentSchema as V;
use Tests\TestCase;

/** VisaPaymentSchema + учёт после оплаты: реестры, закрытие дня, ИИ, поддомен CRM. */
class AccountingSchema
{
    public const EXTRA_USER = 60;
    public const FUNNEL = 61;
    public const CHANNEL = 62;
    public const WAREHOUSE = 63;
    public const TRAINING = 64;
    public const CHAT_PLAN = 2;
    public const CALL_PLAN = 9;

    public static function up(): void
    {
        V::up();
        // Наблюдатели пишут историю изменений и вебхуки: здесь проверяем только деньги и доставку.
        Client::flushEventListeners();
        Organization::flushEventListeners();
        config(['services.sham.domain' => 'crm.test', 'services.sham.crm_token' => 'token']);

        Schema::table('clients', function (Blueprint $t) { $t->string('sub_domain')->nullable(); $t->string('reject_cause')->nullable(); });
        Schema::table('organizations', fn (Blueprint $t) => $t->string('reject_cause')->nullable());
        Schema::table('tariffs', function (Blueprint $t) { $t->string('type')->nullable(); $t->integer('storage_gb')->nullable(); });
        Schema::table('ai_subscriptions', fn (Blueprint $t) => $t->timestamp('last_crm_fetch_at')->nullable());
        Schema::drop('client_balances');

        self::registries();
        self::ai();
        self::seed();
    }

    /** Открыть экраны админки без сессии и прав: проверяем проведение денег, а не доступ. */
    public static function asAdmin(TestCase $test): void
    {
        $groups = app('router')->getMiddlewareGroups();
        $test->withoutMiddleware(array_values(array_diff(array_merge($groups['web'], $groups['api']), [SubstituteBindings::class])));
        $test->actingAs(User::query()->findOrFail(1));
    }

    /** @param  array<int, int|array{0: int, 1: float}>  $items  tariff_id => количество или [количество, сумма за период] */
    public static function offer(array $attributes = [], array $items = [V::STANDART => 1]): CommercialOffer
    {
        $offer = new CommercialOffer();
        $offer->forceFill($attributes + [
            'organization_id' => V::TJ_ORG, 'tariff_id' => V::STANDART, 'status' => 'pending', 'request_type' => 'connection', 'currency' => 'TJS', 'payable_currency' => 'TJS',
            'grand_total' => 2820, 'period_total' => 2820, 'original_total' => 2820, 'payable_total' => 2820, 'period_months' => 6,
        ])->save();
        foreach ($items as $tariffId => $item) {
            [$quantity, $total] = is_array($item) ? $item : [$item, 600 * $item];
            $offer->items()->create(['tariff_id' => $tariffId, 'quantity' => $quantity, 'unit_price' => $total / $quantity / 6, 'months' => 6, 'total_price' => $total]);
        }

        return $offer->fresh();
    }

    public static function paid(CommercialOffer $offer, ?string $date = null, string $method = 'card'): CommercialOfferStatus
    {
        $offer->update(['status' => 'paid']);

        return $offer->offerStatuses()->create(['status' => 'paid', 'status_date' => $date ?? now()->toDateString(), 'payment_method' => $method])->fresh();
    }

    private static function registries(): void
    {
        Schema::create('client_balances', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('organization_id'); $t->unsignedBigInteger('currency_id')->nullable(); $t->string('type');
            $t->decimal('sum', 20, 4); $t->string('source')->nullable(); $t->dateTime('date')->nullable(); $t->timestamps();
        });
        Schema::create('client_payment_registries', function (Blueprint $t) {
            $t->id(); $t->dateTime('date')->nullable();
            foreach (['organization_id', 'commercial_offer_id', 'partner_id', 'account_id', 'tariff_currency_id', 'payment_currency_id'] as $c) { $t->unsignedBigInteger($c)->nullable(); }
            foreach (['gross_amount', 'net_amount', 'tariff_amount', 'payment_amount'] as $c) { $t->decimal($c, 20, 4)->default(0); }
            $t->string('payment_method')->nullable(); $t->string('request_type')->nullable(); $t->timestamps();
        });
        Schema::create('partner_expenses', function (Blueprint $t) {
            $t->id(); $t->dateTime('date')->nullable(); foreach (['partner_id', 'client_id', 'tariff_id', 'currency_id'] as $c) { $t->unsignedBigInteger($c)->nullable(); }
            $t->decimal('partner_amount', 20, 4)->default(0); $t->decimal('original_amount', 20, 4)->default(0); $t->decimal('partner_percent', 5, 2)->default(0); $t->string('request_type')->nullable(); $t->timestamps();
        });
        Schema::create('discount_expenses', function (Blueprint $t) {
            $t->id(); $t->dateTime('date')->nullable(); foreach (['partner_id', 'client_id', 'tariff_id', 'currency_id'] as $c) { $t->unsignedBigInteger($c)->nullable(); }
            $t->decimal('discount_amount', 20, 4)->default(0); $t->decimal('original_amount', 20, 4)->default(0); $t->decimal('discount_percent', 5, 2)->default(0); $t->timestamps();
        });
        Schema::create('partner_procents', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('partner_id'); $t->date('date')->nullable(); $t->integer('procent_from_tariff')->default(0); $t->integer('procent_from_pack')->default(0); $t->timestamps();
        });
        Schema::create('implementation_currency_registries', function (Blueprint $t) {
            $t->id(); $t->dateTime('date')->nullable();
            foreach (['organization_id', 'commercial_offer_id', 'partner_id', 'offer_currency_id', 'payable_currency_id'] as $c) { $t->unsignedBigInteger($c)->nullable(); }
            foreach (['base_amount', 'discount_amount', 'extra_amount', 'total_amount', 'payable_amount'] as $c) { $t->decimal($c, 20, 4)->default(0); }
            $t->decimal('discount_percent', 8, 4)->default(0); $t->decimal('conversion_rate', 20, 6)->nullable(); $t->string('request_type')->nullable(); $t->timestamps();
        });
        Schema::create('organization_connection_statuses', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('organization_id'); $t->string('status'); $t->dateTime('status_date')->nullable(); $t->unsignedBigInteger('commercial_offer_id')->nullable();
            $t->unsignedBigInteger('day_closing_id')->nullable(); $t->unsignedBigInteger('author_id')->nullable(); $t->string('reason')->nullable(); $t->timestamps();
        });
        Schema::create('day_closings', function (Blueprint $t) {
            $t->id(); $t->dateTime('date'); $t->string('doc_number')->nullable(); $t->integer('author_id')->nullable(); $t->integer('client_amount')->default(0);
            $t->boolean('status')->default(true); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('day_closing_details', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('day_closing_id'); $t->unsignedBigInteger('organization_id'); $t->unsignedBigInteger('currency_id')->nullable();
            $t->decimal('balance_before_accrual', 20, 4); $t->decimal('balance_after_accrual', 20, 4); $t->boolean('status_after_accrual');
        });
        Schema::create('day_closing_client_details', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('day_closing_details_id'); $t->unsignedBigInteger('client_id'); $t->unsignedBigInteger('tariff_id');
            $t->decimal('monthly_sum', 20, 4); $t->decimal('daily_sum', 20, 4); $t->timestamps();
        });
        Schema::create('integration_action_logs', function (Blueprint $t) {
            $t->id(); foreach (['organization_id', 'client_id', 'commercial_offer_id'] as $c) { $t->unsignedBigInteger($c)->nullable(); }
            foreach (['type', 'action', 'method', 'recipient', 'subject'] as $c) { $t->string($c)->nullable(); }
            $t->text('url')->nullable(); $t->integer('status_code')->nullable(); $t->boolean('successful')->nullable(); $t->json('payload')->nullable(); $t->json('response')->nullable();
            $t->text('error')->nullable(); $t->timestamp('occurred_at')->nullable(); $t->timestamps();
        });
        Schema::create('jobs', function (Blueprint $t) {
            $t->id(); $t->string('queue'); $t->longText('payload'); $t->unsignedTinyInteger('attempts'); $t->unsignedInteger('reserved_at')->nullable(); $t->unsignedInteger('available_at'); $t->unsignedInteger('created_at');
        });
    }

    private static function ai(): void
    {
        Schema::create('ai_tariff_plan_prices', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('plan_id'); $t->unsignedBigInteger('currency_id'); $t->decimal('price_monthly', 20, 2);
            $t->date('start_date'); $t->date('end_date')->nullable(); $t->unsignedBigInteger('created_by')->nullable(); $t->timestamps();
        });
        Schema::create('ai_models', function (Blueprint $t) { $t->id(); $t->string('name'); $t->string('provider')->nullable(); $t->boolean('is_active')->default(true); $t->timestamps(); });
        Schema::create('ai_model_prices', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('ai_model_id'); $t->unsignedBigInteger('currency_id');
            foreach (['cost_per_1m_input', 'cost_per_1m_cache', 'cost_per_1m_output', 'price_per_1m_input', 'price_per_1m_cache', 'price_per_1m_output'] as $c) { $t->decimal($c, 20, 6)->nullable(); }
            $t->decimal('margin_percent', 8, 2)->default(0); $t->date('start_date'); $t->date('end_date')->nullable(); $t->unsignedBigInteger('created_by')->nullable(); $t->timestamps();
        });
        Schema::create('ai_usage_raw_logs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('organization_id'); $t->unsignedBigInteger('ai_usage_log_id')->nullable(); $t->unsignedBigInteger('crm_log_id'); $t->string('model_name');
            foreach (['prompt_tokens', 'prompt_cache_hit_tokens', 'completion_tokens'] as $c) { $t->integer($c)->default(0); }
            $t->decimal('calculated_cost', 20, 6)->default(0); $t->unsignedBigInteger('cost_currency_id')->nullable();
            foreach (['price_per_1m_input_snapshot', 'price_per_1m_cache_snapshot', 'price_per_1m_output_snapshot', 'margin_percent_snapshot'] as $c) { $t->decimal($c, 20, 6)->nullable(); }
            $t->boolean('processed')->default(false); $t->timestamp('created_at')->nullable(); $t->timestamp('fetched_at')->nullable(); $t->unique(['organization_id', 'crm_log_id']);
        });
        Schema::create('ai_usage_logs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('organization_id'); $t->unsignedBigInteger('currency_id')->nullable();
            foreach (['total_cost', 'deducted_from_limited', 'deducted_from_ai_balance'] as $c) { $t->decimal($c, 20, 6)->default(0); }
            $t->timestamp('period_start')->nullable(); $t->timestamp('period_end')->nullable(); $t->timestamp('created_at')->nullable();
        });
    }

    private static function seed(): void
    {
        DB::table('clients')->where('id', 10)->update(['sub_domain' => 'tj']);
        DB::table('clients')->where('id', 20)->update(['sub_domain' => 'uz']);
        DB::table('tariffs')->whereIn('id', [V::BASE, V::STANDART])->update(['is_tariff' => true]);
        DB::table('tariffs')->where('id', V::BASE)->update(['user_count' => 3]);
        DB::table('tariffs')->where('id', V::STANDART)->update(['user_count' => 10]);
        foreach ([[self::EXTRA_USER, 'Доп. пользователь', 'add_user', true], [self::FUNNEL, 'Доп. воронка', 'add_sales_funnel', false], [self::CHANNEL, 'Канал', 'add_insta_channel', false],
            [self::WAREHOUSE, 'Склад', 'good_accounting', false], [self::TRAINING, 'Выездное обучение', null, false]] as [$id, $name, $type, $user]) {
            DB::table('tariffs')->insert(['id' => $id, 'name' => $name, 'type' => $type, 'is_extra_user' => $user]);
        }
        foreach ([[V::BASE, 1, 1], [V::STANDART, 1, 3]] as [$tariff, $funnels, $channels]) {
            DB::table('tariff_included_services')->insert([
                ['tariff_id' => $tariff, 'service_id' => self::FUNNEL, 'quantity' => $funnels], ['tariff_id' => $tariff, 'service_id' => self::CHANNEL, 'quantity' => $channels],
            ]);
        }
        DB::table('ai_tariff_plans')->insert([['id' => self::CHAT_PLAN, 'name' => 'AI Chat START', 'category' => 'chat', 'daily_minutes' => null], ['id' => self::CALL_PLAN, 'name' => 'Start', 'category' => 'call_analyse', 'daily_minutes' => 30]]);
        DB::table('ai_tariff_plan_prices')->insert([
            ['plan_id' => self::CHAT_PLAN, 'currency_id' => 3, 'price_monthly' => 590, 'start_date' => '2026-01-01'], ['plan_id' => self::CALL_PLAN, 'currency_id' => 3, 'price_monthly' => 350, 'start_date' => '2026-01-01'],
        ]);
        DB::table('ai_models')->insert(['id' => 1, 'name' => 'deepseek-flash', 'is_active' => true]);
        self::modelPrice(1);
    }

    public static function modelPrice(int $modelId): void
    {
        DB::table('ai_model_prices')->insert(['ai_model_id' => $modelId, 'currency_id' => 3, 'cost_per_1m_input' => 1, 'cost_per_1m_cache' => 1, 'cost_per_1m_output' => 1,
            'price_per_1m_input' => 10, 'price_per_1m_cache' => 10, 'price_per_1m_output' => 10, 'margin_percent' => 90, 'start_date' => '2026-01-01']);
    }
}
