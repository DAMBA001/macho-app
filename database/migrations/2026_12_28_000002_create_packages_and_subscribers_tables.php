<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('packages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('type', 16);
            $table->string('status', 16)->default('live');
            $table->bigInteger('price_minor');
            $table->char('currency', 3);
            $table->unsignedInteger('duration_value');
            $table->string('duration_unit', 8);
            $table->unsignedInteger('download_kbps');
            $table->unsignedInteger('upload_kbps');
            $table->unsignedInteger('burst_download_kbps')->nullable();
            $table->unsignedInteger('burst_upload_kbps')->nullable();
            $table->unsignedInteger('burst_threshold_download_kbps')->nullable();
            $table->unsignedInteger('burst_threshold_upload_kbps')->nullable();
            $table->unsignedInteger('burst_seconds')->nullable();
            $table->bigInteger('data_cap_bytes')->nullable();
            $table->unsignedSmallInteger('device_limit')->default(1);
            $table->unsignedInteger('grace_minutes')->default(0);
            $table->bigInteger('fup_limit_bytes')->nullable();
            $table->string('fup_action', 16)->nullable();
            $table->string('fup_period', 16)->nullable();
            $table->unsignedInteger('fup_download_kbps')->nullable();
            $table->unsignedInteger('fup_upload_kbps')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestampsTz();
            $table->softDeletesTz();
            $table->index(['account_id', 'type', 'status']);
        });

        Schema::create('package_routers', function (Blueprint $table) {
            $table->foreignId('package_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mikrotik_device_id')->constrained()->cascadeOnDelete();
            $table->primary(['package_id', 'mikrotik_device_id']);
        });

        Schema::create('subscribers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('package_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('mikrotik_device_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 16);
            $table->string('status', 16)->default('active');
            $table->string('account_number', 32);
            $table->string('username', 128);
            $table->text('access_password')->nullable();
            $table->string('name');
            $table->string('phone', 32)->nullable();
            $table->string('email')->nullable();
            $table->string('address')->nullable();
            $table->string('static_ip', 45)->nullable();
            $table->string('mac_address', 17)->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('grace_until')->nullable();
            $table->timestampTz('paused_at')->nullable();
            $table->timestampTz('paused_until')->nullable();
            $table->timestampTz('blocked_at')->nullable();
            $table->string('block_reason')->nullable();
            $table->string('discount_type', 16)->nullable();
            $table->bigInteger('discount_value')->nullable();
            $table->timestampTz('discount_ends_at')->nullable();
            $table->bigInteger('data_used_bytes')->default(0);
            $table->timestampTz('usage_period_started_at')->nullable();
            $table->timestampTz('last_online_at')->nullable();
            $table->timestampsTz();
            $table->softDeletesTz();
            $table->unique(['account_id', 'username']);
            $table->unique(['account_id', 'account_number']);
            $table->index(['account_id', 'status', 'expires_at']);
            $table->index(['account_id', 'phone']);
            $table->index(['account_id', 'mac_address']);
            $table->index('expires_at');
        });

        Schema::create('subscriber_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscriber_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->timestampsTz();
        });

        Schema::create('service_extensions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscriber_id')->constrained()->cascadeOnDelete();
            $table->foreignId('package_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 24);
            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->timestampTz('previous_expires_at')->nullable();
            $table->timestampTz('new_expires_at')->nullable();
            $table->string('note')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['source_type', 'source_id', 'reason'], 'service_extensions_source_unique');
            $table->index(['subscriber_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_extensions');
        Schema::dropIfExists('subscriber_notes');
        Schema::dropIfExists('subscribers');
        Schema::dropIfExists('package_routers');
        Schema::dropIfExists('packages');
    }
};
