<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->string('slug', 63)->nullable()->unique();
            $table->char('country_code', 2)->default('UG');
            $table->string('timezone', 64)->default('Africa/Kampala');
            $table->char('currency', 3)->default('UGX');
            $table->string('brand_name')->nullable();
            $table->string('logo_path')->nullable();
            $table->string('brand_color', 7)->nullable();
            $table->string('support_phone', 32)->nullable();
            $table->string('support_email')->nullable();
            $table->text('terms')->nullable();
            $table->json('settings')->nullable();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_active')->default(true);
            $table->boolean('is_platform_admin')->default(false);
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestampTz('two_factor_confirmed_at')->nullable();
        });

        Schema::table('mikrotik_devices', function (Blueprint $table) {
            $table->text('ssh_host_key')->nullable();
        });

        Schema::create('staff_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('email');
            $table->string('role', 32);
            $table->string('token_hash', 64)->unique();
            $table->timestampTz('expires_at');
            $table->timestampTz('accepted_at')->nullable();
            $table->timestampsTz();
            $table->index(['account_id', 'email']);
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source', 16)->default('user');
            $table->string('action', 64);
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->json('context')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['account_id', 'created_at']);
            $table->index(['account_id', 'action']);
            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('staff_invitations');

        Schema::table('mikrotik_devices', fn (Blueprint $table) => $table->dropColumn('ssh_host_key'));

        Schema::table('users', fn (Blueprint $table) => $table->dropColumn([
            'is_active', 'is_platform_admin', 'two_factor_secret',
            'two_factor_recovery_codes', 'two_factor_confirmed_at',
        ]));

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropUnique(['slug']);
            $table->dropColumn([
                'slug', 'country_code', 'timezone', 'currency', 'brand_name', 'logo_path',
                'brand_color', 'support_phone', 'support_email', 'terms', 'settings',
            ]);
        });
    }
};
