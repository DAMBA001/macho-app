<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscriber_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->string('number', 32);
            $table->string('subject');
            $table->text('description')->nullable();
            $table->string('status', 16)->default('open');
            $table->string('priority', 16)->default('normal');
            $table->string('category', 32)->nullable();
            $table->string('source', 16)->default('console');
            $table->timestampTz('due_at')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->text('resolution')->nullable();
            $table->timestampsTz();
            $table->unique(['account_id', 'number']);
            $table->index(['account_id', 'status', 'due_at']);
        });

        Schema::create('ticket_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('subscriber_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('is_internal')->default(false);
            $table->text('body');
            $table->timestampsTz();
        });

        Schema::create('leads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('package_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('subscriber_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('phone', 32);
            $table->string('email')->nullable();
            $table->string('address')->nullable();
            $table->string('source', 48)->nullable();
            $table->string('stage', 16)->default('new');
            $table->string('next_action')->nullable();
            $table->timestampTz('next_action_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestampTz('converted_at')->nullable();
            $table->timestampsTz();
            $table->index(['account_id', 'stage']);
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('category', 32);
            $table->string('description')->nullable();
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('method', 24)->nullable();
            $table->string('reference', 128)->nullable();
            $table->timestampTz('incurred_at');
            $table->timestampsTz();
            $table->index(['account_id', 'incurred_at']);
        });

        Schema::create('equipment', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('subscriber_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('type', 24)->default('other');
            $table->string('status', 16)->default('in_stock');
            $table->string('model')->nullable();
            $table->string('serial_number')->nullable();
            $table->string('mac_address', 17)->nullable();
            $table->string('supplier')->nullable();
            $table->date('purchased_on')->nullable();
            $table->date('warranty_ends_on')->nullable();
            $table->bigInteger('price_minor')->default(0);
            $table->bigInteger('paid_minor')->default(0);
            $table->char('currency', 3);
            $table->text('notes')->nullable();
            $table->timestampsTz();
            $table->index(['account_id', 'status']);
        });

        Schema::create('api_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('token_hash', 64)->unique();
            $table->json('abilities');
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('webhooks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('url', 2048);
            $table->text('secret');
            $table->json('events');
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
        });

        Schema::create('webhook_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('webhook_id')->constrained()->cascadeOnDelete();
            $table->uuid('event_id');
            $table->string('event', 64);
            $table->json('payload');
            $table->string('status', 16)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->string('error')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampsTz();
            $table->unique(['webhook_id', 'event_id']);
        });
    }

    public function down(): void
    {
        foreach (['webhook_deliveries', 'webhooks', 'api_tokens', 'equipment', 'expenses', 'leads', 'ticket_comments', 'tickets'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
