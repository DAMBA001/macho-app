<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('router_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mikrotik_device_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('mode', 16)->default('read_only');
            $table->string('status', 16)->default('pending');
            $table->string('tunnel_type', 16)->default('wireguard');
            $table->string('tunnel_ip', 45)->nullable()->unique();
            $table->string('tunnel_public_key')->nullable();
            $table->text('tunnel_private_key')->nullable();
            $table->string('api_username')->nullable();
            $table->text('api_password')->nullable();
            $table->unsignedInteger('api_port')->default(8728);
            $table->text('radius_secret')->nullable();
            $table->string('setup_token_hash', 64)->nullable()->unique();
            $table->timestampTz('setup_token_expires_at')->nullable();
            $table->boolean('pppoe_enabled')->default(false);
            $table->boolean('hotspot_enabled')->default(false);
            $table->json('service_ports')->nullable();
            $table->string('service_subnet', 43)->nullable();
            $table->timestampTz('provisioned_at')->nullable();
            $table->timestampTz('last_handshake_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestampsTz();
            $table->index(['account_id', 'status']);
        });

        Schema::create('router_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mikrotik_device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('operation', 48);
            $table->string('status', 16)->default('queued');
            $table->json('payload')->nullable();
            $table->json('result')->nullable();
            $table->text('error')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();
            $table->index(['mikrotik_device_id', 'status']);
        });

        Schema::create('router_backups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mikrotik_device_id')->constrained()->cascadeOnDelete();
            $table->string('disk', 32);
            $table->string('path');
            $table->bigInteger('size_bytes')->default(0);
            $table->string('checksum', 64)->nullable();
            $table->timestampsTz();
        });

        Schema::create('network_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mikrotik_device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscriber_id')->nullable()->constrained()->nullOnDelete();
            $table->string('session_key', 128);
            $table->string('acct_session_id', 128);
            $table->string('username', 128);
            $table->string('service_type', 16)->nullable();
            $table->string('framed_ip', 45)->nullable();
            $table->string('mac_address', 17)->nullable();
            $table->timestampTz('started_at');
            $table->timestampTz('last_update_at');
            $table->timestampTz('stopped_at')->nullable();
            $table->bigInteger('upload_bytes')->default(0);
            $table->bigInteger('download_bytes')->default(0);
            $table->string('terminate_cause', 64)->nullable();
            $table->unique(['mikrotik_device_id', 'session_key']);
            $table->index(['account_id', 'stopped_at']);
            $table->index(['subscriber_id', 'started_at']);
        });

        Schema::create('access_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mikrotik_device_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('subscriber_id')->nullable()->constrained()->nullOnDelete();
            $table->string('username', 128);
            $table->string('mac_address', 17)->nullable();
            $table->boolean('accepted');
            $table->string('reason', 48)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['account_id', 'created_at']);
            $table->index(['subscriber_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('access_attempts');
        Schema::dropIfExists('network_sessions');
        Schema::dropIfExists('router_backups');
        Schema::dropIfExists('router_operations');
        Schema::dropIfExists('router_connections');
    }
};
