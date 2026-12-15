<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Портал сотрудников (T20): только сотрудники shamCRM (role = admin).
 *
 * - users.portal_uuid — сотрудник портала (sub в id_token). Привязывает Provisioning API портала.
 * - users.portal_billing_active / portal_partners_active — доступ, выданный порталом:
 *   null — портал этим доступом не управляет (как раньше), true — выдан, false — отозван (вход закрыт).
 * - portal_sessions — сессии админки, открытые через портал (sid → id сессии Laravel) для back-channel logout.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->uuid('portal_uuid')->nullable()->unique();
            $table->boolean('portal_billing_active')->nullable();
            $table->boolean('portal_partners_active')->nullable();
        });

        Schema::create('portal_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('sub')->index();
            $table->string('sid')->nullable()->index();
            $table->string('session_id')->index();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_sessions');

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['portal_uuid']);
            $table->dropColumn(['portal_uuid', 'portal_billing_active', 'portal_partners_active']);
        });
    }
};
